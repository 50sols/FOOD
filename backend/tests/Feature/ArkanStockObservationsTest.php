<?php

namespace Tests\Feature;

use App\Services\Arkan\ArkanStockObservations;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class ArkanStockObservationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_history_is_append_only_and_never_mutates_native_inventory(): void
    {
        $service = app(ArkanStockObservations::class);
        $time = CarbonImmutable::now();

        $this->assertTrue($service->append(900, '123', 'wh-1', '1000', $time));
        $this->assertFalse($service->append(900, '123', 'wh-1', '1000', $time));
        $this->assertTrue($service->append(900, '123', 'wh-1', '900', $time));
        $this->assertFalse($service->append(900, '123', 'wh-1', '1500', $time->subMinute()));

        $this->assertSame([1, 2], DB::table('arkan_stock_observations')
            ->orderBy('sequence')->pluck('sequence')->map(static fn ($x): int => (int) $x)->all());
        $this->assertSame(2, DB::table('arkan_stock_observations')->count());
        $this->assertSame(0, DB::table('stock_movements')->count());
        $this->assertSame(0, DB::table('inventories')->count());

        $available = $service->currentAllocation('123', 'wh-1', 75, '125', '1');
        $this->assertSame('550.000', $available['saleable']);
        $this->assertFalse($available['stale']);
    }

    public function test_unchanged_stock_receives_a_fresh_immutable_observation_after_ttl_window(): void
    {
        $service = app(ArkanStockObservations::class);
        $staleAt = CarbonImmutable::now()->subMinutes(8);

        $this->assertTrue($service->append(901, '124', 'wh-2', '200', $staleAt));
        $this->assertTrue($service->currentAllocation('124', 'wh-2', 75, '0')['stale']);
        $this->assertTrue($service->append(901, '124', 'wh-2', '200', CarbonImmutable::now()));
        $this->assertFalse($service->currentAllocation('124', 'wh-2', 75, '0')['stale']);
        $this->assertSame('150.000', $service->currentAllocation('124', 'wh-2', 75, '0')['saleable']);
        $this->assertSame(2, DB::table('arkan_stock_observations')->where('source_item_key', '124')->count());
    }

    public function test_future_source_stock_snapshot_is_rejected_before_storage(): void
    {
        $service = app(ArkanStockObservations::class);
        $this->expectException(InvalidArgumentException::class);
        $service->append(901, '126', 'wh-3', '100', CarbonImmutable::now()->addMinutes(2));
    }

    public function test_stock_observations_cannot_cross_product_id_for_same_source_key_and_warehouse(): void
    {
        $service = app(ArkanStockObservations::class);
        $now = CarbonImmutable::now();
        $this->assertTrue($service->append(901, '620', 'wh-canonical', '30', $now));
        // A mismatched source row exists, but it must never act as product 902.
        $this->assertTrue($service->append(902, '620', 'wh-canonical', '400', $now->addSecond()));

        $matched = $service->currentAllocation(
            '620', 'wh-canonical', 75, '0', expectedProductId: 901,
        );
        $this->assertSame('22.000', $matched['saleable']);

        $unrelated = $service->currentAllocation(
            '620', 'wh-canonical', 75, '0', expectedProductId: 903,
        );
        $this->assertTrue($unrelated['stale']);
        $this->assertSame('0.000', $unrelated['saleable']);
    }

    public function test_without_observation_fails_closed(): void
    {
        $result = app(ArkanStockObservations::class)->currentAllocation('999', 'wh-2', 75, '0');
        $this->assertTrue($result['stale']);
        $this->assertSame('0.000', $result['saleable']);
    }
}
