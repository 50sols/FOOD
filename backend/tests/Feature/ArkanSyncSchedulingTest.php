<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanScheduledSyncJob;
use App\Services\Arkan\ArkanSyncCoordinator;
use App\Services\Arkan\ArkanSyncScheduleService;
use App\Services\WholesalePrincipal;
use Carbon\CarbonImmutable;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ArkanSyncSchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    public function test_super_admin_can_open_schedules_and_filtered_reports_in_both_locales(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $this->actingAs($admin)->get('/admin/settings/arkan?tab=schedules')
            ->assertOk()
            ->assertSee('Sync schedules')
            ->assertSee('Every minute')
            ->assertSee('data-arkan-integration="p0"', false);
        $this->actingAs($admin)->get('/admin/settings/arkan?tab=reports')
            ->assertOk()->assertSee('Synchronization results summary');

        $admin->forceFill(['locale' => 'ar'])->save();
        $this->actingAs($admin)->get('/admin/settings/arkan?tab=schedules')
            ->assertOk()->assertSee('جدولة المزامنة')->assertSee('كل دقيقة');
        $this->actingAs($admin)->get('/admin/settings/arkan?tab=reports')
            ->assertOk()->assertSee('تقرير عمليات مزامنة أركان');
    }

    public function test_schedule_writes_and_reports_are_super_admin_only(): void
    {
        $other = $this->admin('B2B_ADMIN');
        $this->actingAs($other)->get('/admin/settings/arkan?tab=reports')->assertForbidden();
        $this->actingAs($other)->get('/admin/settings/arkan?tab=schedules')->assertForbidden();
        $this->actingAs($other)->put(route('admin.arkan-integration.schedules.update'), [
            ...$this->scheduleInput(),
            'store_id' => app(WholesalePrincipal::class)->storeId(),
        ])->assertForbidden();
        $this->assertDatabaseCount('arkan_sync_schedules', 0);
    }

    public function test_independent_minute_and_hourly_schedules_can_be_saved_while_source_trials_are_locked(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $storeId = app(WholesalePrincipal::class)->storeId();

        $this->actingAs($admin)->put(route('admin.arkan-integration.schedules.update'), [
            ...$this->scheduleInput(),
            'store_id' => $storeId,
            'interval_minutes' => 1,
            'enabled' => 1,
        ])->assertRedirect(route('admin.arkan-integration.index', ['tab' => 'schedules']));
        $this->actingAs($admin)->put(route('admin.arkan-integration.schedules.update'), [
            ...$this->scheduleInput(),
            'domain' => 'assignments',
            'store_id' => $storeId,
            'interval_minutes' => 360,
            'enabled' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('arkan_sync_schedules', [
            'environment' => 'local', 'domain' => 'customers',
            'store_id' => $storeId, 'interval_minutes' => 1, 'enabled' => 1,
        ]);
        $this->assertDatabaseHas('arkan_sync_schedules', [
            'environment' => 'local', 'domain' => 'assignments',
            'store_id' => $storeId, 'interval_minutes' => 360, 'enabled' => 1,
        ]);

        // Reconfiguration updates the same scoped schedule, not a duplicate.
        $this->actingAs($admin)->put(route('admin.arkan-integration.schedules.update'), [
            ...$this->scheduleInput(),
            'store_id' => $storeId,
            'interval_minutes' => 15,
        ])->assertRedirect();
        $this->assertDatabaseCount('arkan_sync_schedules', 2);
        $this->assertDatabaseHas('arkan_sync_schedules', [
            'domain' => 'customers', 'interval_minutes' => 15, 'enabled' => 0,
            'next_due_at' => null,
        ]);

        Queue::fake();
        $this->assertSame(0, app(ArkanSyncScheduleService::class)->dispatchDue());
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('arkan_sync_runs', 0);
    }

    public function test_products_require_a_real_wholesale_catalog_and_unit_before_schedule(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $storeId = app(WholesalePrincipal::class)->storeId();

        $this->actingAs($admin)->put(route('admin.arkan-integration.schedules.update'), [
            ...$this->scheduleInput(),
            'domain' => 'products',
            'store_id' => $storeId,
            'enabled' => 1,
        ])->assertSessionHasErrors('catalog_id');
        $this->actingAs($admin)->put(route('admin.arkan-integration.schedules.update'), [
            ...$this->scheduleInput(),
            'domain' => 'stock',
            'store_id' => $storeId,
            'interval_minutes' => 1,
            'enabled' => 1,
        ])->assertSessionHasErrors('domain');
        $this->assertDatabaseCount('arkan_sync_schedules', 0);
    }

    public function test_filtered_report_uses_persisted_runs_and_never_calls_external_source(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $storeId = app(WholesalePrincipal::class)->storeId();
        $this->insertRun('customers', 'completed', $storeId, ['read' => 23, 'created' => 3, 'conflicts' => 1]);
        $this->insertRun('products', 'failed', $storeId, ['read' => 5, 'created' => 0, 'conflicts' => 2]);

        $this->actingAs($admin)->get('/admin/settings/arkan?tab=reports&report_domain=customers&report_status=completed')
            ->assertOk()
            ->assertSee('Records read')
            ->assertSee('23')
            ->assertSee('3')
            ->assertSee('1')
            ->assertSee('Records added');
        $this->assertDatabaseCount('arkan_sync_runs', 2);
    }

    public function test_first_run_can_be_scheduled_for_an_exact_future_kuwait_time(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $start = CarbonImmutable::now('Asia/Kuwait')->addDay()->setTime(9, 15);
        $storeId = app(WholesalePrincipal::class)->storeId();
        $this->actingAs($admin)->put(route('admin.arkan-integration.schedules.update'), [
            ...$this->scheduleInput(), 'store_id' => $storeId, 'enabled' => 1,
            'interval_minutes' => 1440,
            'first_run_at' => $start->format('Y-m-d\TH:i'),
        ])->assertRedirect();
        $row = DB::table('arkan_sync_schedules')->where('domain', 'customers')->first();
        $this->assertSame($start->utc()->format('Y-m-d H:i'),
            CarbonImmutable::parse($row->next_due_at, 'UTC')->format('Y-m-d H:i'));
        $this->assertSame($start->addDay()->utc()->format('Y-m-d H:i'),
            ArkanSyncScheduleService::nextDueAt(
                $row->first_run_at, 1440, $start->addMinutes(2)->utc(),
            )->format('Y-m-d H:i'));
    }

    public function test_enabling_sources_without_redis_queue_cannot_dispatch_on_web_heartbeat(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $storeId = app(WholesalePrincipal::class)->storeId();
        app(ArkanSyncScheduleService::class)->save([
            ...$this->scheduleInput(), 'store_id' => $storeId, 'enabled' => true,
        ], (int) $admin->id);

        config()->set('arkan.allow_real_source_trials', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'port' => 1433,
            'database' => 'Foodex', 'username' => 'read_only',
            'enabled' => true, 'customers_enabled' => true,
        ]);

        config()->set('queue.default', 'sync');
        Queue::fake();
        $this->assertSame(0, app(ArkanSyncScheduleService::class)->dispatchDue());
        Queue::assertNothingPushed();
        $this->assertDatabaseHas('arkan_sync_schedules', ['domain' => 'customers', 'last_status' => 'configured']);

        // With the separately approved trial toggle, an async backend may
        // queue a job without touching SQL Server in a PHP web request.
        config()->set('queue.default', 'redis');
        $this->assertSame(0, app(ArkanSyncScheduleService::class)->dispatchDue());
        config()->set('queue.connections.redis.retry_after', 360);
        $this->assertSame(1, app(ArkanSyncScheduleService::class)->dispatchDue());
        Queue::assertPushed(ArkanScheduledSyncJob::class, 1);
        $this->assertSame(0, app(ArkanSyncScheduleService::class)->dispatchDue());
        $this->assertDatabaseHas('arkan_sync_schedules', ['domain' => 'customers', 'last_status' => 'queued']);
        $this->assertDatabaseCount('arkan_sync_runs', 0);
    }

    public function test_scheduled_apply_needs_distinct_authorization_from_read_only_source_preview(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $storeId = app(WholesalePrincipal::class)->storeId();
        app(ArkanSyncScheduleService::class)->save([
            ...$this->scheduleInput(), 'store_id' => $storeId,
            'mode' => 'apply', 'enabled' => true, 'interval_minutes' => 1,
        ], (int) $admin->id);
        config()->set('arkan.allow_real_source_trials', true);
        config()->set('queue.default', 'redis');
        config()->set('queue.connections.redis.retry_after', 360);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'port' => 1433,
            'database' => 'Foodex', 'username' => 'read_only',
            'enabled' => true, 'customers_enabled' => true,
        ]);

        Queue::fake();
        $this->assertSame(0, app(ArkanSyncScheduleService::class)->dispatchDue());
        Queue::assertNothingPushed();
        $this->assertDatabaseHas('arkan_sync_schedules', ['domain' => 'customers', 'last_status' => 'configured']);
    }

    public function test_missing_queue_worker_stalls_without_replaying_ambiguous_source_import(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $storeId = app(WholesalePrincipal::class)->storeId();
        app(ArkanSyncScheduleService::class)->save([
            ...$this->scheduleInput(), 'store_id' => $storeId, 'enabled' => true,
        ], (int) $admin->id);
        DB::table('arkan_sync_schedules')->update([
            'last_status' => 'running',
            'last_queued_at' => now()->subMinutes(12),
            'next_due_at' => null,
        ]);

        $service = app(ArkanSyncScheduleService::class);
        $this->assertSame(1, $service->markTimedOut());
        $this->assertDatabaseHas('arkan_sync_schedules', [
            'domain' => 'customers', 'last_status' => 'stalled',
            'last_error_code' => 'worker_timeout', 'next_due_at' => null,
        ]);
        $this->assertSame(0, $service->markTimedOut());
        $this->assertDatabaseCount('arkan_sync_runs', 0);
    }

    public function test_scheduled_read_stops_before_source_access_if_connection_is_revoked(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $storeId = app(WholesalePrincipal::class)->storeId();
        $service = app(ArkanSyncScheduleService::class);
        $service->save([
            ...$this->scheduleInput(), 'store_id' => $storeId, 'enabled' => true,
        ], (int) $admin->id);

        config()->set('arkan.allow_real_source_trials', true);
        config()->set('queue.default', 'redis');
        config()->set('queue.connections.redis.retry_after', 360);
        $settings = app(ArkanIntegrationSettings::class);
        $profile = [
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'port' => 1433,
            'database' => 'Foodex', 'username' => 'read_only',
            'enabled' => true, 'customers_enabled' => true,
        ];
        $settings->save($profile);

        $schedule = DB::table('arkan_sync_schedules')->first();
        $token = (string) Str::uuid();
        DB::table('arkan_sync_schedules')->where('id', $schedule->id)->update([
            'last_status' => 'running', 'dispatch_token' => $token,
        ]);
        $settings->save([...$profile, 'enabled' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Arkan schedule changed or was disabled; import stopped.');
        // A revoked profile must abort before the coordinator opens a SQL Server connection.
        app(ArkanSyncCoordinator::class)->run(
            'customers', 'local', 'preview', $storeId, null, null,
            (int) $admin->id, (int) $schedule->id, $token,
        );
    }

    public function test_disabled_super_admin_cannot_trigger_previously_saved_schedule(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $storeId = app(WholesalePrincipal::class)->storeId();
        app(ArkanSyncScheduleService::class)->save([
            ...$this->scheduleInput(), 'store_id' => $storeId,
            'enabled' => true,
        ], (int) $admin->id);
        config()->set('arkan.allow_real_source_trials', true);
        config()->set('queue.default', 'redis');
        config()->set('queue.connections.redis.retry_after', 360);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'port' => 1433,
            'database' => 'Foodex', 'username' => 'read_only',
            'enabled' => true, 'customers_enabled' => true,
        ]);

        $admin->forceFill(['is_active' => false])->save();
        Queue::fake();
        $this->assertSame(0, app(ArkanSyncScheduleService::class)->dispatchDue());
        Queue::assertNothingPushed();
        $this->assertDatabaseHas('arkan_sync_schedules', [
            'domain' => 'customers', 'last_status' => 'configured',
        ]);
    }

    public function test_queued_schedule_can_be_stopped_but_not_rescheduled_while_in_flight(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        $storeId = app(WholesalePrincipal::class)->storeId();
        app(ArkanSyncScheduleService::class)->save([
            ...$this->scheduleInput(), 'store_id' => $storeId, 'enabled' => true,
        ], (int) $admin->id);
        DB::table('arkan_sync_schedules')->update(['last_status' => 'queued']);

        $this->actingAs($admin)->put(route('admin.arkan-integration.schedules.update'), [
            ...$this->scheduleInput(), 'store_id' => $storeId,
            'enabled' => 1, 'interval_minutes' => 5,
        ])->assertSessionHasErrors('schedule');
        $this->assertDatabaseHas('arkan_sync_schedules', ['domain' => 'customers', 'enabled' => 1]);

        // Emergency OFF must succeed even when a job is queued.
        $this->actingAs($admin)->put(route('admin.arkan-integration.schedules.update'), [
            ...$this->scheduleInput(), 'store_id' => $storeId, 'enabled' => 0,
        ])->assertRedirect();
        $this->assertDatabaseHas('arkan_sync_schedules', [
            'domain' => 'customers', 'enabled' => 0,
            'last_status' => 'paused', 'dispatch_token' => null,
            'next_due_at' => null,
        ]);
    }

    /** @return array<string,mixed> */
    private function scheduleInput(): array
    {
        return [
            'environment' => 'local',
            'domain' => 'customers',
            'interval_minutes' => 60,
            'mode' => 'preview',
        ];
    }

    /** @param array<string,int> $summary */
    private function insertRun(string $domain, string $status, int $storeId, array $summary): void
    {
        DB::table('arkan_sync_runs')->insert([
            'id' => (string) Str::uuid(),
            'environment' => 'local',
            'domain' => $domain,
            'mode' => 'preview',
            'status' => $status,
            'source_identity' => 'foodex_sqlserver:Foodex',
            'store_id' => $storeId,
            'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function admin(string $role): User
    {
        $user = User::query()->create([
            'name' => 'Arkan Scheduling Tester',
            'email' => strtolower($role).'@arkan-schedule.example.test',
            'password' => 'password',
            'locale' => 'en',
            'is_active' => true,
        ]);
        $user->roles()->attach(Role::query()->where('code', $role)->firstOrFail());

        return $user;
    }
}
