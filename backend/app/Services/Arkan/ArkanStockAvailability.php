<?php

namespace App\Services\Arkan;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Pure, auditable allocation calculation. Never edits FOODEX native inventory.
 *
 * Production authority activation remains blocked until warehouse/source timing
 * and order-reservation reconciliation are proven against real Arkan data.
 */
final class ArkanStockAvailability
{
    /**
     * @return array{saleable:string,allocated:string,stale:bool}
     */
    public function calculate(
        string $reportedQuantity,
        int $allocationPercent,
        string $unreflectedFoodexReservations,
        string $unitIncrement = '1',
        ?CarbonImmutable $observedAt = null,
        int $maxAgeSeconds = 300,
    ): array {
        foreach ([$reportedQuantity, $unreflectedFoodexReservations, $unitIncrement] as $value) {
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                throw new InvalidArgumentException('Invalid Arkan stock quantity.');
            }
        }

        if ($allocationPercent < 0 || $allocationPercent > 100
            || (float) $unitIncrement <= 0 || $maxAgeSeconds <= 0) {
            throw new InvalidArgumentException('Invalid Arkan allocation policy.');
        }

        $stale = $observedAt === null
            || abs(CarbonImmutable::now()->diffInSeconds($observedAt)) > $maxAgeSeconds;
        if ($stale) {
            return ['saleable' => '0.000', 'allocated' => '0.000', 'stale' => true];
        }

        $increment = (float) $unitIncrement;
        $allocated = max(0.0, (float) $reportedQuantity) * $allocationPercent / 100;
        $allocated = floor(($allocated + 0.00000001) / $increment) * $increment;
        $saleable = max(0.0, $allocated - max(0.0, (float) $unreflectedFoodexReservations));
        $saleable = floor(($saleable + 0.00000001) / $increment) * $increment;

        return [
            'saleable' => number_format($saleable, 3, '.', ''),
            'allocated' => number_format($allocated, 3, '.', ''),
            'stale' => false,
        ];
    }
}
