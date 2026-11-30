<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ArkanSyncCoordinator
{
    public function __construct(
        private readonly ArkanIntegrationSettings $settings,
        private readonly ArkanSourceFactory $sources,
        private readonly ArkanAdditiveMaterializer $materializer,
    ) {}

    /**
     * Application-only import preparation; real Arkan source calls require a separate,
     * explicitly authorized operator trial after all P0–P3 code is complete.
     *
     * @return array<string,mixed>
     */
    public function run(
        string $domain,
        string $environment,
        string $mode,
        int $storeId,
        ?int $catalogId = null,
        ?int $unitId = null,
        ?int $actorId = null,
        ?int $scheduleId = null,
        ?string $dispatchToken = null,
    ): array {
        $table = match ($domain) {
            'customers', 'assignments' => 'wh_Customers',
            'products' => 'wh_Items',
            'representatives' => 'wh_SalesReps',
            default => throw new RuntimeException('Unsupported Arkan sync domain.'),
        };

        if (! in_array($environment, ['local', 'production'], true)
            || ! in_array($mode, ['preview', 'apply'], true)) {
            throw new RuntimeException('Unsupported Arkan sync mode or environment.');
        }

        if ($scheduleId !== null) {
            $this->assertScheduleActive($scheduleId, $dispatchToken);
        }

        // No real source experimentation until P3 has been programmed and an operator gate is opened.
        if (! config('arkan.allow_real_source_trials', false)) {
            throw new RuntimeException('Arkan source trials are locked until P0–P3 programming and approval.');
        }

        $snapshot = $this->settings->snapshot();
        $flag = match ($domain) {
            'customers' => 'customers_enabled',
            'products' => 'products_enabled',
            'representatives' => 'representatives_enabled',
            'assignments' => 'assignments_enabled',
        };

        if ($mode === 'apply'
            && (! $snapshot['enabled'] || ! $snapshot[$flag]
                || $environment !== $snapshot['environment']
                || (app()->environment('production') && $environment !== 'production'))) {
            throw new RuntimeException('Arkan import requires the active, approved source environment and domain.');
        }

        // Products need a stable B2B store catalog and unit, not a user-entered arbitrary ID.
        if ($domain === 'products' && ($catalogId === null || $unitId === null)) {
            throw new RuntimeException('Select an existing B2B catalog and base unit.');
        }

        if (! DB::table('stores')
            ->join('store_types', 'store_types.id', '=', 'stores.store_type_id')
            ->where('stores.id', $storeId)
            ->where('store_types.code', 'B2B')->exists()) {
            throw new RuntimeException('Arkan integration is restricted to wholesale/B2B stores.');
        }

        if ($domain === 'products') {
            $validCatalog = DB::table('catalogs')
                ->where('id', $catalogId)->where('store_id', $storeId)
                ->whereRaw('LOWER(channel) = ?', ['b2b'])->where('is_active', true)
                ->where('is_migration_quarantine', false)->exists();

            if (! $validCatalog || ! DB::table('units')->where('id', $unitId)->exists()) {
                throw new RuntimeException('B2B catalog or base unit is not valid.');
            }
        }

        $connection = $this->settings->connection($environment);
        $adapter = $this->sources->for($connection);
        $probe = $adapter->probe($connection);
        if (! ($probe['healthy'] ?? false)
            || strcasecmp((string) ($probe['database'] ?? ''), 'Foodex') !== 0) {
            throw new RuntimeException('Arkan source identity must be validated before reading.');
        }

        $key = 'arkan.sync.'.$environment.'.'.$domain;
        $lock = Cache::lock($key, 300);
        if (! $lock->get()) {
            throw new RuntimeException('Arkan synchronization is already in progress.');
        }

        $id = (string) Str::uuid();
        // A 300-second lock must never silently expire mid-import and let a
        // second worker mutate the same identities. Stop at a page boundary
        // with 60 seconds of headroom; full resume orchestration is a separate
        // acceptance gate, not an excuse to overrun an expired lease.
        $budget = new ArkanSyncLeaseBudget(hrtime(true) / 1_000_000_000);
        $summary = ['created' => 0, 'linked' => 0, 'skipped' => 0,
            'conflicts' => 0, 'observations' => 0, 'read' => 0,
            'last_completed_cursor' => 0];
        try {
            DB::table('arkan_sync_runs')->insert([
                'id' => $id,
                'environment' => $environment,
                'domain' => $domain,
                'mode' => $mode,
                'status' => 'running',
                'source_identity' => 'foodex_sqlserver:Foodex',
                'actor_id' => $actorId,
                'store_id' => $storeId,
                'schedule_id' => $scheduleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $afterId = 0;
            // Bounded batches avoid exhausting cPanel; a checkpointed job is required for large tenants.
            for ($pageIndex = 0; $pageIndex < 1000; $pageIndex++) {
                if ($scheduleId !== null) {
                    $this->assertScheduleActive($scheduleId, $dispatchToken);
                }
                if ($budget->exhausted()) {
                    throw new RuntimeException('Arkan sync exceeded its safe lease budget; reconcile before retry.');
                }
                $page = $adapter->page($connection, $table, $afterId, 100);
                if ($budget->exhausted()) {
                    throw new RuntimeException('Arkan source page exceeded the safe lease budget.');
                }
                $rows = $page['rows'];
                $summary['read'] += count($rows);

                if ($mode === 'apply') {
                    if ($scheduleId !== null) {
                        $this->assertScheduleActive($scheduleId, $dispatchToken);
                    }
                    if ($this->settings->snapshot()['revision'] !== $snapshot['revision']
                        || ! $this->settings->snapshot()['enabled']) {
                        throw new RuntimeException('Arkan configuration changed; stopped safely.');
                    }

                    $result = $this->materializer->apply($domain, $rows, $storeId, $catalogId, $unitId);
                    foreach ($result as $field => $count) {
                        $summary[$field] += $count;
                    }
                }

                if ($page['next_cursor'] === null) {
                    DB::table('arkan_sync_runs')->where('id', $id)->update([
                        'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                        'status' => 'completed',
                        'updated_at' => now(),
                    ]);

                    return ['run_id' => $id, 'mode' => $mode, 'summary' => $summary];
                }

                $next = $page['next_cursor'];
                if ($next <= $afterId) {
                    throw new RuntimeException('Arkan source cursor did not advance.');
                }
                $afterId = $next;
                $summary['last_completed_cursor'] = $afterId;
                // Persist a non-secret diagnostic checkpoint after each
                // successful page, including during preview-only runs. This
                // is NOT automatic resume or evidence of source reconciliation.
                DB::table('arkan_sync_runs')->where('id', $id)->update([
                    'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
                if ($budget->exhausted()) {
                    throw new RuntimeException('Arkan sync stopped safely before lock expiry; reconcile before retry.');
                }
            }

            throw new RuntimeException('Arkan import reached its bounded page limit; use resumable processing.');
        } catch (Throwable $exception) {
            DB::table('arkan_sync_runs')->where('id', $id)->update([
                'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                'status' => 'failed',
                'error_code' => 'sync_failed',
                'updated_at' => now(),
            ]);
            throw new RuntimeException('Arkan import halted; review diagnostics and retry only after reconciliation.', 0, $exception);
        } finally {
            $lock->release();
        }
    }

    private function assertScheduleActive(int $scheduleId, ?string $dispatchToken): void
    {
        $schedule = DB::table('arkan_sync_schedules')
            ->where('id', $scheduleId)->where('dispatch_token', $dispatchToken)
            ->where('enabled', true)->where('last_status', 'running')->first();

        // Re-check authorization, source approvals, active domain, owner role
        // and asynchronous queue safety at every page boundary. A revoked
        // connection must not keep reading the source with a valid old token.
        if ($dispatchToken === null || $schedule === null
            || ! app(ArkanSyncScheduleService::class)
                ->isAllowed($schedule, $this->settings->snapshot())) {
            throw new RuntimeException('Arkan schedule changed or was disabled; import stopped.');
        }
    }
}
