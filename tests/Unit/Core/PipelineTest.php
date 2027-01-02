<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Core;

use Drift\Core\Pipeline;
use Drift\Errors;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 标脏登记位：写侧一处置位、settle 一处清位。
 *
 * 与只增序号的区别不在"能不能判"，而在**新增变更点的成本**：序号要求改 `Frame`
 * 去比对，漏推进就整帧跳过；登记位只要求调用处 `markDirty()`。
 */
final class PipelineTest extends TestCase
{
    #[Test]
    public function testDirtyFlagSetsAndClears(): void
    {
        $pipeline = new Pipeline();

        $pipeline->beginFrame();
        self::assertFalse($pipeline->pendingBuild(), '没有 setState ⇒ 不欠重建');

        $pipeline->markDirty();
        self::assertTrue($pipeline->pendingBuild(), '标脏必须置位');

        $pipeline->clearPendingBuild();
        self::assertFalse($pipeline->pendingBuild(), 'settle 消费后必须清位');
        $pipeline->endFrame();
    }

    #[Test]
    public function settle期间的新脏留到下一帧(): void
    {
        $pipeline = new Pipeline();
        $pipeline->beginFrame();
        $pipeline->markDirty();

        // settle 开始时清位，模拟"这一帧正在消费"
        $pipeline->clearPendingBuild();

        // settle / build 里再 setState：清位之后置位 ⇒ 下一帧仍会 settle
        $pipeline->markDirty();
        self::assertTrue($pipeline->pendingBuild(), 'settle 期间的新脏不能被这一帧吞掉');

        $pipeline->endFrame();
    }

    #[Test]
    public function testUrgentAddedMidFrameStaysUrgent(): void
    {
        $pipeline = new Pipeline();

        // 帧前：一笔节奏档 + 一笔急账
        $pipeline->scheduleNextFrame();
        $pipeline->scheduleFrame();
        $pipeline->beginFrame();
        self::assertFalse($pipeline->wantsFrameImmediately(), '帧前的急账已被本帧消费');

        // 帧内再举手（焦点环 / 像素脏）：这一帧已画过，必须再来一帧，且要立刻
        $pipeline->scheduleFrame();
        self::assertTrue(
            $pipeline->wantsFrameImmediately(),
            '帧内新增的急账被判成"只要节奏" ⇒ 焦点环白等一帧',
        );

        $pipeline->endFrame();
    }

    #[Test]
    public function lastPaintRegionStartsNullAndTakesTheFinalRegion(): void
    {
        $pipeline = new Pipeline();
        self::assertNull($pipeline->lastPaintRegion(), '还没画过时不能伪造损伤区');

        $partial = DamageRegion::of(new Rect(10.0, 20.0, 30.0, 40.0));
        $pipeline->notePaintRegion($partial);
        self::assertSame($partial, $pipeline->lastPaintRegion(), '定稿的局部损伤区必须原样可读');

        $full = DamageRegion::full();
        $pipeline->notePaintRegion($full);
        self::assertTrue($pipeline->lastPaintRegion()?->isFull() === true, '退化成整帧后的最终值要覆盖局部账');
    }

    #[Test]
    public function lastPaintFullReasonTracksWholeFrameAndClearsOnPartial(): void
    {
        $pipeline = new Pipeline();
        self::assertNull($pipeline->lastPaintFullReason(), '还没画过时不能伪造整帧原因');

        $pipeline->notePaintRegion(DamageRegion::full(), Pipeline::FULL_FIRST);
        self::assertSame(Pipeline::FULL_FIRST, $pipeline->lastPaintFullReason(), '整帧原因必须原样可读');

        $partial = DamageRegion::of(new Rect(10.0, 20.0, 30.0, 40.0));
        $pipeline->notePaintRegion($partial);
        self::assertNull($pipeline->lastPaintFullReason(), '局部帧要清掉上一帧的整帧原因（不能残留）');

        $pipeline->notePaintRegion(DamageRegion::full(), Pipeline::FULL_BACKDROP_BLUR);
        self::assertSame(Pipeline::FULL_BACKDROP_BLUR, $pipeline->lastPaintFullReason());

        $reasons = [
            Pipeline::FULL_FIRST,
            Pipeline::FULL_LAYOUT,
            Pipeline::FULL_UNSUPPORTED,
            Pipeline::FULL_DAMAGE_EMPTY,
            Pipeline::FULL_DAMAGE_FULL,
            Pipeline::FULL_BACKDROP_BLUR,
        ];
        self::assertSame(
            $reasons,
            \array_values(\array_unique($reasons)),
            '整帧原因 code 不能重名（devtools 按 code 映射人话）',
        );
    }

    #[Test]
    public function testCloseRunsEachHookOnceAndOnlyOnce(): void
    {
        $pipeline = new Pipeline();
        $runs = 0;
        $source = new \stdClass();

        $pipeline->onClose($source, static function () use (&$runs): void { ++$runs; });
        // 同一来源重复登记（每次 push / submit 都会来一次）：只留第一条
        $pipeline->onClose($source, static function () use (&$runs): void { $runs += 10; });

        $pipeline->close();
        $pipeline->close(); // 幂等：第二条 close 不该再跑一遍

        self::assertSame(1, $runs, '同一来源只占一位，close 也只生效一次');
    }

    #[Test]
    public function testHookRegisteredAfterCloseRunsImmediately(): void
    {
        $pipeline = new Pipeline();
        $pipeline->close();

        $seen = null;
        $pipeline->onClose(new \stdClass(), static function (Pipeline $owner) use (&$seen): void {
            $seen = $owner;
        });

        self::assertSame($pipeline, $seen, '关闭后登记必须当场生效，否则条目永远留着');
    }

    #[Test]
    public function testOneThrowingHookDoesNotStopTheRest(): void
    {
        $pipeline = new Pipeline();
        $ran = 0;

        $pipeline->onClose(new \stdClass(), static function (): void {
            throw new \RuntimeException('清场炸了');
        });
        $pipeline->onClose(new \stdClass(), static function () use (&$ran): void { ++$ran; });

        $pipeline->close();

        self::assertSame(1, $ran, '一条清场抛了，后面的还得跑');
        self::assertTrue($pipeline->isClosed(), '抛异常不许让窗口留在"没关"的状态');
        self::assertStringContainsString(
            '[DX] lifecycle/close-hook-failed',
            \implode("\n", Errors::recentDiagnostics()),
            '一条清场抛了要留痕 —— 静默少清就是"关窗后还有条目钉着"',
        );
    }
}
