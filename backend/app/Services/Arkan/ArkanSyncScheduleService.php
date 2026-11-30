<?php

namespace App\Services\Arkan;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ArkanSyncScheduleService
{
    public const DOMAINS = ['customers', 'products', 'representatives', 'assignments'];

    public const INTERVALS = [1, 5, 15, 30, 60, 180, 360, 720, 1440];

    public function __construct(private readonly ArkanIntegrationSettings $settings) {}

    /** @param array<string,mixed> $input */
    public function save(array $input, int $actorId): void
    {
        $environment = (string) $input['environment'];
        $domain = (string) $input['domain'];
        $storeId = (int) $input['store_id'];
        $interval = (int) $input['interval_minutes'];
        if (! in_array($environment, ['local', 'production'], true)
            || ! in_array($domain, self::DOMAINS, true)
            || ! in_array($interval, self::INTERVALS, true)
            || ! in_array($input['mode'], ['preview', 'apply'], true)) {
            throw ValidationException::withMessages(['schedule' => __('arkan_integration.schedule_invalid')]);
        }
        $validStore = DB::table('stores')
            ->join('store_types', 'store_types.id', '=', 'stores.store_type_id')
            ->where('stores.id', $storeId)->where('store_types.code', 'B2B')->exists();
        if (! $validStore) {
            throw ValidationException::withMessages(['store_id' => __('arkan_integration.schedule_invalid_store')]);
        }

        $firstRunAt = ! empty($input['first_run_at'])
            ? CarbonImmutable::parse((string) $input['first_run_at'], 'Asia/Kuwait')->utc()
            : null;
        if ($firstRunAt !== null && $firstRunAt->lessThan(CarbonImmutable::now('UTC')->subMinute())) {
            throw ValidationException::withMessages(['first_run_at' => __('arkan_integration.schedule_start_past')]);
        }

        $catalogId = $domain === 'products' ? (int) ($input['catalog_id'] ?? 0) : null;
        $unitId = $domain === 'products' ? (int) ($input['unit_id'] ?? 0) : null;
        if ($domain === 'products') {
            $catalogValid = DB::table('catalogs')->where('id', $catalogId)->where('store_id', $storeId)
                ->whereRaw('LOWER(channel) = ?', ['b2b'])
                ->where('is_active', true)->where('is_migration_quarantine', false)->exists();
            if (! $catalogValid || ! DB::table('units')->where('id', $unitId)->exists()) {
                throw ValidationException::withMessages(['catalog_id' => __('arkan_integration.schedule_invalid_catalog')]);
            }
        }

        DB::transaction(function () use ($input, $environment, $domain, $storeId, $interval, $catalogId, $unitId, $actorId, $firstRunAt): void {
            $existing = DB::table('arkan_sync_schedules')
                ->where('environment', $environment)->where('domain', $domain)
                ->where('store_id', $storeId)->lockForUpdate()->first();

            $busy = $existing !== null && in_array($existing->last_status, ['queued', 'running'], true);
            if ($busy && ! empty($input['enabled'])) {
                throw ValidationException::withMessages(['schedule' => __('arkan_integration.schedule_busy')]);
            }

            $payload = [
                'catalog_id' => $catalogId,
                'unit_id' => $unitId,
                'mode' => (string) $input['mode'],
                'interval_minutes' => $interval,
                'first_run_at' => $firstRunAt,
                'enabled' => (bool) ($input['enabled'] ?? false),
                'next_due_at' => ! empty($input['enabled']) ? ($firstRunAt ?? now()) : null,
                // Emergency OFF invalidates queued tokens immediately; a running
                // coordinator checks this token before each source page.
                'last_status' => $busy ? 'paused' : 'configured',
                'last_error_code' => $busy ? 'operator_stopped' : null,
                'dispatch_token' => null,
                'updated_by' => $actorId,
                'updated_at' => now(),
            ];

            if ($existing !== null) {
                DB::table('arkan_sync_schedules')->where('id', $existing->id)->update($payload);

                return;
            }

            // Protect simultaneous first-time submissions with the database
            // scope constraint, returning a validation conflict instead of 500.
            $inserted = DB::table('arkan_sync_schedules')->insertOrIgnore([
                ...$payload, 'environment' => $environment, 'domain' => $domain,
                'store_id' => $storeId, 'created_at' => now(),
            ]);
            if ($inserted !== 1) {
                throw ValidationException::withMessages(['schedule' => __('arkan_integration.schedule_busy')]);
            }
        }, 3);
    }

