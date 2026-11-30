<?php

namespace Tests\Feature;

use App\Models\B2bAccount;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\User;
use App\Services\CommerceQuoteService;
use Database\Seeders\CoreReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CartDomainTest extends TestCase
{
    use RefreshDatabase;

    private int $b2cStoreId;

    private int $b2bStoreId;

    private int $productId;

    private int $b2bProductId;

    private int $b2cWarehouseId;

    private User $b2cUser;

    private Customer $b2cCustomer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CoreReferenceSeeder::class);

        $storeTypes = DB::table('store_types')->pluck('id', 'code');
        $unitId = (int) DB::table('units')->insertGetId([
            'code' => 'EA-CART',
            'name' => 'Each',
            'decimal_places' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->b2cStoreId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $storeTypes['B2C'],
            'code' => 'CART-B2C',
            'name' => 'Cart Retail',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->b2bStoreId = (int) DB::table('stores')->insertGetId([
            'store_type_id' => $storeTypes['B2B'],
            'code' => 'CART-B2B',
            'name' => 'Cart Wholesale',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $b2cCatalog = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $this->b2cStoreId, 'channel' => 'b2c', 'code' => 'default', 'name' => 'Cart Retail Catalog',
            'is_active' => true, 'is_migration_quarantine' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $b2bCatalog = (int) DB::table('catalogs')->insertGetId([
            'store_id' => $this->b2bStoreId, 'channel' => 'b2b', 'code' => 'default', 'name' => 'Cart Wholesale Catalog',
            'is_active' => true, 'is_migration_quarantine' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $b2cCategory = (int) DB::table('categories')->insertGetId([
            'catalog_id' => $b2cCatalog, 'name' => 'Cart', 'slug' => 'cart', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $b2bCategory = (int) DB::table('categories')->insertGetId([
            'catalog_id' => $b2bCatalog, 'name' => 'Cart', 'slug' => 'cart', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->productId = (int) DB::table('products')->insertGetId([
            'catalog_id' => $b2cCatalog,
            'category_id' => $b2cCategory,
            'unit_id' => $unitId,
            'sku' => 'CART-001',
            'name' => 'Cart Product',
            'description' => 'Cart domain test product',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->b2bProductId = (int) DB::table('products')->insertGetId([
            'catalog_id' => $b2bCatalog,
            'category_id' => $b2bCategory,
            'unit_id' => $unitId,
            'sku' => 'CART-001',
            'name' => 'Cart Product',
            'description' => 'Cart domain B2B product',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([[$this->b2cStoreId, $this->productId, 1.250], [$this->b2bStoreId, $this->b2bProductId, 2.500]] as [$storeId, $productId, $price]) {
            DB::table('store_products')->insert([
                'store_id' => $storeId,
                'product_id' => $productId,
                'price' => $price,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $warehouseId = (int) DB::table('warehouses')->insertGetId([
                'store_id' => $storeId,
                'code' => 'WH-'.$storeId,
                'name' => 'Warehouse '.$storeId,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($storeId === $this->b2cStoreId) {
                $this->b2cWarehouseId = $warehouseId;
            }

            DB::table('inventories')->insert([
                'warehouse_id' => $warehouseId,
                'product_id' => $productId,
                'quantity' => 5,
                'reserved_quantity' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->b2cUser = User::query()->create([
            'name' => 'B2C Customer',
            'email' => 'cart-b2c@example.test',
            'password' => 'secret-password',
            'locale' => 'ar',
            'is_active' => true,
        ]);
        $this->b2cCustomer = Customer::query()->create([
            'user_id' => $this->b2cUser->id,
            'type' => 'b2c',
            'name' => 'B2C Customer',
            'email' => $this->b2cUser->email,
        ]);
    }

    public function test_guest_cart_merges_into_authenticated_customer_and_reprices(): void
    {
        $guest = $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId,
            'product_id' => $this->productId,
            'quantity' => 1,
        ])->assertCreated();

        $token = (string) $guest->headers->get('X-Guest-Token');

        DB::table('store_products')
            ->where('store_id', $this->b2cStoreId)
            ->where('product_id', $this->productId)
            ->update(['price' => 1.500]);

        Sanctum::actingAs($this->b2cUser);

        $merged = $this->withHeader('X-Guest-Token', $token)
            ->getJson("/api/v1/cart?store={$this->b2cStoreId}")
            ->assertOk()
            ->assertJsonPath('customer_id', $this->b2cCustomer->id)
            ->assertJsonPath('guest_token', null)
            ->assertJsonPath('channel', 'b2c')
            ->assertJsonPath('items.0.quantity', 1)
            ->assertJsonPath('items.0.unit_price_snapshot', 1.5)
            ->assertJsonPath('subtotal', 1.5);

        $this->assertDatabaseMissing('carts', ['guest_token' => $token]);

        $this->withHeader('X-Guest-Token', '')
            ->postJson('/api/v1/cart/items', [
                'store_id' => $this->b2cStoreId,
                'product_id' => $this->productId,
                'quantity' => 1,
            ])->assertCreated()
            ->assertJsonPath('id', $merged->json('id'))
            ->assertJsonPath('items.0.quantity', 2)
            ->assertJsonPath('subtotal', 3);
    }

    public function test_carton_or_bag_uses_authoritative_price_and_base_stock(): void
    {
        DB::table('product_selling_units')->insert([
            'product_id' => $this->productId,
            'unit_id' => null,
            'code' => 'BAG',
            'name' => 'Bag',
            'conversion_factor' => 3,
            'price' => 4.5,
            'sku' => 'CART-001-BAG',
            'is_base' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cart = $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId,
            'product_id' => $this->productId,
            'quantity' => 1,
            'selling_unit_code' => 'BAG',
        ])->assertCreated()
            ->assertJsonPath('items.0.quantity', 1)
            ->assertJsonPath('items.0.base_quantity', 3)
            ->assertJsonPath('items.0.selling_unit_code', 'BAG')
            ->assertJsonPath('items.0.selling_unit_conversion_factor', 3)
            ->assertJsonPath('items.0.unit_price_snapshot', 4.5)
            ->assertJsonPath('subtotal', 4.5);

        $token = (string) $cart->headers->get('X-Guest-Token');
        $itemId = (int) $cart->json('items.0.id');

        $this->withHeader('X-Guest-Token', $token)
            ->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 2])
            ->assertStatus(409);

        $this->withHeader('X-Guest-Token', $token)
            ->postJson('/api/v1/cart/items', [
                'store_id' => $this->b2cStoreId,
                'product_id' => $this->productId,
                'quantity' => 1,
            ])
            ->assertCreated()
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('subtotal', 5.75);
    }


    public function test_one_carton_and_two_loose_bags_have_separate_ids_and_shared_base_inventory(): void
    {
        DB::table('inventories')->where('warehouse_id', $this->b2cWarehouseId)
            ->where('product_id', $this->productId)->update(['quantity' => 20]);

        DB::table('product_selling_units')->insert([
            'product_id' => $this->productId, 'unit_id' => null, 'code' => 'CARTON',
            'name' => 'Carton', 'conversion_factor' => 12, 'price' => null,
            'is_base' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $first = $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId, 'product_id' => $this->productId,
            'quantity' => 1, 'selling_unit_code' => 'CARTON',
        ])->assertCreated()->assertJsonPath('items.0.base_quantity', 12);
        $token = (string) $first->headers->get('X-Guest-Token');

        $second = $this->withHeader('X-Guest-Token', $token)
            ->postJson('/api/v1/cart/items', [
                'store_id' => $this->b2cStoreId, 'product_id' => $this->productId,
                'quantity' => 2, 'selling_unit_code' => 'EA-CART',
            ])->assertCreated()
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('items.1.base_quantity', 2)
            ->assertJsonPath('subtotal', 17.5);

        $cartonId = (int) $second->json('items.0.id');
        $bagsId = (int) $second->json('items.1.id');
        $this->assertNotSame($cartonId, $bagsId);
        $this->assertSame(['CARTON', 'EA-CART'], DB::table('cart_items')
            ->orderBy('id')->pluck('selling_unit_key')->all());

        $this->withHeader('X-Guest-Token', $token)
            ->postJson('/api/v1/cart/items', [
                'store_id' => $this->b2cStoreId, 'product_id' => $this->productId,
                'quantity' => 1, 'selling_unit_code' => 'CARTON',
            ])->assertConflict(); // 2 cartons + 2 bags would require 26 bags.

        DB::table('inventories')->where('warehouse_id', $this->b2cWarehouseId)
            ->where('product_id', $this->productId)->update(['quantity' => 13]);

        $this->withHeader('X-Guest-Token', $token)
            ->getJson("/api/v1/cart?store={$this->b2cStoreId}")
            ->assertOk()->assertJsonPath('has_unavailable_items', true)
            ->assertJsonPath('subtotal', 0);

        DB::table('inventories')->where('warehouse_id', $this->b2cWarehouseId)
            ->where('product_id', $this->productId)->update(['quantity' => 20]);

        $this->withHeader('X-Guest-Token', $token)
            ->patchJson("/api/v1/cart/items/{$bagsId}", ['quantity' => 3])
            ->assertOk()->assertJsonPath('subtotal', 18.75);
        $this->withHeader('X-Guest-Token', $token)
            ->deleteJson("/api/v1/cart/items/{$bagsId}")->assertNoContent();
        $this->assertDatabaseHas('cart_items', ['id' => $cartonId, 'selling_unit_key' => 'CARTON']);
        $this->assertDatabaseMissing('cart_items', ['id' => $bagsId]);
    }

    public function test_stale_selling_unit_remains_removable_during_cart_review_but_strict_checkout_fails(): void
    {
        DB::table('product_selling_units')->insert([
            'product_id' => $this->productId,
            'unit_id' => null,
            'code' => 'BOX-STABLE',
            'name' => 'Box',
            'conversion_factor' => 3,
            'price' => 4.5,
            'sku' => 'CART-001-BOX',
            'is_base' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->b2cUser);
        $added = $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId,
            'product_id' => $this->productId,
            'quantity' => 1,
            'selling_unit_code' => 'BOX-STABLE',
        ])->assertCreated();

        DB::table('product_selling_units')
            ->where('product_id', $this->productId)
            ->where('code', 'BOX-STABLE')
            ->update(['conversion_factor' => 4, 'updated_at' => now()]);

        $this->getJson("/api/v1/cart?store={$this->b2cStoreId}")
            ->assertOk()
            ->assertJsonPath('has_unavailable_items', true)
            ->assertJsonPath('items.0.is_available', false)
            ->assertJsonPath('items.0.availability_state', 'SELLING_UNIT_INVALID')
            ->assertJsonPath('items.0.selling_unit_code', 'BOX-STABLE')
            ->assertJsonPath('subtotal', 0);

        $cart = Cart::query()->findOrFail((int) $added->json('id'));
        try {
            app(CommerceQuoteService::class)->quoteCart($cart, strict: true);
            $this->fail('Strict checkout must reject changed selling-unit conversions.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }

        $itemId = (int) $added->json('items.0.id');
        $this->deleteJson("/api/v1/cart/items/{$itemId}")->assertNoContent();
        $this->getJson("/api/v1/cart?store={$this->b2cStoreId}")
            ->assertOk()
            ->assertJsonCount(0, 'items');
    }

    public function test_authenticated_cart_items_are_customer_owned(): void
    {
        Sanctum::actingAs($this->b2cUser);

        $cart = $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId,
            'product_id' => $this->productId,
            'quantity' => 1,
        ])->assertCreated();

        $itemId = (int) $cart->json('items.0.id');

        $otherUser = User::query()->create([
            'name' => 'Other Customer',
            'email' => 'cart-other@example.test',
            'password' => 'secret-password',
            'is_active' => true,
        ]);
        Customer::query()->create([
            'user_id' => $otherUser->id,
            'type' => 'b2c',
            'name' => 'Other Customer',
            'email' => $otherUser->email,
        ]);

        Sanctum::actingAs($otherUser);

        $this->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 2])
            ->assertNotFound();
        $this->deleteJson("/api/v1/cart/items/{$itemId}")
            ->assertNotFound();
    }

    public function test_b2b_customer_is_restricted_to_b2b_cart_channel(): void
    {
        $guest = $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId,
            'product_id' => $this->productId,
            'quantity' => 1,
        ])->assertCreated();
        $guestToken = (string) $guest->headers->get('X-Guest-Token');

        $b2bUser = User::query()->create([
            'name' => 'B2B Customer',
            'email' => 'cart-b2b@example.test',
            'password' => 'secret-password',
            'is_active' => true,
        ]);
        $b2bCustomer = Customer::query()->create([
            'user_id' => $b2bUser->id,
            'type' => 'b2b',
            'name' => 'B2B Customer',
            'email' => $b2bUser->email,
        ]);
        $tierId = (int) DB::table('b2b_price_tiers')->insertGetId(['code' => 'CART-TIER', 'name' => 'Cart Tier', 'priority' => 1, 'created_at' => now(), 'updated_at' => now()]);
        B2bAccount::query()->create(['customer_id' => $b2bCustomer->id, 'price_tier_id' => $tierId, 'company_name' => 'Cart Buyer', 'status' => 'active']);
        DB::table('b2b_price_rules')->insert(['price_tier_id' => $tierId, 'store_id' => $this->b2bStoreId, 'product_id' => $this->b2bProductId, 'unit_price' => 2.500, 'minimum_quantity' => 1, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        Sanctum::actingAs($b2bUser);

        $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId,
            'product_id' => $this->productId,
            'quantity' => 1,
        ])->assertNotFound();

        $this->withHeader('X-Guest-Token', $guestToken)
            ->getJson("/api/v1/cart?store={$this->b2bStoreId}")
            ->assertConflict();

        $this->withHeader('X-Guest-Token', '')
            ->postJson('/api/v1/cart/items', [
                'store_id' => $this->b2bStoreId,
                'product_id' => $this->b2bProductId,
                'quantity' => 1,
            ])->assertCreated()
            ->assertJsonPath('channel', 'b2b');
    }

    public function test_cart_recalculates_price_and_inventory_availability(): void
    {
        Sanctum::actingAs($this->b2cUser);

        $cart = $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId,
            'product_id' => $this->productId,
            'quantity' => 4,
        ])->assertCreated();

        $itemId = (int) $cart->json('items.0.id');

        DB::table('store_products')
            ->where('store_id', $this->b2cStoreId)
            ->where('product_id', $this->productId)
            ->update(['price' => 1.750]);

        DB::table('inventories')
            ->where('warehouse_id', $this->b2cWarehouseId)
            ->where('product_id', $this->productId)
            ->update(['reserved_quantity' => 3]);

        $this->getJson("/api/v1/cart?store={$this->b2cStoreId}")
            ->assertOk()
            ->assertJsonPath('items.0.is_available', false)
            ->assertJsonPath('items.0.available_quantity', 2)
            ->assertJsonPath('has_unavailable_items', true)
            ->assertJsonPath('subtotal', 0);

        $this->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 3])
            ->assertConflict();

        $this->patchJson("/api/v1/cart/items/{$itemId}", ['quantity' => 2])
            ->assertOk()
            ->assertJsonPath('items.0.is_available', true)
            ->assertJsonPath('items.0.unit_price_snapshot', 1.75)
            ->assertJsonPath('subtotal', 3.5);
    }

    public function test_zero_available_stock_is_rejected_and_recovers_when_quantity_returns(): void
    {
        Sanctum::actingAs($this->b2cUser);

        DB::table('inventories')
            ->where('warehouse_id', $this->b2cWarehouseId)
            ->where('product_id', $this->productId)
            ->update([
                'quantity' => 5,
                'reserved_quantity' => 5,
                'updated_at' => now(),
            ]);

        $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId,
            'product_id' => $this->productId,
            'quantity' => 1,
        ])->assertConflict();

        DB::table('inventories')
            ->where('warehouse_id', $this->b2cWarehouseId)
            ->where('product_id', $this->productId)
            ->update([
                'reserved_quantity' => 4,
                'updated_at' => now(),
            ]);

        $this->postJson('/api/v1/cart/items', [
            'store_id' => $this->b2cStoreId,
            'product_id' => $this->productId,
            'quantity' => 1,
        ])->assertCreated()
            ->assertJsonPath('items.0.is_available', true)
            ->assertJsonPath('items.0.available_quantity', 1)
            ->assertJsonPath('items.0.availability_state', 'AVAILABLE');
    }

    public function test_invalid_bearer_token_is_not_downgraded_to_guest_access(): void
    {
        $this->withHeader('Authorization', 'Bearer invalid-token')
            ->getJson("/api/v1/cart?store={$this->b2cStoreId}")
            ->assertUnauthorized();
    }
}
