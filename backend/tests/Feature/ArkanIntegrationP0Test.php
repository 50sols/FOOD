<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Arkan\ArkanConnectorSource;
use App\Services\Arkan\ArkanIntegrationSettings;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ArkanIntegrationP0Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    public function test_default_mode_is_native_and_connection_page_is_discoverable(): void
    {
        $admin = $this->admin('SUPER_ADMIN');

        $this->actingAs($admin)->get('/admin/settings')
            ->assertOk()
            ->assertSee('data-setting="arkan_integration"', false);

        $this->actingAs($admin)->get('/admin/settings/arkan')
            ->assertOk()
            ->assertSee('FOODEX native mode')
            ->assertSee('data-arkan-integration="p0"', false);

        $snapshot = app(ArkanIntegrationSettings::class)->snapshot();
        $this->assertFalse($snapshot['enabled']);
        $this->assertFalse($snapshot['customers_enabled']);
        $this->assertFalse($snapshot['products_enabled']);
        $this->assertDatabaseMissing('settings', ['key' => ArkanIntegrationSettings::KEY]);
    }

    public function test_only_super_admin_can_read_change_or_probe_connection(): void
    {
        $user = $this->admin('B2B_ADMIN');

        $this->actingAs($user)->get('/admin/settings/arkan')->assertForbidden();
        $this->actingAs($user)->put('/admin/settings/arkan', $this->connectionInput())->assertForbidden();
        $this->actingAs($user)->post('/admin/settings/arkan/test', ['environment' => 'local'])->assertForbidden();
        $this->actingAs($user)->post('/admin/settings/arkan/schema', ['environment' => 'local'])->assertForbidden();
    }

    public function test_credentials_are_encrypted_and_local_and_production_do_not_overlap(): void
    {
        $admin = $this->admin('SUPER_ADMIN');

        $this->actingAs($admin)
            ->put('/admin/settings/arkan', $this->connectionInput(['password' => 'a-private-sql-password']))
            ->assertRedirect(route('admin.arkan-integration.index'));

        $setting = Setting::query()->where('key', ArkanIntegrationSettings::KEY)->firstOrFail();
        $this->assertTrue((bool) $setting->is_secret);
        $this->assertStringNotContainsString('a-private-sql-password', $setting->value);
        // A MySQL JSON column must receive a valid JSON-encoded ciphertext string.
        $ciphertext = json_decode($setting->value, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsString($ciphertext);
        $this->assertStringContainsString('a-private-sql-password', Crypt::decryptString($ciphertext));

        $this->actingAs($admin)
            ->put('/admin/settings/arkan', $this->connectionInput([
                'environment' => 'production',
                'mode' => 'connector_api',
                'endpoint' => 'https://arkan.example.test/api',
                'token' => 'prod-private-token',
                'password' => '',
            ]))
            ->assertRedirect(route('admin.arkan-integration.index'));

        $settings = app(ArkanIntegrationSettings::class);
        $this->assertSame('a-private-sql-password', $settings->connection('local')['password']);
        $this->assertSame('prod-private-token', $settings->connection('production')['token']);
        $this->assertFalse($settings->snapshot()['enabled']);
        $this->assertFalse($settings->snapshot()['products_enabled']);

        $this->actingAs($admin)->get('/admin/settings/arkan?environment=local')
            ->assertOk()
            ->assertSee('127.0.0.1')
            ->assertDontSee('prod-private-token');

        $this->actingAs($admin)->get('/admin/settings/arkan')
            ->assertOk()
            ->assertDontSee('prod-private-token')
            ->assertDontSee('a-private-sql-password');
    }

    public function test_connector_probe_and_whitelisted_schema_are_read_only(): void
    {
        config()->set('arkan.allow_real_source_trials', true);
        Http::fake([
            'https://arkan.example.test/api/v1/health' => Http::response(['ok' => true, 'database' => 'Foodex']),
            'https://arkan.example.test/api/v1/schema' => Http::response([
                'ok' => true,
                'tables' => [
                    ['name' => 'wh_Customers', 'columns' => [['name' => 'ID', 'type' => 'int']]],
                    ['name' => 'secrets', 'columns' => [['name' => 'password', 'type' => 'nvarchar']]],
                ],
            ]),
        ]);

        $admin = $this->admin('SUPER_ADMIN');
        $this->actingAs($admin)->put('/admin/settings/arkan', $this->connectionInput([
            'mode' => 'connector_api',
            'endpoint' => 'https://arkan.example.test/api',
            'token' => 'test-private-token',
        ]))->assertRedirect();

        $this->actingAs($admin)->post('/admin/settings/arkan/test', ['environment' => 'local'])
            ->assertRedirect()
            ->assertSessionHas('arkan_probe');

        $this->actingAs($admin)->post('/admin/settings/arkan/schema', ['environment' => 'local'])
            ->assertRedirect()
            ->assertSessionHas('arkan_schema', static fn (array $tables): bool => count($tables) === 1
                && $tables[0]['name'] === 'wh_Customers');

        $this->actingAs($admin)->get('/admin/settings/arkan')
            ->assertOk()
            ->assertDontSee('test-private-token');

        Http::assertSentCount(3);
        Http::assertSent(static fn ($request): bool => $request->method() === 'GET'
            && str_ends_with($request->url(), '/v1/schema'));
        $this->assertDatabaseMissing('settings', ['key' => 'arkan_import_started']);
    }

    public function test_no_real_connection_probe_or_schema_discovery_before_p3_authorization(): void
    {
        config()->set('arkan.allow_real_source_trials', false);
        Http::fake();

        $admin = $this->admin('SUPER_ADMIN');
        $this->actingAs($admin)->post('/admin/settings/arkan/test', ['environment' => 'local'])
            ->assertSessionHas('arkan_error');
        $this->actingAs($admin)->post('/admin/settings/arkan/schema', ['environment' => 'local'])
            ->assertSessionHas('arkan_error');
        Http::assertNothingSent();
    }

    public function test_invalid_connector_scheme_fails_without_exposing_credential(): void
    {
        config()->set('arkan.allow_real_source_trials', true);
        $admin = $this->admin('SUPER_ADMIN');
        $this->actingAs($admin)->put('/admin/settings/arkan', $this->connectionInput([
            'mode' => 'connector_api',
            'endpoint' => 'http://example.test/api',
            'token' => 'test-private-token',
        ]))->assertRedirect();

        $this->actingAs($admin)->post('/admin/settings/arkan/test', ['environment' => 'local'])
            ->assertSessionHas('arkan_error');

        $this->actingAs($admin)->get('/admin/settings/arkan')->assertDontSee('test-private-token');
    }

    public function test_connector_rejects_decimal_and_scientific_source_ids(): void
    {
        $source = app(ArkanConnectorSource::class);
        $connection = ['endpoint' => 'https://arkan.example.test/api', 'token' => 'fake-read-token'];

        foreach (['9.5', '1e4', '9999999999999999999999999'] as $badId) {
            Http::fake([
                'https://arkan.example.test/api/v1/rows*' => Http::response([
                    'ok' => true,
                    'rows' => [['ID' => $badId, 'Name_Ar' => 'Bad source identifier']],
                    'next_cursor' => null,
                ]),
            ]);

            $blocked = false;
            try {
                $source->page($connection, 'wh_Customers');
            } catch (RuntimeException $exception) {
                $blocked = true;
            }
            $this->assertTrue($blocked, 'Expected malformed Arkan ID to be rejected.');
        }
    }

    public function test_settings_save_updates_the_latest_row_if_old_duplicate_global_setting_exists(): void
    {
        $settings = app(ArkanIntegrationSettings::class);
        $settings->save($this->connectionInput(['host' => '127.0.0.1']));
        $first = Setting::query()->where('key', ArkanIntegrationSettings::KEY)->firstOrFail();
        Setting::query()->create([
            'store_id' => null,
            'key' => ArkanIntegrationSettings::KEY,
            'value' => $first->value,
            'is_secret' => true,
        ]);

        $settings->save($this->connectionInput(['host' => 'arkan-updated.example.test']));
        $this->assertSame('arkan-updated.example.test', $settings->snapshot()['connection']['host']);
        $this->assertSame(2, $settings->snapshot()['revision']);
    }

    public function test_master_off_remains_available_when_runtime_approval_is_revoked(): void
    {
        $admin = $this->admin('SUPER_ADMIN');
        config()->set('arkan.allow_runtime_authority', true);

        $enabled = $this->connectionInput([
            'enabled' => 1,
            'products_enabled' => 1,
            'price_authority_enabled' => 1,
        ]);

        $this->actingAs($admin)->put('/admin/settings/arkan', $enabled)->assertRedirect();
        $this->assertTrue(app(ArkanIntegrationSettings::class)->snapshot()['enabled']);

        config()->set('arkan.allow_runtime_authority', false);
        $this->actingAs($admin)->put('/admin/settings/arkan', [
            ...$enabled,
            'enabled' => 0,
        ])->assertRedirect();

        $this->assertFalse(app(ArkanIntegrationSettings::class)->snapshot()['enabled']);

        $this->actingAs($admin)->put('/admin/settings/arkan', $enabled)
            ->assertSessionHasErrors('price_authority_enabled');
        $this->assertFalse(app(ArkanIntegrationSettings::class)->snapshot()['enabled']);
    }

    /** @return array<string,mixed> */
    private function connectionInput(array $overrides = []): array
    {
        return array_merge([
            'enabled' => 0,
            'environment' => 'local',
            'mode' => 'direct_sql',
            'host' => '127.0.0.1',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'readonly',
            'password' => '',
            'endpoint' => '',
            'token' => '',
        ], $overrides);
    }

    private function admin(string $role): User
    {
        $user = User::query()->create([
            'name' => 'Arkan P0 Tester',
            'email' => strtolower($role).'@arkan.example.test',
            'password' => 'password',
            'locale' => 'en',
            'is_active' => true,
        ]);
        $user->roles()->attach(Role::query()->where('code', $role)->firstOrFail());

        return $user;
    }
}
