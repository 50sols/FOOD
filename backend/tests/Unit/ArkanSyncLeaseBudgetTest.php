<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanSyncLeaseBudget;
use PHPUnit\Framework\TestCase;

class ArkanSyncLeaseBudgetTest extends TestCase
{
    public function test_monotonic_deadline_is_before_the_five_minute_import_lock_expires(): void
    {
        $budget = new ArkanSyncLeaseBudget(1000);

        $this->assertLessThan(300, ArkanSyncLeaseBudget::MAX_SECONDS);
        $this->assertFalse($budget->exhausted(1239.999));
        $this->assertTrue($budget->exhausted(1240));
        $this->assertTrue($budget->exhausted(1600));
    }
}
