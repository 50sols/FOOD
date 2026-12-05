<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanStockAvailability;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class ArkanStockAvailabilityTest extends TestCase
{
    public function test_allocation_subtracts_only_unreflected_foode_x_reservations(): void
    {
        $result = (new ArkanStockAvailability)->calculate(
            '1000', 75, '125', '1', CarbonImmutable::now(),
        );
        $this->assertSame('750.000', $result['allocated']);
        $this->assertSame('625.000', $result['saleable']);
        $this->assertFalse($result['stale']);
    }

    public function test_future_dated_snapshot_is_not_accepted_as_saleable_inventory(): void
    {
        $service = new ArkanStockAvailability;
        $result = $service->calculate(
            '1000', 75, '0', '1', CarbonImmutable::now()->addMinutes(2),
        );
        $this->assertTrue($result['stale']);
        $this->assertSame('0.000', $result['saleable']);
    }

    public function test_zero_allocation_and_stale_source_are_not_saleable(): void
    {
        $service = new ArkanStockAvailability;
        $this->assertSame('0.000', $service->calculate(
            '1000', 0, '0', '1', CarbonImmutable::now(),
        )['saleable']);
        $this->assertSame('0.000', $service->calculate(
            '1000', 75, '0', '1', CarbonImmutable::now()->subMinutes(10),
        )['saleable']);
    }
}
