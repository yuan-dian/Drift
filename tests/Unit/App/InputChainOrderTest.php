<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\InputRouter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 输入顺序的契约：三张声明表是唯一真相，这里钉表的顺序与形状。
 *
 * 行为由 Feature 判据逐对验：Esc 浮层 / 手势在 `Overlay/*` 与 `LongPressDoubleTapTest`；
 * 焦点链 vs 加速键、加速键 vs 激活在 `KeyRoutingPriorityTest`；控件键盘 vs 菜单键在
 * `ContextMenuKeyTest`；浮层 > 捕获 > 禁用 > 窗口拖动 > ownsPress 在 `OverlayHitTest` /
 * `PointerCaptureTest` / `PressClaimTest` / `TitleBarDragTest`。
 */
final class InputChainOrderTest extends TestCase
{
    #[Test]
    public function testKeyboardStagesInContractOrder(): void
    {
        self::assertSame(
            ['escape', 'editCommands', 'focusChain', 'accelerators', 'activate', 'contextMenuKey'],
            array_column(InputRouter::KEY_STAGES, 'id'),
        );
        self::assertStageLabels(InputRouter::KEY_STAGES);
    }

    #[Test]
    public function testPointerStagesInContractOrder(): void
    {
        self::assertSame(
            ['overlay', 'capture', 'scrollBar', 'hitAndPhase'],
            array_column(InputRouter::POINTER_STAGES, 'id'),
        );
        self::assertStageLabels(InputRouter::POINTER_STAGES);
    }

    #[Test]
    public function testPointerPressStagesInContractOrder(): void
    {
        self::assertSame(
            ['contextMenu', 'nonPrimary', 'disabled', 'windowDrag', 'pressFeedback', 'pointerOwner', 'gestureArena', 'activate'],
            array_column(InputRouter::POINTER_PRESS_STAGES, 'id'),
        );
        self::assertStageLabels(InputRouter::POINTER_PRESS_STAGES);
    }

    /** @param list<array{id: string, label: string}> $stages */
    private static function assertStageLabels(array $stages): void
    {
        $ids = array_column($stages, 'id');
        self::assertSame(array_values(array_unique($ids)), $ids, '阶段 id 不能重复');
        foreach ($stages as $stage) {
            self::assertNotSame('', trim($stage['label']), $stage['id'] . ' 缺 label');
        }
    }
}
