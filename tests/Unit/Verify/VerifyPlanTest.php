<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Verify;

use Drift\Dev\Tests\Verify\VerifyPlan;
use PHPUnit\Framework\TestCase;

final class VerifyPlanTest extends TestCase
{
    public function testTiersAreOrdered(): void
    {
        $this->assertSame(['fast', 'pr', 'full', 'manual'], VerifyPlan::TIERS);
        $this->assertSame(0, VerifyPlan::tierRank('fast'));
        $this->assertSame(1, VerifyPlan::tierRank('pr'));
        $this->assertSame(2, VerifyPlan::tierRank('full'));
        $this->assertSame(3, VerifyPlan::tierRank('manual'));
    }

    public function testPrTierOwnsBehaviorRegressionOnly(): void
    {
        $steps = VerifyPlan::steps(dirname(__DIR__, 3));

        $this->assertSame('pr', $steps['feature']['tier']);
        $this->assertSame('pr', $steps['smoke']['tier']);
        $this->assertSame('full', $steps['pages']['tier']);
        $this->assertSame('full', $steps['reopen']['tier']);
    }
}
