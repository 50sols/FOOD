<?php

namespace App\Services\Arkan;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ArkanScheduledSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 250;

    public function __construct(
        public readonly int $scheduleId,
        public readonly string $token,
        public readonly int $settingsRevision,
    ) {}

    public function handle(
        ArkanSyncScheduleService $schedules,
        ArkanIntegrationSettings $settings,
        ArkanSyncCoordinator $coordinator,
    ): void {
        $schedule = DB::table('arkan_sync_schedules')->where('id', $this->scheduleId)->first();
        $state = $settings->snapshot();
        if ($schedule === null || $schedule->dispatch_token !== $this->token
            || $schedule->last_status !== 'queued'
            || (int) $state['revision'] !== $this->settingsRevision
            || ! $schedules->isAllowed($schedule, $state)) {
            return;
        }

        $claimed = DB::table('arkan_sync_schedules')
            ->where('id', $this->scheduleId)->where('dispatch_token', $this->token)
            ->where('last_status', 'queued')
            ->update(['last_status' => 'running', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $status = 'completed';
        $errorCode = null;
        $runId = null;

        try {
            $result = $coordinator->run(
                $schedule->domain,
                $schedule->environment,
                $schedule->mode,
                (int) $schedule->store_id,
                $schedule->catalog_id === null ? null : (int) $schedule->catalog_id,
                $schedule->unit_id === null ? null : (int) $schedule->unit_id,
                (int) $schedule->updated_by,
                (int) $schedule->id,
                $this->token,
            );
            $runId = $result['run_id'] ?? null;
        } catch (Throwable $exception) {
            $status = 'failed';
            $errorCode = 'sync_failed';
            // Never record connector SQL credentials, URLs, or raw exceptions.
            Log::warning('Arkan scheduled synchronization halted.', [
                'schedule_id' => $this->scheduleId,
                'exception_type' => $exception::class,
            ]);
        } finally {
            DB::table('arkan_sync_schedules')
                ->where('id', $this->scheduleId)->where('dispatch_token', $this->token)
                ->update([
                    'last_status' => $status, 'last_error_code' => $errorCode,
                    'last_run_id' => $runId, 'last_finished_at' => now(),
                    'next_due_at' => $status === 'completed'
                        ? ArkanSyncScheduleService::nextDueAt(
                            $schedule->first_run_at, (int) $schedule->interval_minutes,
                        )
                        : now()->addMinutes(max(5, (int) $schedule->interval_minutes)),
                    'updated_at' => now(),
                ]);
        }
    }
}
