<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Core;

use Drift\Core\Pipeline;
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
}
