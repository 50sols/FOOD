<?php

namespace App\Services\Arkan;

/** Monotonic-clock guard leaving headroom under the coordinator's lock TTL. */
final class ArkanSyncLeaseBudget
{
    public const MAX_SECONDS = 240;

    public function __construct(private readonly float $startedAtSeconds) {}

    public function exhausted(?float $nowSeconds = null): bool
    {
        return ($nowSeconds ?? hrtime(true) / 1_000_000_000) - $this->startedAtSeconds >= self::MAX_SECONDS;
    }
}
