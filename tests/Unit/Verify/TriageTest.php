<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Verify;

use Drift\Dev\Tests\Verify\Triage;
use PHPUnit\Framework\TestCase;

/**
 * verify 三态归类（`tests/Verify/Triage.php`）。
 *
 * ★ 为什么值得单测：这是"这次没量成"与"产品坏了"的唯一分界线。
 *   从前只认 127，判据自己报的 2 被算成红 —— 于是"没采到窗口"会显示 FAIL，
 *   下一棒去查产品，而真正该做的是把环境修好再来一次。
 */
final class TriageTest extends TestCase
{
    public function testAllGreenIsZero(): void
    {
        $t = Triage::of([['exitCode' => 0], ['exitCode' => 0]]);

        self::assertSame(0, $t['code']);
        self::assertSame([], $t['failed']);
        self::assertSame([], $t['notMeasured']);
    }

    public function testUnmeasuredCodeTwoIsNotRed(): void
    {
        $t = Triage::of([['exitCode' => 0], ['exitCode' => 2]]);

        self::assertSame(2, $t['code'], '判据自己报的"没测到"不能算红');
        self::assertSame([], $t['failed']);
        self::assertCount(1, $t['notMeasured']);
    }

    public function testCommandNotFoundIsUnmeasured(): void
    {
        $t = Triage::of([['exitCode' => 127]]);

        self::assertSame(2, $t['code']);
        self::assertCount(1, $t['notMeasured']);
    }

    public function testFailureCodeOneIsRed(): void
    {
        $t = Triage::of([['exitCode' => 1]]);

        self::assertSame(1, $t['code']);
        self::assertCount(1, $t['failed']);
        self::assertSame([], $t['notMeasured']);
    }

    public function testAssertionFailureCodeThreeIsRed(): void
    {
        $t = Triage::of([['exitCode' => 3]]);

        self::assertSame(1, $t['code'], '3 = 判据不通过，是红不是"没测到"');
        self::assertCount(1, $t['failed']);
    }

    public function testUnmeasuredWinsButRedIsStillReported(): void
    {
        $t = Triage::of([['exitCode' => 1], ['exitCode' => 2], ['exitCode' => 0]]);

        // 结论是"不能当验收"（2），但不许把已经红的项一起吞掉。
        self::assertSame(2, $t['code']);
        self::assertCount(1, $t['failed']);
        self::assertCount(1, $t['notMeasured']);
    }

    public function testNormalizePhpunitErrorCodeTwoAsRed(): void
    {
        self::assertSame(1, Triage::normalize(2, true), 'PHPUnit 的 2=测试异常，按红计而不是没测到');
        self::assertSame(2, Triage::normalize(2, false), '探针协议的 2 仍是没测到');
        self::assertSame(1, Triage::normalize(1, true));
        self::assertSame(0, Triage::normalize(0, true));
        self::assertSame(127, Triage::normalize(127, true));
    }

    public function testUnmeasuredRejectsZeroAndRedCodes(): void
    {
        self::assertFalse(Triage::unmeasured(0));
        self::assertFalse(Triage::unmeasured(1));
        self::assertFalse(Triage::unmeasured(3));
        self::assertTrue(Triage::unmeasured(2));
        self::assertTrue(Triage::unmeasured(127));
    }
}
