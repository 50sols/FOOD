<?php

namespace Tests\Feature;

use App\Domain\Updater\UpdateManager;
use App\Domain\Updater\UpdatePackageManifest;
use App\Domain\Updater\UpdatePackageValidator;
use App\Domain\Updater\UpdateRuntime;
use App\Models\SystemVersion;
use App\Models\UpdateHistory;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class UpdateManagerTest extends TestCase
{
    use RefreshDatabase;

    private string $packagePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->packagePath = tempnam(sys_get_temp_dir(), 'foodex-update-manager-');
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('The ZIP extension is required for package validation.');
        }

        $archive = new \ZipArchive;
        $this->assertTrue(
            $archive->open($this->packagePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true,
        );
        $this->assertTrue($archive->addFromString('release-notes.txt', 'Updater test fixture'));
        $this->assertTrue($archive->close());
    }

    protected function tearDown(): void
    {
        @unlink($this->packagePath);

        parent::tearDown();
    }

    public function test_corrupt_zip_fails_before_runtime_preflight_backup_or_maintenance(): void
    {
        file_put_contents($this->packagePath, 'Not an update ZIP');
        $runtime = new RecordingUpdateRuntime;
        $manager = new UpdateManager(
            new UpdatePackageValidator,
            $runtime,
            app(AuditLogger::class),
        );

        try {
            $manager->execute($this->manifest(false), '1.0.0', $this->packagePath);
            $this->fail('An unreadable ZIP must not reach runtime preflight.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('validate_package', $exception->getMessage());
            $this->assertStringContainsString('not a readable ZIP archive', $exception->getMessage());
        }

        $this->assertSame([], $runtime->calls);
        $this->assertDatabaseHas('update_history', [
            'to_version' => '1.1.0',
            'status' => 'failed',
            'failed_stage' => 'validate_package',
            'backup_status' => 'not_created',
            'rollback_status' => 'not_required',
            'maintenance_mode_remained' => false,
        ]);
        $this->assertDatabaseMissing('system_versions', ['version' => '1.1.0']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'updater.failed']);
    }

    public function test_zip_changed_during_database_backup_is_rejected_before_any_release_mutation(): void
    {
        $originalManifest = $this->manifest(false);
        $runtime = new RecordingUpdateRuntime(
            onDatabaseBackup: function (): void {
                // The first signed ZIP validation has already succeeded.
                // Replace the file with a different, still valid ZIP while
                // the fake backup is running; its old signature no longer
                // authenticates the bytes that would reach extraction.
                $replacement = new \\ZipArchive;
                $this->assertTrue($replacement->open(
                    $this->packagePath, \\ZipArchive::CREATE | \\ZipArchive::OVERWRITE
                ) === true);
                $this->assertTrue($replacement->addFromString('release-notes.txt', 'UNSIGNED REPLACEMENT'));
                $this->assertTrue($replacement->close());
            },
        );
        $manager = new UpdateManager(
            new UpdatePackageValidator,
            $runtime,
            app(AuditLogger::class),
        );

        try {
            $manager->execute($originalManifest, '1.0.0', $this->packagePath);
            $this->fail('A swapped ZIP must be revalidated before it replaces live release files.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('revalidate_package', $exception->getMessage());
            $this->assertStringContainsString('integrity check failed', $exception->getMessage());
        }

        $this->assertSame([
            'preflight',
            'backup_files',
            'enter_maintenance_mode',
            'backup_database',
            'verify_database_backup',
            'exit_maintenance_mode',
        ], $runtime->calls);
        $this->assertDatabaseHas('update_history', [
            'to_version' => '1.1.0',
            'status' => 'failed',
            'failed_stage' => 'revalidate_package',
            'backup_status' => 'available',
            'rollback_status' => 'not_required',
            'maintenance_mode_remained' => false,
        ]);
        $history = UpdateHistory::query()->where('to_version', '1.1.0')->firstOrFail();
        $this->assertSame('passed', $history->execution_evidence['package_integrity'] ?? null);
        $this->assertSame('failed', $history->execution_evidence['package_integrity_before_activation'] ?? null);
        $this->assertDatabaseMissing('system_versions', ['version' => '1.1.0']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'updater.failed']);
    }

    public function test_success_pipeline_records_history_version_and_audit(): void
    {
        $runtime = new RecordingUpdateRuntime;
        $manager = new UpdateManager(
            new UpdatePackageValidator,
            $runtime,
            app(AuditLogger::class),
        );

        $manifest = $this->manifest(true);
        $history = $manager->execute($manifest, '1.0.0', $this->packagePath);

        $this->assertSame('success', $history->status);
        $this->assertSame([
            'preflight',
            'backup_files',
            'enter_maintenance_mode',
            'backup_database',
            'verify_database_backup',
            'extract_release',
            'run_migrations',
            'rebuild_caches',
            'health_check',
            'exit_maintenance_mode',
        ], $runtime->calls);

        $this->assertDatabaseHas('system_versions', [
            'version' => '1.1.0',
            'package_hash' => hash_file('sha256', $this->packagePath),
        ]);
        $this->assertDatabaseHas('update_history', [
            'to_version' => '1.1.0',
            'status' => 'success',
            'environment' => 'testing',
            'backup_status' => 'available',
            'rollback_status' => 'not_required',
            'maintenance_mode_remained' => false,
        ]);
        $history->refresh();
        $this->assertNotNull($history->health_verified_at);
        $this->assertSame('passed', $history->execution_evidence['package_integrity'] ?? null);
        $this->assertSame('passed', $history->execution_evidence['package_integrity_before_activation'] ?? null);
        $this->assertSame('passed', $history->execution_evidence['preflight'] ?? null);
        $this->assertSame('passed', $history->execution_evidence['backup_files'] ?? null);
        $this->assertSame('passed', $history->execution_evidence['backup_database'] ?? null);
        $this->assertSame('passed', $history->execution_evidence['backup_verification'] ?? null);
        $this->assertSame('passed', $history->execution_evidence['migrations'] ?? null);
        $this->assertSame('passed', $history->execution_evidence['health_check'] ?? null);
        $this->assertSame('files-backup', $history->execution_evidence['file_backup']['reference'] ?? null);
        $this->assertSame('database-backup', $history->execution_evidence['database_backup']['reference'] ?? null);
        $this->assertDatabaseHas('audit_logs', ['event' => 'updater.completed']);
    }

    public function test_failure_runs_safe_rollback_and_records_generic_failure(): void
    {
        $runtime = new RecordingUpdateRuntime('health_check');
        $manager = new UpdateManager(
            new UpdatePackageValidator,
            $runtime,
            app(AuditLogger::class),
        );

        try {
            $manager->execute($this->manifest(true), '1.0.0', $this->packagePath);
            $this->fail('The update should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('health_check', $exception->getMessage());
            $this->assertStringContainsString('Simulated update runtime failure.', $exception->getMessage());
        }

        $this->assertSame([
            'preflight',
            'backup_files',
            'enter_maintenance_mode',
            'backup_database',
            'verify_database_backup',
            'extract_release',
            'run_migrations',
            'rebuild_caches',
            'health_check',
            'rollback_files',
            'rollback_database',
            'health_check',
            'exit_maintenance_mode',
        ], $runtime->calls);

        $this->assertDatabaseHas('update_history', [
            'to_version' => '1.1.0',
            'status' => 'failed',
            'failed_stage' => 'health_check',
            'backup_status' => 'available',
            'rollback_status' => 'succeeded',
            'maintenance_mode_remained' => false,
            'failure_reason' => 'Update failed during [health_check]. Cause: Simulated update runtime failure.. Rollback was attempted.',
        ]);
        $failedHistory = UpdateHistory::query()->where('to_version', '1.1.0')->firstOrFail();
        $this->assertSame('failed', $failedHistory->execution_evidence['health_check'] ?? null);
        $this->assertSame('health_check', $failedHistory->execution_evidence['failure_stage'] ?? null);
        $this->assertSame('Simulated update runtime failure.', $failedHistory->execution_evidence['failure_cause'] ?? null);
        $this->assertSame('RuntimeException', $failedHistory->execution_evidence['failure_exception'] ?? null);
        $this->assertSame('passed', $failedHistory->execution_evidence['rollback_files'] ?? null);
        $this->assertSame('passed', $failedHistory->execution_evidence['rollback_database'] ?? null);
        $this->assertSame('passed', $failedHistory->execution_evidence['rollback_health_check'] ?? null);
        $this->assertDatabaseMissing('system_versions', ['version' => '1.1.0']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'updater.failed']);
    }

    public function test_quiescent_database_rollback_snapshot_captures_writes_before_maintenance_and_never_rewinds_them(): void
    {
        $email = 'pre-maintenance-window-write@example.test';
        $capturedBeforeRelease = false;
        $runtime = new RecordingUpdateRuntime(
            failAt: 'health_check',
            afterFileBackup: static function () use ($email): void {
                // A real public write can still complete while the initial
                // files-only backup is in progress.
                User::factory()->create(['email' => $email, 'is_active' => true]);
            },
            onDatabaseBackup: static function () use ($email, &$capturedBeforeRelease): void {
                $capturedBeforeRelease = User::query()->where('email', $email)->exists();
            },
        );
        $manager = new UpdateManager(
            new UpdatePackageValidator,
            $runtime,
            app(AuditLogger::class),
        );

        try {
            $manager->execute($this->manifest(true), '1.0.0', $this->packagePath);
            $this->fail('Injected health failure must trigger the verified rollback.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('health_check', $exception->getMessage());
        }

        $this->assertTrue($capturedBeforeRelease);
        $this->assertDatabaseHas('users', ['email' => $email]);
        $this->assertSame([
            'preflight',
            'backup_files',
            'enter_maintenance_mode',
            'backup_database',
            'verify_database_backup',
            'extract_release',
            'run_migrations',
            'rebuild_caches',
            'health_check',
            'rollback_files',
            'rollback_database',
            'health_check',
            'exit_maintenance_mode',
        ], $runtime->calls);
        $this->assertDatabaseHas('update_history', [
            'to_version' => '1.1.0',
            'status' => 'failed',
            'failed_stage' => 'health_check',
            'rollback_status' => 'succeeded',
            'maintenance_mode_remained' => false,
        ]);
    }

    public function test_failed_quiescent_database_backup_exits_maintenance_without_activation_or_rollback(): void
    {
        $runtime = new RecordingUpdateRuntime('backup_database');
        $manager = new UpdateManager(
            new UpdatePackageValidator,
            $runtime,
            app(AuditLogger::class),
        );

        try {
            $manager->execute($this->manifest(true), '1.0.0', $this->packagePath);
            $this->fail('A database backup error must stop the update before release mutation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('backup_database', $exception->getMessage());
        }

        $this->assertSame([
            'preflight',
            'backup_files',
            'enter_maintenance_mode',
            'backup_database',
            'exit_maintenance_mode',
        ], $runtime->calls);
        $this->assertDatabaseHas('update_history', [
            'to_version' => '1.1.0',
            'status' => 'failed',
            'failed_stage' => 'backup_database',
            'rollback_status' => 'not_required',
            'maintenance_mode_remained' => false,
        ]);
        $this->assertDatabaseMissing('system_versions', ['version' => '1.1.0']);
    }

    public function test_post_exit_version_failure_never_rolls_back_data_written_after_site_reopened(): void
    {
        $email = 'post-maintenance-write@example.test';
        $runtime = new RecordingUpdateRuntime(
            afterMaintenanceExit: static function () use ($email): void {
                User::factory()->create([
                    'email' => $email,
                    'is_active' => true,
                ]);
            },
        );
        $manager = new UpdateManager(
            new UpdatePackageValidator,
            $runtime,
            app(AuditLogger::class),
        );

        // Simulate a metadata persistence failure after the updater has
        // exited maintenance and a real new business write could occur.
        SystemVersion::creating(static function ($version): void {
            if ($version->version === '1.1.0') {
                throw new RuntimeException('Simulated late version-recording failure.');
            }
        });

        try {
            $manager->execute($this->manifest(true), '1.0.0', $this->packagePath);
            $this->fail('A late version persistence failure should fail the update.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('record_version', $exception->getMessage());
            $this->assertStringContainsString('manual recovery is required', $exception->getMessage());
        } finally {
            SystemVersion::flushEventListeners();
        }

        $this->assertSame(2, count(array_filter(
            $runtime->calls,
            static fn (string $call): bool => $call === 'enter_maintenance_mode',
        )));
        $this->assertNotContains('rollback_files', $runtime->calls);
        $this->assertNotContains('rollback_database', $runtime->calls);
        $this->assertDatabaseHas('users', ['email' => $email]);
        $this->assertDatabaseHas('update_history', [
            'to_version' => '1.1.0',
            'status' => 'failed',
            'failed_stage' => 'record_version',
            'rollback_status' => 'incomplete',
            'maintenance_mode_remained' => true,
        ]);
        $history = UpdateHistory::query()->where('to_version', '1.1.0')->firstOrFail();
        $this->assertSame('skipped_unsafe', $history->execution_evidence['rollback_files'] ?? null);
        $this->assertSame('skipped_unsafe', $history->execution_evidence['rollback_database'] ?? null);
        $this->assertDatabaseMissing('system_versions', ['version' => '1.1.0']);
    }

    public function test_failing_exit_maintenance_may_have_exposed_users_and_cannot_rewind_database(): void
    {
        $runtime = new RecordingUpdateRuntime('exit_maintenance_mode');
        $manager = new UpdateManager(
            new UpdatePackageValidator,
            $runtime,
            app(AuditLogger::class),
        );

        try {
            $manager->execute($this->manifest(true), '1.0.0', $this->packagePath);
            $this->fail('An exit error must not report success.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('exit_maintenance_mode', $exception->getMessage());
            $this->assertStringContainsString('manual recovery is required', $exception->getMessage());
        }

        $this->assertNotContains('rollback_files', $runtime->calls);
        $this->assertNotContains('rollback_database', $runtime->calls);
        $this->assertDatabaseHas('update_history', [
            'to_version' => '1.1.0',
            'status' => 'failed',
            'failed_stage' => 'exit_maintenance_mode',
            'rollback_status' => 'incomplete',
            'maintenance_mode_remained' => true,
        ]);
    }

    public function test_failed_file_rollback_keeps_maintenance_enabled(): void
    {
        $this->assertFailedRollbackKeepsMaintenance('rollback_files');
    }

    public function test_failed_database_rollback_keeps_maintenance_enabled(): void
    {
        $this->assertFailedRollbackKeepsMaintenance('rollback_database');
    }

    private function assertFailedRollbackKeepsMaintenance(string $rollbackStage): void
    {
        $runtime = new RecordingUpdateRuntime('health_check', $rollbackStage);
        $manager = new UpdateManager(
            new UpdatePackageValidator,
            $runtime,
            app(AuditLogger::class),
        );

        try {
            $manager->execute($this->manifest(true), '1.0.0', $this->packagePath);
            $this->fail('An incomplete rollback must not report success.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('manual recovery is required', $exception->getMessage());
            $this->assertStringContainsString('Maintenance mode remains enabled', $exception->getMessage());
            $this->assertStringContainsString('Simulated update runtime failure', $exception->getMessage());
        }

        $this->assertContains('rollback_files', $runtime->calls);
        $this->assertContains('rollback_database', $runtime->calls);
        $this->assertNotContains('exit_maintenance_mode', $runtime->calls);
        $this->assertDatabaseHas('update_history', [
            'to_version' => '1.1.0',
            'status' => 'failed',
            'failed_stage' => 'health_check',
            'rollback_status' => 'incomplete',
            'maintenance_mode_remained' => true,
            'failure_reason' => 'Update failed during [health_check]. Cause: Simulated update runtime failure.. Rollback was attempted. Rollback is incomplete; manual recovery is required. Maintenance mode remains enabled.',
        ]);
        $this->assertDatabaseMissing('system_versions', ['version' => '1.1.0']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'updater.failed']);
    }

    private function manifest(bool $containsMigrations): UpdatePackageManifest
    {
        return new UpdatePackageManifest(
            '1.1.0',
            '1.0.0',
            hash_file('sha256', $this->packagePath),
            'Safe updater test release',
            $containsMigrations,
        );
    }
}

final class RecordingUpdateRuntime implements UpdateRuntime
{
    /**
     * @var array<int, string>
     */
    public array $calls = [];

    private bool $primaryFailureTriggered = false;

    private bool $maintenanceExitNotified = false;

    public function __construct(
        private readonly ?string $failAt = null,
        private readonly ?string $failRollbackAt = null,
        private readonly ?\Closure $afterMaintenanceExit = null,
        private readonly ?\Closure $afterFileBackup = null,
        private readonly ?\Closure $onDatabaseBackup = null,
    ) {}

    public function preflight(UpdatePackageManifest $manifest, string $packagePath): void
    {
        $this->record('preflight');
    }

    public function backupFiles(string $packagePath): string
    {
        $this->record('backup_files');
        if ($this->afterFileBackup !== null) {
            ($this->afterFileBackup)();
        }

        return 'files-backup';
    }

    public function backupDatabase(bool $required): ?string
    {
        $this->record('backup_database');
        if ($this->onDatabaseBackup !== null) {
            ($this->onDatabaseBackup)();
        }

        return $required ? 'database-backup' : null;
    }

    public function enterMaintenanceMode(): void
    {
        $this->record('enter_maintenance_mode');
    }

    public function extractRelease(string $packagePath): void
    {
        $this->record('extract_release');
    }

    public function runMigrations(): void
    {
        $this->record('run_migrations');
    }

    public function rebuildCaches(): void
    {
        $this->record('rebuild_caches');
    }

    public function healthCheck(): void
    {
        $this->record('health_check');
    }

    public function rollbackFiles(string $backupReference): void
    {
        $this->record('rollback_files');
    }

    public function verifyDatabaseBackup(string $backupReference): void
    {
        $this->record('verify_database_backup');
    }

    public function rollbackDatabase(string $backupReference): void
    {
        $this->record('rollback_database');
    }

    public function exitMaintenanceMode(): void
    {
        $this->record('exit_maintenance_mode');
        if (! $this->maintenanceExitNotified) {
            $this->maintenanceExitNotified = true;
            if ($this->afterMaintenanceExit !== null) {
                ($this->afterMaintenanceExit)();
            }
        }
    }

    private function record(string $stage): void
    {
        $this->calls[] = $stage;

        if ($this->failRollbackAt === $stage) {
            throw new RuntimeException('Simulated update runtime failure.');
        }

        if ($this->failAt === $stage && ! $this->primaryFailureTriggered) {
            $this->primaryFailureTriggered = true;
            throw new RuntimeException('Simulated update runtime failure.');
        }
    }
}
