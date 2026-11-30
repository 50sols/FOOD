<?php

namespace Tests\Feature;

use App\Services\Arkan\ArkanAdditiveMaterializer;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanManagedProductGuard;
use App\Services\Arkan\ArkanPriceAuthority;
use App\Services\Arkan\ArkanStockAuthority;
use App\Services\Arkan\ArkanStockObservations;
use App\Services\Arkan\ArkanSyncCoordinator;
use App\Services\WholesalePrincipal;
use Carbon\CarbonImmutable;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ArkanAdditiveMaterializerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreReferenceSeeder::class);
    }

    public function test_additive_customer_import_preserves_existing_data_and_maps_address_once(): void
    {
        $importer = app(ArkanAdditiveMaterializer::class);
        $source = [
            'ID' => 19273,
            'Name_Ar' => 'Test wholesale buyer',
            'Mobile' => '0990019273',
            'Address' => 'Synthetic Test Road',
        ];

        $first = $importer->apply('customers', [$source], 1);
        $this->assertSame(1, $first['created']);
        $this->assertSame(1, DB::table('customers')->where('name', 'Test wholesale buyer')->count());
        $this->assertSame(1, DB::table('b2b_accounts')->count());
        $this->assertSame(1, DB::table('addresses')->count());

        DB::table('customers')->where('name', 'Test wholesale buyer')->update(['name' => 'Manually edited']);
        $repeat = $importer->apply('customers', [array_merge($source, ['Name_Ar' => 'Changed in source'])], 1);

        $this->assertSame(0, $repeat['created']);
        $this->assertSame(1, $repeat['linked']);
        $this->assertSame(1, DB::table('customers')->count());
        $this->assertSame(1, DB::table('addresses')->count());
        $this->assertSame('Manually edited', DB::table('customers')->value('name'));
    }

    public function test_rep_import_and_customer_assignment_events_are_append_only(): void
    {
        $engine = app(ArkanAdditiveMaterializer::class);
        $engine->apply('customers', [['ID' => 908, 'Name_Ar' => 'Synthetic B2B']], 1);
        $engine->apply('representatives', [
            ['ID' => 12, 'Name_Ar' => 'Representative One'],
            ['ID' => 13, 'Name_Ar' => 'Representative Two'],
        ], 1);

        $a = $engine->apply('assignments', [['ID' => 908, 'SalesRepId' => 12]], 1);
        $this->assertSame(1, $a['created']);
        $engine->apply('assignments', [['ID' => 908, 'SalesRepId' => 12]], 1);
        $this->assertSame(1, DB::table('arkan_rep_assignment_events')->count());

        $b = $engine->apply('assignments', [['ID' => 908, 'SalesRepId' => 13]], 1);
        $this->assertSame(1, $b['created']);
        $this->assertSame([1, 2], DB::table('arkan_rep_assignment_events')
            ->orderBy('sequence')->pluck('sequence')->map(static fn ($x): int => (int) $x)->all());
        $this->assertSame(2, DB::table('arkan_sales_representatives')->count());
        $this->assertSame(1, DB::table('customers')->count());
    }

    public function test_assignment_sync_rejects_corrupted_b2b_identity_even_without_customer_import(): void
    {
        $engine = app(ArkanAdditiveMaterializer::class);
        $engine->apply('customers', [['ID' => 913, 'Name_Ar' => 'Buyer One']], 1);
        $engine->apply('customers', [['ID' => 914, 'Name_Ar' => 'Buyer Two']], 1);
        $engine->apply('representatives', [['ID' => 95, 'Name_Ar' => 'Arkan Rep']], 1);

        $otherId = DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')->where('source_key', '914')
            ->where('target_table', 'b2b_customers')->value('target_id');
        DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')->where('source_key', '913')
            ->where('target_table', 'b2b_customers')->update(['target_id' => $otherId]);

        $result = $engine->apply('assignments', [['ID' => 913, 'SalesRepId' => 95]], 1);
        $this->assertSame(1, $result['conflicts']);
        $this->assertSame(0, DB::table('arkan_rep_assignment_events')->count());
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Customers', 'source_key' => '913',
            'reason' => 'inconsistent_assignment_source_mapping',
        ]);
    }

    public function test_missing_assignment_column_cannot_erase_the_last_known_representative(): void
    {
        $engine = app(ArkanAdditiveMaterializer::class);
        $engine->apply('customers', [['ID' => 909, 'Name_Ar' => 'Synthetic Assigned Buyer']], 1);
        $engine->apply('representatives', [['ID' => 25, 'Name_Ar' => 'Synthetic Agent']], 1);
        $engine->apply('assignments', [['ID' => 909, 'SalesRepId' => 25]], 1);

        $result = $engine->apply('assignments', [['ID' => 909, 'Name_Ar' => 'Missing column']], 1);

        $this->assertSame(1, $result['conflicts']);
        $this->assertSame(1, DB::table('arkan_rep_assignment_events')->count());
        $this->assertSame(25, (int) DB::table('arkan_sales_representatives')
            ->where('id', DB::table('arkan_rep_assignment_events')->value('representative_id'))
            ->value('source_key'));
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Customers',
            'source_key' => '909',
            'reason' => 'missing_assignment_column',
        ]);
    }

    public function test_corrupted_b2b_mapping_is_quarantined_without_linking_another_customer_account(): void
    {
        $importer = app(ArkanAdditiveMaterializer::class);
        $importer->apply('customers', [['ID' => 701, 'Name_Ar' => 'B2B One']], 1);
        $importer->apply('customers', [['ID' => 702, 'Name_Ar' => 'B2B Two']], 1);

        $other = (int) DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')
            ->where('source_key', '702')
            ->where('target_table', 'b2b_customers')->value('target_id');
        DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')
            ->where('source_key', '701')
            ->where('target_table', 'b2b_customers')
            ->update(['target_id' => $other]);

        $result = $importer->apply('customers', [['ID' => 701, 'Name_Ar' => 'B2B One']], 1);
        $this->assertSame(1, $result['conflicts']);
        $this->assertSame(2, DB::table('b2b_accounts')->count());
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Customers', 'source_key' => '701',
            'reason' => 'inconsistent_historical_source_mapping',
        ]);
    }

    public function test_import_rejects_source_customer_linked_to_native_b2c_identity(): void
    {
        $id = (int) DB::table('customers')->insertGetId([
            'name' => 'Retail-only', 'type' => 'b2c',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver',
            'source_table' => 'wh_Customers', 'source_key' => '703',
            'target_table' => 'customers', 'target_id' => $id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $result = app(ArkanAdditiveMaterializer::class)->apply(
            'customers', [['ID' => 703, 'Name_Ar' => 'Arkan Source']], 1,
        );
        $this->assertSame(1, $result['conflicts']);
        $this->assertSame(0, DB::table('b2b_accounts')->count());
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Customers', 'source_key' => '703',
            'reason' => 'non_b2b_customer_link',
        ]);
    }

    public function test_mismatched_platform_customer_link_is_quarantined_before_customer_360_update(): void
    {
        $engine = app(ArkanAdditiveMaterializer::class);
        $engine->apply('customers', [['ID' => 811, 'Name_Ar' => 'Customer A']], 1);
        $engine->apply('customers', [['ID' => 812, 'Name_Ar' => 'Customer B']], 1);

        $otherPlatformId = DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')->where('source_key', '812')
            ->where('target_table', 'platform_customers')->value('target_id');
        DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')->where('source_key', '811')
            ->where('target_table', 'platform_customers')
            ->update(['target_id' => $otherPlatformId]);

        $result = $engine->apply('customers', [['ID' => 811, 'Name_Ar' => 'Customer A']], 1);
        $this->assertSame(1, $result['conflicts']);
        $this->assertSame(2, DB::table('platform_customers')->count());
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Customers', 'source_key' => '811',
            'reason' => 'inconsistent_historical_source_mapping',
        ]);
    }

    public function test_existing_native_account_with_missing_b2b_owner_is_not_reused_without_link(): void
    {
        $engine = app(ArkanAdditiveMaterializer::class);
        $engine->apply('customers', [['ID' => 930, 'Name_Ar' => 'Owner A']], 1);
        $engine->apply('customers', [['ID' => 931, 'Name_Ar' => 'Owner B']], 1);

        $targetCustomerId = (int) DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')->where('source_key', '930')
            ->where('target_table', 'customers')->value('target_id');
        // Remove the direct account provenance: only the native existing record
        // remains. A missing B2B owner must be quarantined as well.
        DB::table('arkan_import_links')->where('source_key', '930')
            ->where('target_table', 'b2b_accounts')->delete();
        DB::table('b2b_accounts')->where('customer_id', $targetCustomerId)
            ->update(['b2b_customer_id' => null]);

        $result = $engine->apply('customers', [['ID' => 930, 'Name_Ar' => 'Owner A']], 1);
        $this->assertSame(1, $result['conflicts']);
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Customers',
            'source_key' => '930',
            'reason' => 'inconsistent_native_b2b_account_owner',
        ]);
        $this->assertSame(2, DB::table('b2b_accounts')->count());
    }

    public function test_customer_phone_collision_is_quarantined_without_merge_or_overwrite(): void
    {
        DB::table('customers')->insert([
            'name' => 'FOODEX Native',
            'type' => 'b2b',
            'phone' => '099123456',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $engine = app(ArkanAdditiveMaterializer::class);
        $first = $engine->apply('customers', [[
            'ID' => 55,
            'Name_Ar' => 'Arkan duplicate',
            'Mobile' => '099123456',
        ]], 1);
        $second = $engine->apply('customers', [[
            'ID' => 55,
            'Name_Ar' => 'Arkan duplicate',
            'Mobile' => '099123456',
        ]], 1);
        $this->assertSame(1, $first['conflicts']);
        $this->assertSame(1, $second['conflicts']);
        $this->assertSame(1, DB::table('customers')->count());
        $this->assertSame('FOODEX Native', DB::table('customers')->value('name'));
        $this->assertSame(1, DB::table('arkan_import_conflicts')->count());
    }

    public function test_product_import_appends_price_observations_but_preserves_native_price(): void
    {
        $typeId = DB::table('store_types')->where('code', 'B2B')->value('id');
        $storeId = DB::table('stores')->insertGetId([
            'store_type_id' => $typeId,
            'code' => 'ARKAN-TEST-STORE',
            'name' => 'Synthetic B2B',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $catalogId = DB::table('catalogs')->insertGetId([
            'store_id' => $storeId,
            'channel' => 'b2b',
            'code' => 'ARKAN-TEST',
            'name' => 'Arkan synthetic catalog',
            'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = DB::table('units')->insertGetId([
            'code' => 'ARKAN-UNIT',
            'name' => 'Synthetic Unit',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $importer = app(ArkanAdditiveMaterializer::class);
        $row = ['ID' => 54, 'Name_Ar' => 'Synthetic product', 'Pkg1Price5' => 12.500];
        $this->assertSame(1, $importer->apply('products', [$row], $storeId, $catalogId, $unitId)['created']);
        $this->assertSame(1, DB::table('arkan_price_observations')->count());
        $this->assertSame(12.5, (float) DB::table('store_products')->value('price'));
        // A source price must never leak into the native per-package price override.
        $this->assertDatabaseHas('product_selling_units', [
            'product_id' => (int) DB::table('products')->value('id'),
            'code' => 'PKG1', 'price' => null, 'is_base' => true,
        ]);

        DB::table('store_products')->update(['price' => 99.0]);
        $importer->apply('products', [$row], $storeId, $catalogId, $unitId);
        $this->assertSame(1, DB::table('arkan_price_observations')->count());

        $importer->apply('products', [[...$row, 'Pkg1Price5' => 14.25]], $storeId, $catalogId, $unitId);
        $this->assertSame(2, DB::table('arkan_price_observations')->count());
        $this->assertSame(99.0, (float) DB::table('store_products')->value('price'));

        $productId = (int) DB::table('products')->value('id');
        $original = [
            $storeId.':'.$productId => [
                'price' => 99.0,
                'minimum_quantity' => 1.0,
                'ordering_increment' => 1.0,
                'pack_size' => 1.0,
                'case_size' => null,
                'pack_label' => null,
                'retail_reference_price' => null,
            ],
        ];
        config()->set('arkan.allow_runtime_authority', true);
        $settings = app(ArkanIntegrationSettings::class);
        $config = [
            'environment' => 'local',
            'mode' => 'direct_sql',
            'host' => '127.0.0.1',
            'database' => 'Foodex',
            'port' => 1433,
            'username' => 'read_only',
            'endpoint' => '',
            'enabled' => true,
            'products_enabled' => true,
            'price_authority_enabled' => true,
        ];
        $settings->save($config);

        $targets = [['store_id' => (int) $storeId, 'product_id' => $productId]];
        $applied = app(ArkanPriceAuthority::class)->apply($original, $targets, null);
        $this->assertSame(14.25, $applied[$storeId.':'.$productId]['price']);
        // An explicitly assigned B2B price tier must never silently use tier 5.
        $unmappedTierRejected = false;
        try {
            app(ArkanPriceAuthority::class)->apply($original, $targets, 999999);
        } catch (HttpException $exception) {
            $unmappedTierRejected = $exception->getStatusCode() === 409;
        }
        $this->assertTrue($unmappedTierRejected);

        $previousLocale = app()->getLocale();
        app()->setLocale('ar');
        $blocked = false;
        try {
            app(ArkanManagedProductGuard::class)->assertPriceEditable($productId);
        } catch (ValidationException $exception) {
            $blocked = true;
            $message = $exception->errors()['price'][0] ?? null;
            $this->assertSame(__('arkan_integration.managed_price_edit_blocked'), $message);
            $this->assertStringContainsString('أركان', $message);
        }
        $this->assertTrue($blocked);

        // Runtime approval can be revoked independently of saved integration settings.
        // Until an administrator changes the master switch, FOODEX still must fall back
        // to native prices, stock and edit permissions without contacting Arkan.
        $settings->save([...$config, 'stock_authority_enabled' => true]);
        app(ArkanStockObservations::class)->append(
            $productId, '54', 'synthetic-warehouse', '35', CarbonImmutable::now(),
        );
        $quantityBlocked = false;
        try {
            app(ArkanManagedProductGuard::class)->assertQuantityEditable($productId);
        } catch (ValidationException $exception) {
            $quantityBlocked = true;
            $message = $exception->errors()['quantity'][0] ?? null;
            $this->assertSame(__('arkan_integration.managed_quantity_edit_blocked'), $message);
            $this->assertStringContainsString('أركان', $message);
        }
        $this->assertTrue($quantityBlocked);
        app()->setLocale($previousLocale);
        $this->assertSame(0.0, app(ArkanStockAuthority::class)
            ->availableForWarehouse($productId, 999999, 100.0, 0.0));

        config()->set('arkan.allow_runtime_authority', false);
        $this->assertFalse(app(ArkanPriceAuthority::class)->isAuthoritative($productId));
        $this->assertSame(99.0, app(ArkanPriceAuthority::class)
            ->apply($original, $targets, null)[$storeId.':'.$productId]['price']);
        $this->assertNull(app(ArkanStockAuthority::class)
            ->availableForWarehouse($productId, 999999, 100.0, 0.0));
        app(ArkanManagedProductGuard::class)->assertPriceEditable($productId);
        app(ArkanManagedProductGuard::class)->assertQuantityEditable($productId);

        $settings->save([...$config, 'enabled' => false]);
        app(ArkanManagedProductGuard::class)->assertPriceEditable($productId);
        $restored = app(ArkanPriceAuthority::class)->apply($original, $targets, null);
        $this->assertSame(99.0, $restored[$storeId.':'.$productId]['price']);
        $this->assertSame(99.0, (float) DB::table('store_products')->value('price'));
    }

    public function test_bad_source_ids_are_skipped_without_truncation_or_cross_record_aliases(): void
    {
        $rows = [
            ['ID' => '44.5', 'Name_Ar' => 'Fractional source ID'],
            ['ID' => '4e3', 'Name_Ar' => 'Scientific source ID'],
            ['ID' => '999999999999999999999999999', 'Name_Ar' => 'Overflow source ID'],
            ['ID' => -22, 'Name_Ar' => 'Negative source ID'],
        ];

        $result = app(ArkanAdditiveMaterializer::class)->apply('customers', $rows, 1);

        $this->assertSame(4, $result['skipped']);
        $this->assertSame(0, DB::table('customers')->count());
        $this->assertSame(0, DB::table('arkan_import_links')->count());
    }

    public function test_arkan_package_import_preserves_existing_native_base_unit(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId, 'channel' => 'b2b',
            'code' => 'QA-ARKAN-NATIVE', 'name' => 'Native Arkan Test',
            'is_active' => true, 'is_migration_quarantine' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'QA-ARKAN-BAG', 'name' => 'Bag',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = (int) DB::table('products')->insertGetId([
            'catalog_id' => $catalogId, 'unit_id' => $unitId,
            'sku' => 'QA-ARKAN-PRODUCT', 'name' => 'Native bags',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_selling_units')->insert([
            'product_id' => $productId, 'unit_id' => $unitId,
            'code' => 'QA-ARKAN-BAG', 'name' => 'Bag',
            'conversion_factor' => 1, 'price' => null,
            'is_base' => true, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_Items',
            'source_key' => '875', 'target_table' => 'products',
            'target_id' => $productId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        app(ArkanAdditiveMaterializer::class)->apply('products', [[
            'ID' => 875, 'Name_Ar' => 'Arkan Product',
            'Pkg1Price5' => 85, 'Pkg1Qty' => 1,
        ]], $storeId, $catalogId, $unitId);

        $this->assertSame(1, DB::table('product_selling_units')
            ->where('product_id', $productId)->where('is_base', true)->count());
        $this->assertDatabaseHas('product_selling_units', [
            'product_id' => $productId, 'code' => 'PKG1',
            'price' => null, 'is_base' => false,
        ]);
        $this->assertSame('Native bags',
            DB::table('products')->where('id', $productId)->value('name'));
    }

    public function test_apply_cannot_import_a_different_configured_arkan_environment(): void
    {
        config()->set('arkan.allow_real_source_trials', true);
        $settings = app(ArkanIntegrationSettings::class);
        $settings->save([
            'environment' => 'production', 'mode' => 'direct_sql',
            'host' => 'arkan.example.test', 'database' => 'Foodex',
            'port' => 1433, 'username' => 'read_only',
            'enabled' => true, 'customers_enabled' => true,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('active, approved source environment');
        // Rejected before any connector or SQL Server connection is made.
        app(ArkanSyncCoordinator::class)->run('customers', 'local', 'apply', 1);
    }

    public function test_arkan_prices_never_use_observations_from_an_unrelated_source_identity(): void
    {
        $importer = app(ArkanAdditiveMaterializer::class);
        $storeId = app(WholesalePrincipal::class)->storeId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId, 'channel' => 'b2b',
            'code' => 'ARKAN-SOURCE-IDENTITY', 'name' => 'Source identity catalog',
            'is_active' => true, 'is_migration_quarantine' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'ARKAN-IDENTITY-EA', 'name' => 'Each',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $importer->apply('products', [[
            'ID' => 401, 'Name_Ar' => 'Source 401', 'Pkg1Price5' => 22.5,
        ]], $storeId, $catalogId, $unitId);
        $productId = (int) DB::table('products')->where('sku', 'FDX-401')->value('id');

        // Latest row belongs to another source ID. Never let it win by product_id.
        DB::table('arkan_price_observations')->insert([
            'product_id' => $productId, 'source_item_key' => '999',
            'package_number' => 1, 'tier_number' => 5, 'source_price' => 0.01,
            'sequence' => 1, 'observed_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'database' => 'Foodex', 'port' => 1433,
            'username' => 'read_only', 'enabled' => true,
            'products_enabled' => true, 'price_authority_enabled' => true,
        ]);
        $key = $storeId.':'.$productId;
        $native = [$key => [
            'price' => 99.0, 'minimum_quantity' => 1.0, 'ordering_increment' => 1.0,
            'pack_size' => 1.0, 'case_size' => null, 'pack_label' => null,
            'retail_reference_price' => null,
        ]];
        $actual = app(ArkanPriceAuthority::class)->apply(
            $native, [['store_id' => $storeId, 'product_id' => $productId]], null,
        );
        $this->assertSame(22.5, $actual[$key]['price']);

        // If the only valid-source observation disappears, reject stale/native
        // fallback while Arkan authority remains enabled.
        DB::table('arkan_price_observations')->where('source_item_key', '401')->delete();
        $blocked = false;
        try {
            app(ArkanPriceAuthority::class)->apply(
                $native, [['store_id' => $storeId, 'product_id' => $productId]], null,
            );
        } catch (HttpException $exception) {
            $blocked = $exception->getStatusCode() === 409;
        }
        $this->assertTrue($blocked);
    }

    public function test_arkan_authority_blocks_native_price_and_stock_edits_before_first_source_snapshot(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId, 'channel' => 'b2b', 'code' => 'ARKAN-EMPTY-SNAP',
            'name' => 'Empty Snapshot Catalogue', 'is_active' => true,
            'is_migration_quarantine' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'ARKAN-EMPTY-UNIT', 'name' => 'Each',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = (int) DB::table('products')->insertGetId([
            'catalog_id' => $catalogId, 'unit_id' => $unitId,
            'sku' => 'ARKAN-NO-SNAPSHOT', 'name' => 'No source snapshot',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_Items',
            'source_key' => '9100', 'target_table' => 'products',
            'target_id' => $productId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        config()->set('arkan.allow_runtime_authority', true);
        $settings = app(ArkanIntegrationSettings::class);
        $profile = [
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'database' => 'Foodex',
            'port' => 1433, 'username' => 'read_only',
            'enabled' => true, 'products_enabled' => true,
            'price_authority_enabled' => true, 'stock_authority_enabled' => true,
        ];
        $settings->save($profile);

        $guard = app(ArkanManagedProductGuard::class);
        $this->assertTrue(app(ArkanPriceAuthority::class)->isAuthoritative($productId));
        foreach (['price', 'quantity'] as $field) {
            $blocked = false;
            try {
                if ($field === 'price') {
                    $guard->assertPriceEditable($productId);
                } else {
                    $guard->assertQuantityEditable($productId);
                }
            } catch (ValidationException $exception) {
                $blocked = isset($exception->errors()[$field]);
            }
            $this->assertTrue($blocked, $field.' must remain protected without a source snapshot.');
        }

        $resolved = [$storeId.':'.$productId => ['price' => 99]];
        $priceRejected = false;
        try {
            app(ArkanPriceAuthority::class)->apply(
                $resolved, [['store_id' => $storeId, 'product_id' => $productId]], null,
            );
        } catch (HttpException $exception) {
            $priceRejected = $exception->getStatusCode() === 409;
        }
        $this->assertTrue($priceRejected);

        $settings->save([...$profile, 'enabled' => false]);
        $guard->assertPriceEditable($productId);
        $guard->assertQuantityEditable($productId);
    }

    public function test_duplicate_arkan_source_customers_cannot_alias_one_target_identity(): void
    {
        $engine = app(ArkanAdditiveMaterializer::class);
        $engine->apply('customers', [['ID' => 770, 'Name_Ar' => 'Canonical Arkan Buyer']], 1);
        $target = (int) DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')->where('source_key', '770')
            ->where('target_table', 'customers')->value('target_id');
        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_Customers',
            'source_key' => '771', 'target_table' => 'customers',
            'target_id' => $target, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $engine->apply('customers', [[
            'ID' => 771, 'Name_Ar' => 'Another Arkan Buyer',
            'Address' => 'Must not be linked to buyer 770',
        ]], 1);
        $this->assertSame(1, $result['conflicts']);
        $this->assertSame(1, DB::table('customers')->count());
        $this->assertSame(0, DB::table('addresses')->count());
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Customers', 'source_key' => '771',
            'reason' => 'inconsistent_historical_source_mapping',
        ]);
    }

    public function test_arbitrary_second_product_source_key_fails_price_authority_closed(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId, 'channel' => 'b2b',
            'code' => 'ARKAN-SOURCE-ALIAS', 'name' => 'Source Alias QA',
            'is_active' => true, 'is_migration_quarantine' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'ARKAN-ALIAS-EA', 'name' => 'Each',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(ArkanAdditiveMaterializer::class)->apply('products', [[
            'ID' => 871, 'Name_Ar' => 'Canonical Arkan Product',
            'Pkg1Price5' => 15,
        ]], $storeId, $catalogId, $unitId);
        $productId = (int) DB::table('products')->where('sku', 'FDX-871')->value('id');
        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver',
            'source_table' => 'wh_Items', 'source_key' => '872',
            'target_table' => 'products', 'target_id' => $productId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $conflicts = app(ArkanAdditiveMaterializer::class)->apply(
            'products', [['ID' => 872, 'Name_Ar' => 'Different Arkan Item']],
            $storeId, $catalogId, $unitId,
        );
        $this->assertSame(1, $conflicts['conflicts']);
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Items', 'source_key' => '872',
            'reason' => 'inconsistent_historical_source_mapping',
        ]);

        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'database' => 'Foodex',
            'port' => 1433, 'username' => 'read_only',
            'enabled' => true, 'products_enabled' => true,
            'price_authority_enabled' => true,
        ]);
        $blocked = false;
        try {
            app(ArkanPriceAuthority::class)->apply(
                [$storeId.':'.$productId => ['price' => 200]],
                [['store_id' => $storeId, 'product_id' => $productId]], null,
            );
        } catch (HttpException $exception) {
            $blocked = $exception->getStatusCode() === 409;
        }
        $this->assertTrue($blocked);
    }

    public function test_warehouse_mapping_must_be_unique_before_arkan_stock_is_saleable(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $warehouseId = app(WholesalePrincipal::class)->warehouseId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId, 'channel' => 'b2b', 'code' => 'ARKAN-WH-IDENTITY',
            'name' => 'Warehouse identity QA', 'is_active' => true,
            'is_migration_quarantine' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'ARKAN-WH-UNIT', 'name' => 'Each',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $productId = (int) DB::table('products')->insertGetId([
            'catalog_id' => $catalogId, 'unit_id' => $unitId,
            'sku' => 'ARKAN-WH-QA', 'name' => 'Mapped Warehouse Product',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('arkan_import_links')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_Items',
            'source_key' => '8600', 'target_table' => 'products',
            'target_id' => $productId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('legacy_import_mappings')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_Stores',
            'source_key' => '100', 'target_table' => 'warehouses',
            'target_id' => $warehouseId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(ArkanStockObservations::class)->append(
            $productId, '8600', '100', '100', CarbonImmutable::now(),
        );
        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'database' => 'Foodex',
            'port' => 1433, 'username' => 'read_only',
            'enabled' => true, 'products_enabled' => true,
            'stock_authority_enabled' => true,
        ]);
        $stock = app(ArkanStockAuthority::class);
        $this->assertSame(75.0, $stock->availableForWarehouse(
            $productId, $warehouseId, 100.0, 0.0,
        ));

        DB::table('legacy_import_mappings')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_Stores',
            'source_key' => '101', 'target_table' => 'warehouses',
            'target_id' => $warehouseId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(0.0, $stock->availableForWarehouse(
            $productId, $warehouseId, 100.0, 0.0,
        ));
    }

    public function test_legacy_and_new_arkan_links_disagreeing_on_same_source_key_are_quarantined(): void
    {
        $engine = app(ArkanAdditiveMaterializer::class);
        $engine->apply('customers', [['ID' => 740, 'Name_Ar' => 'First Arkan Buyer']], 1);
        $engine->apply('customers', [['ID' => 741, 'Name_Ar' => 'Second Arkan Buyer']], 1);
        $a = (int) DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')->where('source_key', '740')
            ->where('target_table', 'customers')->value('target_id');
        $b = (int) DB::table('arkan_import_links')
            ->where('source_table', 'wh_Customers')->where('source_key', '741')
            ->where('target_table', 'customers')->value('target_id');
        $this->assertNotSame($a, $b);
        DB::table('legacy_import_mappings')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_Customers',
            'source_key' => '740', 'target_table' => 'customers', 'target_id' => $b,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $engine->apply('customers', [[
            'ID' => 740, 'Name_Ar' => 'First Arkan Buyer', 'Address' => 'Bad linkage',
        ]], 1);
        $this->assertSame(1, $result['conflicts']);
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Customers', 'source_key' => '740',
            'reason' => 'inconsistent_historical_source_mapping',
        ]);
        $this->assertDatabaseMissing('addresses', ['customer_id' => $a, 'line1' => 'Bad linkage']);
    }

    public function test_legacy_product_identity_conflict_disables_price_and_stock_authority(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $warehouseId = app(WholesalePrincipal::class)->warehouseId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId, 'channel' => 'b2b', 'code' => 'QA-SOURCE-LINK-CHECK',
            'name' => 'Source integrity catalogue', 'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'QA-SOURCE-EACH', 'name' => 'Each',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $engine = app(ArkanAdditiveMaterializer::class);
        $engine->apply('products', [[
            'ID' => 744, 'Name_Ar' => 'Arkan Source 744', 'Pkg1Price5' => 15,
        ]], $storeId, $catalogId, $unitId);
        $productId = (int) DB::table('products')->where('sku', 'FDX-744')->value('id');
        $this->assertGreaterThan(0, $productId);
        DB::table('legacy_import_mappings')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_Items',
            'source_key' => '744', 'target_table' => 'products', 'target_id' => $productId + 300,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $engine->apply('products', [[
            'ID' => 744, 'Name_Ar' => 'Arkan Product Changed',
        ]], $storeId, $catalogId, $unitId);
        $this->assertSame(1, $result['conflicts']);
        $this->assertDatabaseHas('arkan_import_conflicts', [
            'source_table' => 'wh_Items', 'source_key' => '744',
            'reason' => 'inconsistent_historical_source_mapping',
        ]);

        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'database' => 'Foodex',
            'port' => 1433, 'username' => 'read_only',
            'enabled' => true, 'products_enabled' => true,
            'price_authority_enabled' => true, 'stock_authority_enabled' => true,
        ]);
        $blocked = false;
        try {
            app(ArkanPriceAuthority::class)->apply(
                [$storeId.':'.$productId => ['price' => 99]],
                [['store_id' => $storeId, 'product_id' => $productId]], null,
            );
        } catch (HttpException $exception) {
            $blocked = $exception->getStatusCode() === 409;
        }
        $this->assertTrue($blocked);
        $this->assertSame(0.0, app(ArkanStockAuthority::class)->availableForWarehouse(
            $productId, $warehouseId, 100, 0,
        ));
    }

    public function test_arkan_price_tier_mapping_must_be_unique_before_customer_quote(): void
    {
        $storeId = app(WholesalePrincipal::class)->storeId();
        $catalogId = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $storeId, 'channel' => 'b2b', 'code' => 'QA-ARKAN-TIER-UNIQUE',
            'name' => 'Tier integrity', 'is_active' => true,
            'is_migration_quarantine' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'QA-ARKAN-TIER-UNIT', 'name' => 'Each',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(ArkanAdditiveMaterializer::class)->apply('products', [[
            'ID' => 881, 'Name_Ar' => 'Tier sample',
            'Pkg1Price2' => 12, 'Pkg1Price5' => 50,
        ]], $storeId, $catalogId, $unitId);
        $productId = (int) DB::table('products')->where('sku', 'FDX-881')->value('id');
        $tierId = (int) DB::table('b2b_price_tiers')->insertGetId([
            'code' => 'QA-TIER-ARKAN-TWICE', 'name' => 'Price tier alias',
            'priority' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('legacy_import_mappings')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_PriceTypes',
            'source_key' => '2', 'target_table' => 'b2b_price_tiers',
            'target_id' => $tierId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        config()->set('arkan.allow_runtime_authority', true);
        app(ArkanIntegrationSettings::class)->save([
            'environment' => 'local', 'mode' => 'direct_sql',
            'host' => '127.0.0.1', 'database' => 'Foodex',
            'port' => 1433, 'username' => 'read_only',
            'enabled' => true, 'products_enabled' => true,
            'price_authority_enabled' => true,
        ]);
        $key = $storeId.':'.$productId;
        $native = [$key => ['price' => 999]];
        $targets = [['store_id' => $storeId, 'product_id' => $productId]];
        $this->assertSame(12.0, app(ArkanPriceAuthority::class)
            ->apply($native, $targets, $tierId)[$key]['price']);

        // Both source tiers are valid, but assigning both to one FOODEX tier
        // would previously pick whichever row the database returned first.
        DB::table('legacy_import_mappings')->insert([
            'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_PriceTypes',
            'source_key' => '5', 'target_table' => 'b2b_price_tiers',
            'target_id' => $tierId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $blocked = false;
        try {
            app(ArkanPriceAuthority::class)->apply($native, $targets, $tierId);
        } catch (HttpException $exception) {
            $blocked = $exception->getStatusCode() === 409;
        }
        $this->assertTrue($blocked);
    }

    public function test_real_arkan_source_execution_remains_locked_before_owner_acceptance(): void
    {
        config()->set('arkan.allow_real_source_trials', false);

        $this->expectException(RuntimeException::class);
        app(ArkanSyncCoordinator::class)->run('customers', 'local', 'preview', 1);
    }
}