    /** Only an approved source plus a working asynchronous queue may dispatch. */
    public function dispatchDue(): int
    {
        if (! Schema::hasTable('arkan_sync_schedules')) {
            return 0;
        }
        $this->markTimedOut();

        if (! config('arkan.allow_real_source_trials', false)
            || config('queue.default') !== 'redis'
            // Redis retry_after must exceed the job's 250s execution timeout
            // or the same source job may be delivered twice before it finishes.
            || (int) config('queue.connections.redis.retry_after', 0) <= 250) {
            return 0;
        }

        $state = $this->settings->snapshot();
        if (! $state['enabled']
            || (app()->environment('production') && $state['environment'] !== 'production')) {
            return 0;
        }

        $dueIds = DB::table('arkan_sync_schedules')
            ->where('environment', $state['environment'])->where('enabled', true)
            ->whereNotNull('next_due_at')->where('next_due_at', '<=', now())
            ->whereNotIn('last_status', ['queued', 'running', 'stalled'])
            ->orderBy('next_due_at')->limit(8)->pluck('id');

        $queued = 0;
        foreach ($dueIds as $id) {
            $claim = DB::transaction(function () use ($id, $state): ?array {
                $row = DB::table('arkan_sync_schedules')->where('id', $id)->lockForUpdate()->first();
                if ($row === null || ! $this->isAllowed($row, $state)
                    || $row->next_due_at === null
                    || CarbonImmutable::parse($row->next_due_at)->isFuture()
                    || in_array($row->last_status, ['queued', 'running', 'stalled'], true)) {
                    return null;
                }

                $token = (string) Str::uuid();
                DB::table('arkan_sync_schedules')->where('id', $id)->update([
                    'last_status' => 'queued', 'last_queued_at' => now(),
                    'dispatch_token' => $token, 'next_due_at' => null, 'updated_at' => now(),
                ]);

                return ['id' => (int) $id, 'token' => $token, 'revision' => (int) $state['revision']];
            }, 3);

            if ($claim === null) {
                continue;
            }

            try {
                // Dispatch on Redis only; never run a 240-second Arkan sync
                // inline with a cPanel web heartbeat or scheduler request.
                ArkanScheduledSyncJob::dispatch($claim['id'], $claim['token'], $claim['revision'])
                    ->onConnection('redis');
                $queued++;
            } catch (Throwable $exception) {
                DB::table('arkan_sync_schedules')->where('id', $claim['id'])
                    ->where('dispatch_token', $claim['token'])->update([
                        'last_status' => 'failed',
                        'last_error_code' => 'queue_unavailable',
                        'next_due_at' => now()->addMinutes(5),
                        'updated_at' => now(),
                    ]);
            }
        }

        return $queued;
    }

    /** Never automatically replay a potentially committed source import. */
    public function markTimedOut(): int
    {
        return DB::table('arkan_sync_schedules')
            ->whereIn('last_status', ['queued', 'running'])
            ->where('last_queued_at', '<', now()->subMinutes(10))
            ->update([
                'last_status' => 'stalled',
                'last_error_code' => 'worker_timeout',
                'next_due_at' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * Keep the configured starting-time anchor; missed slots are skipped,
     * not replayed after an outage or a long-running source read.
     */
    public static function nextDueAt(?string $firstRunAt, int $minutes, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now('UTC');
        $anchor = $firstRunAt === null ? $now : CarbonImmutable::parse($firstRunAt, 'UTC');
        if ($anchor->greaterThan($now)) {
            return $anchor;
        }

        $period = max(1, $minutes) * 60;
        $steps = intdiv(max(0, $now->getTimestamp() - $anchor->getTimestamp()), $period) + 1;

        return $anchor->addSeconds($steps * $period);
    }

    /** @param array<string,mixed> $state */
    public function isAllowed(object $row, array $state): bool
    {
        $flag = match ($row->domain) {
            'customers' => 'customers_enabled',
            'products' => 'products_enabled',
            'representatives' => 'representatives_enabled',
            'assignments' => 'assignments_enabled',
            default => null,
        };

        return $flag !== null
            && config('arkan.allow_real_source_trials', false)
            && config('queue.default') === 'redis'
            && (int) config('queue.connections.redis.retry_after', 0) > 250
            && ($row->mode !== 'apply' || config('arkan.allow_scheduled_apply', false))
            && (bool) $row->enabled
            && $row->updated_by !== null
            && User::query()->where('id', (int) $row->updated_by)
                ->where('is_active', true)->first()?->hasRole('SUPER_ADMIN') === true
            && $state['enabled']
            && $state['environment'] === $row->environment
            && (bool) ($state[$flag] ?? false)
            && (! app()->environment('production') || $row->environment === 'production');
    }
}
