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

    /**
     * `pr` 门 = 行为层的回归面：feature / smoke / pages 三项都在里面。
     *
     * ★ `pages` 从 `full` 进来（A231）：像素基线只跑发版档时，它的失效形态是
     *   "没人知道它红了"——2026-12-09 与 12-12 两笔有意改动就让 5 页静静地过期了。
     */
    public function testPrTierOwnsBehaviorGates(): void
    {
        $steps = VerifyPlan::steps(dirname(__DIR__, 3));

        $this->assertSame('pr', $steps['feature']['tier']);
        $this->assertSame('pr', $steps['smoke']['tier']);
        $this->assertSame('pr', $steps['pages']['tier']);
        $this->assertSame('full', $steps['reopen']['tier']);
    }
}
