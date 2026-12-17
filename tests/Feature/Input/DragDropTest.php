<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Input;

use Drift\Dev\Smoke\App\MenuApplication;
use Drift\Testing\RecordingSurface;
use Drift\Dev\Smoke\Overlay\FlatBox;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Input\PointerEvent;
use Drift\Layout\RenderFlex;
use Drift\Widget\Interaction\Draggable;
use Drift\Widget\Interaction\DragTarget;
use Drift\Widget\Menu\ContextMenu;

/**
 * 应用内拖放（§A.3.5）：**只有指针能驱动**，且"没动就不通知"。
 *
 * ★ 判据里最容易写假绿的是"目标不变 ⇒ 不重复通知"：只验 `hover === [true]`
 *   在**从不通知**的实现下也成立 ⇒ 必须前一步真的产生过 `true`。
 * ★ 三条声明位（`draggable` / `contextMenu` / `dragTarget`）同在一处断言：它们
 *   是同一批加到 `Widget` 基类的声明缝，缺一条另一条也会跟着读不到。
 * ★ 驱动一律走 `dispatchInput()` 的指针相位：`beginDrag()` / `updateDrag()` 那套
 *   直调入口已删除 —— 它们与命中链给出两套"拖动源是谁"的答案。
 */
final class DragDropTest extends SmokeTestCase
{
    /** @return array{0: MenuApplication, 1: array{0: float, 1: float}, 2: array{0: float, 1: float}} */
    private static function boot(): array
    {
        $app = new MenuApplication();
        $app->attach(
            new RecordingSurface(),
            BoxConstraints::tight(new Size(320.0, 240.0)),
        );
        $app->frame(16.0, BoxConstraints::tight(new Size(320.0, 240.0)));

        // 根 Column = [菜单栏 · 可右键+可拖的行 · 放置目标行 · 另一个可右键的行]
        $colBox = $app->rootBox();
        $rows = $colBox instanceof RenderFlex ? $colBox->children() : [];
        $rowBox = $rows[1] ?? null;
        $targetBox = $rows[2] ?? null;

        return [
            $app,
            $rowBox === null ? [0.0, 0.0] : boxOrigin($rowBox),
            $targetBox === null ? [0.0, 0.0] : boxOrigin($targetBox),
        ];
    }

    public function testDragSequenceNotifiesEnterLeaveAndDrop(): void
    {
        [$app, [$rx, $ry], [$tx, $ty]] = self::boot();

        $app->dispatchInput(PointerEvent::down($rx + 5.0, $ry + 5.0));
        check(
            '拖放 · 按下不开始拖动（阈值之前，按下 ≠ 拖动）',
            !$app->drag()->isDragging(),
            'dragging=' . \var_export($app->drag()->isDragging(), true),
        );

        // 拖到放置目标行：位移远超 6px 阈值 ⇒ begin + 第一次 hoverTo
        $app->dispatchInput(PointerEvent::move($tx + 5.0, $ty + 5.0));
        check(
            '拖放 · 过阈值 ⇒ 起拖且进入 DragTarget ⇒ onHover(true)',
            $app->drag()->isDragging() && $app->hover === [true],
            'dragging=' . \var_export($app->drag()->isDragging(), true)
                . ' hover=' . \json_encode($app->hover),
        );

        $app->dispatchInput(PointerEvent::move($tx + 9.0, $ty + 9.0));
        check(
            '拖放 · 目标不变 ⇒ 不重复通知（§9.1 语义 #5 同源）',
            $app->hover === [true],
            'hover=' . \json_encode($app->hover),
        );

        $app->dispatchInput(PointerEvent::move($rx + 200.0, $ry + 5.0));
        check(
            '拖放 · 离开目标 ⇒ onHover(false)',
            $app->hover === [true, false],
            'hover=' . \json_encode($app->hover),
        );

        $app->dispatchInput(PointerEvent::move($tx + 5.0, $ty + 5.0));
        $app->dispatchInput(PointerEvent::up($tx + 5.0, $ty + 5.0));
        check(
            '拖放 · up 把负载交给命中的 DragTarget（负载来自行上的声明）',
            $app->drop === ['user-7'],
            'drop=' . \json_encode($app->drop),
        );
        check(
            '拖放 · 放下后退出拖动态',
            !$app->drag()->isDragging(),
            'dragging=' . \var_export($app->drag()->isDragging(), true),
        );
    }

    public function testDropOnEmptySpaceReturnsFalseAndEscCancels(): void
    {
        [$app, [$rx, $ry]] = self::boot();
        $before = count($app->drop);

        // 起点同一行、横向移动 ⇒ 过了阈值但没进任何 `DragTarget`
        $app->dispatchInput(PointerEvent::down($rx + 5.0, $ry + 5.0));
        $app->dispatchInput(PointerEvent::move($rx + 200.0, $ry + 5.0));
        $app->dispatchInput(PointerEvent::up($rx + 200.0, $ry + 5.0));
        check(
            '拖放 · 拖空 ⇒ up 不派发 onAccept',
            count($app->drop) === $before && !$app->drag()->isDragging(),
            'drop=' . count($app->drop) . ' dragging=' . \var_export($app->drag()->isDragging(), true),
        );

        $app->dispatchInput(PointerEvent::down($rx + 5.0, $ry + 5.0));
        $app->dispatchInput(PointerEvent::move($rx + 200.0, $ry + 5.0));
        check(
            '拖放 · 拖动中（ESC 取消的前置条件）',
            $app->drag()->isDragging(),
            'dragging=' . \var_export($app->drag()->isDragging(), true),
        );

        $app->dispatchInput(KeyEvent::down(KeyChord::escape()));
        check(
            '拖放 · ESC 取消（不派发 onAccept）',
            !$app->drag()->isDragging() && count($app->drop) === $before,
            'drop=' . count($app->drop),
        );
    }

    public function testThreeDeclarationSlotsLiveOnWidget(): void
    {
        check(
            '声明 · draggable / contextMenu / dragTarget 落在 widget 上（可被宿主读回）',
            FlatBox::make(10.0, 10.0)->draggable(Draggable::make(1))->interaction()->draggable?->payload() === 1
                && FlatBox::make(10.0, 10.0)->dragTarget(DragTarget::make())->interaction()->dragTarget instanceof DragTarget
                && FlatBox::make(10.0, 10.0)->contextMenu(ContextMenu::make())->interaction()->contextMenu instanceof ContextMenu,
        );
    }
}
