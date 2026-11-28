<?php

namespace App\Domain\Updater;

use App\Models\SystemVersion;
use App\Models\UpdateHistory;
use App\Models\User;
use App\Services\AuditLogger;
use RuntimeException;
use Throwable;

final class UpdateManager
{
    public function __construct(
        private readonly UpdatePackageValidator $validator,
        private readonly UpdateRuntime $runtime,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Share ZIP update's process-safe lock with manual backup and recovery,
     * preventing maintenance or database rollback from overlapping a deploy.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $operation
     * @return TResult
     */
    public function withExclusiveExecutionLock(callable $operation): mixed
    {
        $lock = $this->acquireExecutionLock();

        try {
            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function execute(
        UpdatePackageManifest $manifest,
        string $currentVersion,
        string $packagePath,
        ?User $actor = null,
    ): UpdateHistory {
        $lock = $this->acquireExecutionLock();

        try {
            $history = UpdateHistory::query()->create([
                'actor_id' => $actor?->getKey(),
                'from_version' => $currentVersion,
                'to_version' => $manifest->targetVersion,
                'status' => 'running',
                'environment' => (string) app()->environment(),
                'operation_reason' => 'system_update',
                'backup_status' => 'pending',
                'rollback_status' => 'not_required',
                'maintenance_mode_remained' => false,
                'package_hash' => strtolower($manifest->sha256),
                'release_notes' => $manifest->releaseNotes,
                'started_at' => now(),
                'execution_evidence' => [
                    'package_integrity' => 'pending',
                    'package_integrity_before_activation' => 'pending',
                    'preflight' => 'pending',
                    'backup_files' => 'pending',
                    'backup_database' => 'pending',
                    'migrations' => $manifest->containsMigrations ? 'pending' : 'not_required',
                    'health_check' => 'pending',
                    'rollback_files' => 'not_required',
                    'rollback_database' => 'not_required',
                    'rollback_health_check' => 'not_required',
                ],
            ]);

            $stage = 'validate_package';
            $fileBackup = null;
            $databaseBackup = null;
            $maintenanceMode = false;
            $releaseMutationStarted = false;
            $databaseMutationStarted = false;
            // Once maintenance exit is attempted, public writes may already
            // exist. Never restore a pre-exit DB snapshot after that boundary.
            $publicTrafficMayHaveResumed = false;

            try {
                $this->validator->validate($manifest, $currentVersion, $packagePath);
                $this->checkpoint($history, ['package_integrity' => 'passed']);

                $stage = 'preflight';
                $this->runtime->preflight($manifest, $packagePath);
                $this->checkpoint($history, ['preflight' => 'passed']);

                $stage = 'backup_files';
                $fileBackup = $this->runtime->backupFiles($packagePath);
                $this->checkpoint($history, [
                    'backup_files' => 'passed',
                    'file_backup' => $this->backupDescriptor($fileBackup),
                ], [
                    'file_backup_reference' => $fileBackup,
                    'backup_status' => 'partial',
                ]);

                $stage = 'maintenance_mode';
                // The files-only backup may run while the site is live. A
                // database rollback snapshot MUST NOT: accepting a legitimate
                // user/order write between the snapshot and maintenance entry
                // would cause data loss if a later migration/health check
                // restores those old database bytes. Stop new public requests
                // before capturing and verifying the recovery DB baseline.
                $this->runtime->enterMaintenanceMode();
                $maintenanceMode = true;
                $this->checkpoint($history, ['maintenance_mode' => 'entered']);

                $stage = 'backup_database';
                // Cache rebuild reconciles persisted job-role grants even when
                // this ZIP declares no migrations. Every update must therefore
                // have a verified QUIESCENT database snapshot before files are
                // activated, after maintenance begins blocking public writes.
                $databaseBackup = $this->runtime->backupDatabase(true);
                if ($databaseBackup === null) {
                    throw new RuntimeException('Database backup is required for every system update.');
                }

                $stage = 'verify_database_backup';
                $this->runtime->verifyDatabaseBackup($databaseBackup);
                $this->checkpoint($history, [
                    'backup_database' => 'passed',
                    'backup_verification' => 'passed',
                    'database_backup' => $this->backupDescriptor($databaseBackup),
                ], [
                    'database_backup_reference' => $databaseBackup,
                    'backup_status' => 'available',
                ]);

                $stage = 'revalidate_package';
                // Initial validation preceded file backup, maintenance and a
                // potentially lengthy database dump. A changed ZIP pathname
                // must never promote different bytes after those operations.
                // Repeat the FULL ZIP/hash/path validation at the final safe
                // boundary, before any release file or database mutation.
                $this->validator->validate($manifest, $currentVersion, $packagePath);
                $this->checkpoint($history, ['package_integrity_before_activation' => 'passed']);

                $stage = 'extract_release';
                // Extraction can partially replace files before throwing.
                $releaseMutationStarted = true;
                $this->runtime->extractRelease($packagePath);
                $this->checkpoint($history, ['release_activation' => 'passed']);

                if ($manifest->containsMigrations) {
                    $stage = 'run_migrations';
                    // A failed migration can already have changed live tables.
                    $databaseMutationStarted = true;
                    $this->runtime->runMigrations();
                    $this->checkpoint($history, ['migrations' => 'passed']);
                }

                $stage = 'clear_and_rebuild_cache';
                // Cache rebuild also reconciles persisted job-role grants.
                $databaseMutationStarted = true;
                $this->runtime->rebuildCaches();
                $this->checkpoint($history, ['cache_rebuild' => 'passed']);

                $stage = 'health_check';
                $this->runtime->healthCheck();
                $this->checkpoint($history, ['health_check' => 'passed'], [
                    'health_verified_at' => now(),
                ]);

                $stage = 'exit_maintenance_mode';
                // Even a throwing exit can have opened the public site first.
                // A later metadata/audit error must not rewind post-exit writes.
                $publicTrafficMayHaveResumed = true;
                $this->runtime->exitMaintenanceMode();
                $maintenanceMode = false;
                $this->checkpoint($history, ['maintenance_mode' => 'exited']);

                $stage = 'record_version';
                SystemVersion::query()->updateOrCreate(
                    ['version' => $manifest->targetVersion],
                    ['installed_at' => now(), 'package_hash' => strtolower($manifest->sha256)],
                );

                $stage = 'record_success';
                $this->checkpoint($history, ['result' => 'success'], [
                    'status' => 'success',
                    'failure_reason' => null,
                    'failed_stage' => null,
                    'rollback_status' => 'not_required',
                    'maintenance_mode_remained' => false,
                    'finished_at' => now(),
                ]);

                $stage = 'audit_completion';
                $this->auditLogger->record(
                    'updater.completed',
                    $actor,
                    $history,
                    ['version' => $currentVersion],
                    [
                        'version' => $manifest->targetVersion,
                        'backup_status' => $history->backup_status,
                        'health_verified' => $history->health_verified_at !== null,
                    ],
                );

                return $history->refresh();
            } catch (Throwable $exception) {
                $exceptionSummary = $this->exceptionSummary($exception);
                $reason = "Update failed during [{$stage}]. Cause: {$exceptionSummary}.";
                $rollbackSucceeded = true;
                $rollbackAttempted = false;
                $rollbackEvidence = [];
                $rollbackSafe = true;

                // The updater cannot prove that no customer/order writes were
                // accepted after maintenance exit started. Even re-entering
                // maintenance now cannot make a pre-exit database restore safe:
                // it would delete post-exit business writes. Leave the live
                // bytes intact and require explicit, verified manual recovery.
                $unsafeAfterPublicExposure = $releaseMutationStarted && $publicTrafficMayHaveResumed;
                if ($unsafeAfterPublicExposure) {
                    $rollbackSafe = false;
                    $rollbackSucceeded = false;
                    $rollbackEvidence['rollback_files'] = 'skipped_unsafe';
                    $rollbackEvidence['rollback_database'] = $databaseMutationStarted
                        ? 'skipped_unsafe'
                        : 'not_required';
                    $rollbackEvidence['manual_recovery'] = 'required_after_public_exposure';

                    try {
                        $this->runtime->enterMaintenanceMode();
                        $maintenanceMode = true;
                        $rollbackEvidence['maintenance_mode'] = 'reentered_for_manual_recovery';
                    } catch (Throwable) {
                        // An exit may have succeeded before throwing. Do not
                        // claim the site is safely in maintenance after this.
                        $maintenanceMode = false;
                        $rollbackEvidence['maintenance_mode'] = 'reentry_failed';
                    }
                } elseif ($releaseMutationStarted && ! $maintenanceMode) {
                    try {
                        $this->runtime->enterMaintenanceMode();
                        $maintenanceMode = true;
                        $rollbackEvidence['maintenance_mode'] = 'reentered_for_rollback';
                    } catch (Throwable) {
                        $rollbackSafe = false;
                        $rollbackSucceeded = false;
                        $rollbackEvidence['maintenance_mode'] = 'reentry_failed';
                        $rollbackEvidence['rollback_files'] = 'skipped_unsafe';
                        $rollbackEvidence['rollback_database'] = $databaseMutationStarted
                            ? 'skipped_unsafe'
                            : 'not_required';
                    }
                }

                // Never restore backups onto untouched live state after a
                // failed preflight or failed backup integrity check.
                if ($rollbackSafe && $releaseMutationStarted && $fileBackup !== null) {
                    $rollbackAttempted = true;
                    try {
                        $this->runtime->rollbackFiles($fileBackup);
                        $rollbackEvidence['rollback_files'] = 'passed';
                    } catch (Throwable) {
                        $rollbackSucceeded = false;
                        $rollbackEvidence['rollback_files'] = 'failed';
                    }
                }

                if ($rollbackSafe && $databaseMutationStarted && $databaseBackup !== null) {
                    $rollbackAttempted = true;
                    try {
                        $this->runtime->rollbackDatabase($databaseBackup);
                        $rollbackEvidence['rollback_database'] = 'passed';
                    } catch (Throwable) {
                        $rollbackSucceeded = false;
                        $rollbackEvidence['rollback_database'] = 'failed';
                    }
                }

                if ($rollbackAttempted && $rollbackSucceeded) {
                    try {
                        $this->runtime->healthCheck();
                        $rollbackEvidence['rollback_health_check'] = 'passed';
                    } catch (Throwable) {
                        $rollbackSucceeded = false;
                        $rollbackEvidence['rollback_health_check'] = 'failed';
                    }
                }

                if ($maintenanceMode && $rollbackSucceeded) {
                    try {
                        $this->runtime->exitMaintenanceMode();
                        $maintenanceMode = false;
                        $rollbackEvidence['maintenance_mode'] = 'exited_after_rollback';
                    } catch (Throwable) {
                        $maintenanceMode = true;
                        $rollbackEvidence['maintenance_mode'] = 'exit_failed';
                    }
                }

                if ($rollbackAttempted) {
                    $reason .= ' Rollback was attempted.';
                }

                if (! $rollbackSafe) {
                    $reason .= $unsafeAfterPublicExposure
                        ? ' Automatic rollback was skipped after possible public writes; manual recovery is required.'
                        : ' Rollback was skipped because maintenance mode could not be re-entered.';
                }

                if (! $rollbackSucceeded) {
                    $reason .= ' Rollback is incomplete; manual recovery is required.';
                }

                if ($maintenanceMode) {
                    $reason .= ' Maintenance mode remains enabled.';
                }

                $failureKey = match ($stage) {
                    'validate_package' => 'package_integrity',
                    'revalidate_package' => 'package_integrity_before_activation',
                    'preflight' => 'preflight',
                    'backup_files' => 'backup_files',
                    'backup_database', 'verify_database_backup' => 'backup_database',
                    'run_migrations' => 'migrations',
                    'health_check' => 'health_check',
                    default => 'execution',
                };

                $this->checkpoint($history, array_merge(
                    [
                        $failureKey => 'failed',
                        'result' => 'failed',
                        'failure_stage' => $stage,
                        'failure_cause' => $exceptionSummary,
                        'failure_exception' => class_basename($exception),
                    ],
                    $rollbackEvidence,
                ), [
                    'status' => 'failed',
                    'backup_status' => ($fileBackup !== null || $databaseBackup !== null) ? 'available' : 'not_created',
                    'failed_stage' => $stage,
                    'rollback_status' => ! $rollbackSafe
                        ? 'incomplete'
                        : ($rollbackAttempted
                            ? ($rollbackSucceeded ? 'succeeded' : 'incomplete')
                            : 'not_required'),
                    'maintenance_mode_remained' => $maintenanceMode,
                    'failure_reason' => $reason,
                    'finished_at' => now(),
                ]);

                $this->auditLogger->record(
                    'updater.failed',
                    $actor,
                    $history,
                    ['version' => $currentVersion],
                    [
                        'target_version' => $manifest->targetVersion,
                        'stage' => $stage,
                        'cause' => $exceptionSummary,
                        'exception' => class_basename($exception),
                        'rollback_status' => $history->rollback_status,
                        'maintenance_mode_remained' => $maintenanceMode,
                    ],
                );

                throw new RuntimeException($reason, 0, $exception);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Use a non-blocking filesystem lock so a second request cannot start
     * package validation, backups or any update history mutations.
     *
     * @return resource
     */
    private function acquireExecutionLock()
    {
        $path = (string) config(
            'foodex.updater_execution_lock',
            storage_path('app/private/updates/execution.lock'),
        );

        if ($path === '' || ! str_starts_with($path, '/')) {
            throw new RuntimeException('Updater execution lock path is invalid.');
        }

        for ($candidate = $path; ; $candidate = dirname($candidate)) {
            clearstatcache(true, $candidate);

            if (is_link($candidate)) {
                throw new RuntimeException('Updater execution lock path cannot be a symbolic link.');
            }

            if (dirname($candidate) === $candidate) {
                break;
            }
        }

        $directory = dirname($path);
        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Updater execution lock directory is unavailable.');
        }

        // Never open a known symbolic link, including a dangling link.
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Updater execution lock path cannot be a symbolic link.');
        }

        $lock = @fopen($path, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Updater execution lock could not be opened.');
        }

        // Verify the opened inode, not just the previously checked path.
        // A hard link passes is_link(), and an atomic path replacement may
        // otherwise let two requests flock unrelated inodes.
        $held = false;

        try {
            $this->assertExecutionLockIdentity($path, $lock);

            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another system update is already running.');
            }

            $held = true;
            $this->assertExecutionLockIdentity($path, $lock);
            @chmod($path, 0600);
            $this->assertExecutionLockIdentity($path, $lock);

            return $lock;
        } catch (Throwable $exception) {
            if ($held) {
                @flock($lock, LOCK_UN);
            }

            fclose($lock);

            throw $exception;
        }
    }

    /**
     * @param  resource  $lock
     */
    private function assertExecutionLockIdentity(string $path, $lock): void
    {
        clearstatcache(true, $path);
        $opened = fstat($lock);
        $current = @lstat($path);

        if ($opened === false || $current === false
            || ($opened['mode'] & 0170000) !== 0100000
            || ($current['mode'] & 0170000) !== 0100000
            || $opened['nlink'] !== 1
            || $current['nlink'] !== 1
            || $opened['dev'] !== $current['dev']
            || $opened['ino'] !== $current['ino']) {
            throw new RuntimeException('Updater execution lock path is not an exclusive regular file.');
        }
    }

    private function exceptionSummary(Throwable $exception): string
    {
        $parts = [];
        $current = $exception;
        $depth = 0;

        while ($current !== null && $depth < 3) {
            $message = trim(preg_replace('/\s+/', ' ', $current->getMessage()) ?? '');
            if ($message !== '') {
                // Exception text is persisted to UpdateHistory and audit entries.
                // Redact credentials BEFORE retaining any diagnostic details.
                $message = $this->redactSecrets($message);

                // Do not expose absolute server paths in UI/audit-visible failure text.
                $message = preg_replace(
                    '#(?<![A-Za-z0-9._-])/(?:[^\s:()]+/)+[^\s:()]+#',
                    '[server-path]',
                    $message,
                ) ?? $message;

                // Keep operator-visible diagnostics bounded while preserving SQLSTATE,
                // migration names and framework/runtime failure messages.
                if (mb_strlen($message) > 1200) {
                    $message = mb_substr($message, 0, 1200).'…';
                }

                if (! in_array($message, $parts, true)) {
                    $parts[] = $message;
                }
            }

            $current = $current->getPrevious();
            $depth++;
        }

        return $parts !== []
            ? implode(' | Caused by: ', $parts)
            : class_basename($exception);
    }

    /**
     * Updater failures are shown in the Admin update history and stored in
     * execution evidence. Never persist credential values copied from an
     * underlying SQL/HTTP/provider exception.
     */
    private function redactSecrets(string $message): string
    {
        $patterns = [
            '#\b([a-z][a-z0-9+.-]*://)[^/\s@]+@#i' => '$1[REDACTED]@',
            // Exception messages have already been collapsed to one line.
            // Schemes such as Token, Digest or custom credentials can have
            // additional space- or comma-separated fields; masking only the
            // first token would persist the remainder to updater audit/history.
            // Fail closed on the entire Authorization tail, regardless of scheme.
            '/\b(Authorization\s*[:=]\s*)[^\r\n]*/i' => '$1[REDACTED]',
            '/\b(Bearer\s+)\S+/i' => '$1[REDACTED]',
            '/\b((?:(?:DB|MAIL|REDIS|SMTP|AWS|STRIPE|PAYMENT)_)?(?:PASSWORD|PASS|TOKEN|SECRET|API_KEY|APP_KEY|ACCESS_KEY|PRIVATE_KEY))\s*([=:])\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s,;)\]}]+)/i' => '$1$2[REDACTED]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $redacted = preg_replace($pattern, $replacement, $message);

            if (! is_string($redacted)) {
                // Fail closed if a regex ever fails (e.g. invalid UTF-8 or
                // processing limit); never fall back to the original secret.
                return '[sensitive error details redacted]';
            }

            $message = $redacted;
        }

        return $message;
    }

    /**
     * Persist only non-secret evidence. Filesystem paths remain private in the
     * protected recovery reference columns and are never rendered directly.
     *
     * @return array{reference:string,size_bytes:?int,sha256:?string}|null
     */
    private function backupDescriptor(?string $reference): ?array
    {
        if ($reference === null || $reference === '') {
            return null;
        }

        $safeReference = basename(rtrim($reference, '/\\'));
        if (! is_dir($reference)) {
            return [
                'reference' => $safeReference !== '' ? $safeReference : 'runtime-backup',
                'size_bytes' => null,
                'sha256' => null,
            ];
        }

        $size = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($reference, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    $size += max(0, (int) $file->getSize());
                }
            }
        } catch (Throwable) {
            $size = 0;
        }

        $hash = null;
        $databaseMetadata = rtrim($reference, '/\\').'/database.json';
        $filesManifest = rtrim($reference, '/\\').'/files.json';

        if (is_file($databaseMetadata)) {
            try {
                $metadata = json_decode((string) file_get_contents($databaseMetadata), true, flags: JSON_THROW_ON_ERROR);
                $snapshot = is_array($metadata) ? ($metadata['snapshot'] ?? null) : null;
                if (is_string($snapshot) && is_file($snapshot)) {
                    $hash = hash_file('sha256', $snapshot) ?: null;
                }
            } catch (Throwable) {
                $hash = null;
            }
        } elseif (is_file($filesManifest)) {
            $hash = hash_file('sha256', $filesManifest) ?: null;
        }

        return [
            'reference' => $safeReference !== '' ? $safeReference : 'runtime-backup',
            'size_bytes' => $size > 0 ? $size : null,
            'sha256' => $hash,
        ];
    }

    /**
     * @param  array<string,mixed>  $evidence
     * @param  array<string,mixed>  $attributes
     */
    private function checkpoint(UpdateHistory $history, array $evidence, array $attributes = []): void
    {
        $storedEvidence = $history->getAttribute('execution_evidence');
        $current = is_array($storedEvidence) ? $storedEvidence : [];

        $history->forceFill(array_merge($attributes, [
            'execution_evidence' => array_merge($current, $evidence),
        ]))->save();
    }
}
