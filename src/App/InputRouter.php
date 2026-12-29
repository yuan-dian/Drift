<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Commands\CommandArg;
use Drift\Errors;
use Drift\Input\CursorShape;
use Drift\Input\FilesDroppedEvent;
use Drift\Input\GestureArena;
use Drift\Input\GestureRecognizer;
use Drift\Input\TapTracker;
use Drift\Input\ImeEvent;
use Drift\Input\InputEvent;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Input\PointerEvent;
use Drift\Input\ScrollEvent;
use Drift\Input\ShortcutResolution;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderObject;
use Drift\Widget\Interaction\Activatable;
use Drift\Widget\Interaction\ActivationContext;
use Drift\Widget\Element;

/**
 * 输入路由主体：键 / 指针 / 滚轮 / 文件拖放四侧的派发 + 手势状态。
 *
 * ★ 顺序的唯一真相是下面三张表（`KEY_STAGES` / `POINTER_STAGES` / `POINTER_PRESS_STAGES`），
 *   写错不报错、只是行为错：Esc 必须在焦点链之前，加速键必须早于激活，右键必须早于
 *   激活与手势；`InputChainOrderTest` 钉住表顺序，行为判据见 `KeyRoutingPriorityTest` 等。
 *
 * 片间组合直连（`ScrollInputRouter` / `TextEditingBridge` / `OverlayManager`）；应用状态只走 `InputHost`，片不持副本。
 *
 * @internal 内部拆分片，同 `FocusManager` —— 不是应用契约
 */
final class InputRouter
{
    /** 一格滚轮的逻辑像素（策略归框架：平台只做 WHEEL_DELTA/120 的量化）。48 = 3 行 × 16px。 */
    private const float WHEEL_NOTCH_PX = 48.0;

    /**
     * 键盘派发顺序：先认领者赢，未认领（返回 false）落下一环。
     *
     * @var list<array{id: string, label: string}>
     */
    public const array KEY_STAGES = [
        ['id' => 'escape', 'label' => 'Esc 前置：浮层 / 拖动 / 手势 / 挂起单击'],
        ['id' => 'editCommands', 'label' => '编辑命令（Ctrl+C / X / V）'],
        ['id' => 'focusChain', 'label' => '焦点链（keyboard() / EditableText）'],
        ['id' => 'accelerators', 'label' => '加速键'],
        ['id' => 'activate', 'label' => 'Enter / Space 激活（不消费）'],
        ['id' => 'contextMenuKey', 'label' => '上下文菜单键（Shift+F10 / Apps）'],
    ];

    /**
     * 指针阶段顺序：前三段在命中测试之前、所有相位都先问；`hitAndPhase` 做命中并按相位分流。
     * 每段走 `bool &$handled` 返回「接管的游标（可为 null）」与「是否已接管」。
     *
     * @var list<array{id: string, label: string}>
     */
    public const array POINTER_STAGES = [
        ['id' => 'overlay', 'label' => '浮层栈（模态遮罩 / 拦截区 / 层内派发）'],
        ['id' => 'capture', 'label' => '指针捕获（捕获期不命中测试）'],
        ['id' => 'scrollBar', 'label' => '滚动条（thumb 拖动 / 轨道翻页）'],
        ['id' => 'hitAndPhase', 'label' => '命中测试与相位分流（down 走 POINTER_PRESS_STAGES）'],
    ];

    /**
     * 按下（down）的裁决顺序：命中测试之后按表过，先认领者返回；最后一段兜底返回游标。
     *
     * @var list<array{id: string, label: string}>
     */
    public const array POINTER_PRESS_STAGES = [
        ['id' => 'contextMenu', 'label' => '右键上下文菜单（弹在指针处）'],
        ['id' => 'nonPrimary', 'label' => '中键吞掉'],
        ['id' => 'disabled', 'label' => '禁用吞掉'],
        ['id' => 'windowDrag', 'label' => '窗口拖动'],
        ['id' => 'pressFeedback', 'label' => '按下态视觉（不消费）'],
        ['id' => 'pointerOwner', 'label' => 'pointer(ownsPress) 接管'],
        ['id' => 'gestureArena', 'label' => '手势竞技场（tap / drag / longPress / doubleTap）'],
        ['id' => 'activate', 'label' => '焦点落上并激活 / 点选输入框'],
    ];

    /** 进行中的手势竞技场。命中链上有 draggable / longPress / doubleTap 声明时开 */
    private ?GestureArena $gestureArena = null;

    /**
     * 挂起等待双击窗口过期的单击；非连击的新 down / 取消一律作废（不兑现）。
     *
     * @var array{fire: \Closure(): void, dueMs: float, owner: Element, doubleTap: \Closure}|null
     */
    private ?array $pendingTap = null;

    /** 第二次按下已命中双击窗口，等本次 up 触发 doubleTap 回调 */
    private ?\Closure $doubleTapArmed = null;

    /** 拖动状态机；懒建 —— 不拖的应用零成本 */
    private ?DragController $drag = null;

    /**
     * 捕获指针的节点：非空 ⇒ 指针事件只发给它，不再命中测试。
     * 捕获的全部意义就是不命中测试；四条释放路径少一条 ⇒ 事件永远发给死节点（抬起 / 卸载 / 失焦 / 浮层外按下）。
     */
    private ?Element $captureNode = null;

    public function __construct(
        private InputHost $host,
        private ScrollInputRouter $scrollInput,
        private TextEditingBridge $textEditing,
        private OverlayManager $overlayHost,
    ) {
    }

    /**
     * 喂一条平台事件。记账 / 失活收口 / 未挂载守卫都在 `Application` 壳里，这里拿到的已挂载。
     */
    public function dispatch(InputEvent $event, Element $root, FocusManager $focus, ?float $timestampMs = null): ?CursorShape
    {
        if ($event instanceof ImeEvent) {
            $this->textEditing->dispatchIme($event);

            return null;
        }

        if ($event instanceof KeyEvent) {
            foreach (self::KEY_STAGES as $stage) {
                $handled = match ($stage['id']) {
                    'escape' => $this->dispatchEscape($event),
                    'editCommands' => $this->textEditing->dispatchEditCommand($event),
                    'focusChain' => $this->dispatchFocusChain($event, $focus),
                    'accelerators' => $this->dispatchAccelerator($event),
                    'activate' => $this->dispatchActivate($event),
                    'contextMenuKey' => $this->dispatchContextMenuKey($event, $focus),
                    default => throw new \LogicException('未知键盘环：' . $stage['id']),
                };
                if ($handled) {
                    return null;
                }
            }

            return null;
        }

        if ($event instanceof PointerEvent) {
            return $this->dispatchPointer($event, $root, $focus, $timestampMs);
        }

        if ($event instanceof ScrollEvent) {
            // 格→像素的换算只在这里发生一次：`$event->delta` 是格，`scrollAt()` 收逻辑像素。
            // 轴由事件带来（壳已把 WM_MOUSEHWHEEL / Shift+竖轮翻成 Horizontal）。
            $px = $event->delta * self::WHEEL_NOTCH_PX;
            $axis = $event->axis;

            // 浮层开着先归浮层：层内滚这一层；拦层外的层滚不动（不穿透）。
            // 提示层不参与命中 ⇒ 这里问不到它，轮子直接穿到主树的视口。
            $hit = $this->overlayHost->hitAt($event->x, $event->y);
            if ($hit !== null) {
                if ($hit->box !== null) {
                    $this->scrollInput->scrollAt($focus->elementAt($hit->entry->element, $hit->box), $axis, $px);
                }

                return null;
            }

            $box = $focus->hitTest($event->x, $event->y, $root);
            $this->scrollInput->scrollAt($box === null ? null : $focus->elementAt($root, $box), $axis, $px);

            return null;
        }

        if ($event instanceof FilesDroppedEvent) {
            $this->dispatchFilesDropped($event, $root, $focus);

            return null;   // 不是指针事件 ⇒ 不改光标
        }

        return null;
    }

    /** Esc 前置：浮层 → 拖动 → 未裁决手势 → 挂起单击；都没命中时收口选区并放行。 */
    private function dispatchEscape(KeyEvent $event): bool
    {
        if (!$event->chord->is(KeyChord::escape())) {
            return false;
        }

        // 不关的层（dismissesOnEsc=false）也吞掉：交回加速键会让 Ctrl+W 绕过对话框。
        $top = $this->overlayHost->overlays()->top();
        if ($top !== null) {
            if ($top->policy->dismissesOnEsc()) {
                $this->overlayHost->dismissOverlay($top);
            }

            return true;
        }

        if ($this->drag?->isDragging() === true) {
            $this->cancelDrag();

            return true;
        }

        if ($this->gestureArena !== null && !$this->gestureArena->isClosed()) {
            $this->gestureArena->leave();
            $this->gestureArena = null;
            $this->cancelPendingTap();

            return true;
        }

        if ($this->pendingTap !== null || $this->doubleTapArmed !== null) {
            $this->cancelPendingTap();

            return true;
        }

        $this->textEditing->finishSelection();

        return false;
    }

    private function dispatchFocusChain(KeyEvent $event, FocusManager $focus): bool
    {
        $focusedBefore = $focus->focused();
        if (!$focus->dispatchKey($event)) {
            return false;
        }
        // 焦点 Element 真变了才把新焦点滚进视口（控件吃别的键不滚）。
        if ($focus->focused() !== $focusedBefore) {
            $this->scrollInput->revealFocused();
        }

        return true;
    }

    private function dispatchAccelerator(KeyEvent $event): bool
    {
        $table = $this->host->accelerators();
        if ($table->resolveShortcut($event->chord) !== ShortcutResolution::Matched) {
            return false;
        }
        $accel = $table->resolve($event->chord);
        if ($accel === null) {
            return false;
        }
        $this->host->dispatch($accel);

        return true;
    }

    /** Enter / Space 激活焦点控件；不消费，后续环仍可认领。 */
    private function dispatchActivate(KeyEvent $event): bool
    {
        $this->activateFocused($event);

        return false;
    }

    private function dispatchContextMenuKey(KeyEvent $event, FocusManager $focus): bool
    {
        if (!$event->chord->is(KeyChord::shift('F10')) && !$event->chord->is(KeyChord::make('Apps'))) {
            return false;
        }
        // 键盘没有指针位置 ⇒ 锚点退化为元素盒（与 WPF 的 Shift+F10 同形）。
        $this->openContextMenu($focus->focused());

        return true;
    }

    /**
     * 系统拖放：命中 → 沿父链冒泡找最近的 `onFilesDropped` 声明者，只投一个（不广播）。
     *
     * 浮层优先、拦层外的层不穿透，与指针分支同构；找不到声明者 ⇒ 静默丢弃（拖到不接收的地方合法）。
     * 坐标先 `(float)` 落局部再运算 —— `$event->x` 跨实例是标量 / Var，直接减浮层偏移会踩 AOT C2679。
     */
    private function dispatchFilesDropped(FilesDroppedEvent $event, Element $root, FocusManager $focus): void
    {
        $x = (float) $event->x;
        $y = (float) $event->y;

        // 浮层优先、拦层外的层不穿透 —— 与指针 / 滚轮同一套命中规则
        $hit = $this->overlayHost->hitAt($x, $y);
        if ($hit !== null) {
            if ($hit->box !== null) {
                $this->deliverFilesDropped($focus->elementAt($hit->entry->element, $hit->box), $event);
            }

            return;
        }

        $box = $focus->hitTest($x, $y, $root);
        $this->deliverFilesDropped($box === null ? null : $focus->elementAt($root, $box), $event);
    }

    /** 沿父链找最近的 `onFilesDropped` 声明者并调一次（异常兜在路由层，不吞泵）。 */
    private function deliverFilesDropped(?Element $element, FilesDroppedEvent $event): void
    {
        for ($node = $element; $node !== null; $node = $node->parent()) {
            $handler = $node->widget()->interaction()->filesDropHandler;
            if ($handler === null) {
                continue;
            }

            try {
                $handler($event);
            } catch (\Throwable $e) {
                // 用 RECOVERABLE：`Errors::abort()` 末尾是 exit()，一次回调异常会杀掉整个进程。
                Errors::report(sprintf(
                    '文件拖放回调异常已隔离，后续事件不受影响 —— %s',
                    Errors::describe($e),
                ), Errors::RECOVERABLE);
            }

            return;   // 只投最近的声明者，不继续冒泡
        }
    }

    /**
     * 指针四相位。
     * down：浮层优先 / 右键菜单 / 禁用吞掉 / 窗口拖动 / `ownsPress` / Drag 裁决 / 激活。
     * move：光标 + 悬停（目标变化才派发）+ 拖放阈值推进。
     * up：放下（激活仍住 down，不做 press/release 视觉）；leave：全部收口。
     *
     * 浮层开着时四相位都先归浮层，但不拦层外的层（Tooltip / Toast）miss 时不关层。
     */
    private function dispatchPointer(PointerEvent $event, Element $root, FocusManager $focus, ?float $timestampMs = null): ?CursorShape
    {
        // 新的 down 一律作废上一笔挂起的单击/双击待触发态；快照留给主树双击配对。
        $pendingBeforeDown = $event->isDown() ? $this->pendingTap : null;
        if ($event->isDown()) {
            $this->cancelPendingTap();
        }

        foreach (self::POINTER_STAGES as $stage) {
            $handled = false;
            $cursor = match ($stage['id']) {
                'overlay' => $this->pointerOverlayStage($event, $focus, $handled),
                'capture' => $this->pointerCaptureStage($event, $handled),
                'scrollBar' => $this->pointerScrollBarStage($event, $root, $focus, $handled),
                'hitAndPhase' => $this->pointerHitAndPhaseStage($event, $root, $focus, $timestampMs, $pendingBeforeDown, $handled),
                default => throw new \LogicException('未知指针阶段：' . $stage['id']),
            };
            if ($handled) {
                return $cursor;
            }
        }

        return null;
    }

    /** 浮层栈：层内派发；拦截区 move/up 不穿透不关；右键点层外关旧并继续往下派发。 */
    private function pointerOverlayStage(PointerEvent $event, FocusManager $focus, bool &$handled): ?CursorShape
    {
        $handled = false;
        $overlayHit = $this->overlayHost->hitAt($event->x, $event->y);
        while ($overlayHit !== null) {
            if ($overlayHit->box !== null) {
                $handled = true;

                return $this->dispatchInsideOverlay($overlayHit->entry, $overlayHit->box, $event, $focus);
            }

            // 点在这一层的拦截区（层外）
            if (!$event->isDown()) {
                if ($event->isMove() || $event->isLeave()) {
                    $focus->hoverTo(null);
                }
                $handled = true;

                return null;
            }

            // 右键点面板外：关掉这张、继续往下（Windows 行为：右键换一处 = 关旧 + 新开）；
            // 主键仍然吞掉（左键点外是取消，不该点到下面的控件）。
            if (!$event->isPrimary()) {
                if (!$overlayHit->entry->policy->dismissesOnTapOutside()) {
                    $handled = true;

                    return null;
                }
                $this->overlayHost->dismissOverlay($overlayHit->entry);
                $overlayHit = $this->overlayHost->hitAt($event->x, $event->y);

                continue;
            }

            $this->releasePointer();   // 浮层优先于捕获
            if ($overlayHit->entry->policy->dismissesOnTapOutside()) {
                $this->overlayHost->dismissOverlay($overlayHit->entry);
            }
            $handled = true;

            return null;
        }

        return null;
    }

    private function pointerCaptureStage(PointerEvent $event, bool &$handled): ?CursorShape
    {
        $handled = false;
        $capture = $this->captureNode;
        if ($capture === null) {
            return null;
        }
        $handled = true;
        $cursor = $this->dispatchToCapture($capture, $event);
        if ($event->isUp() || $event->isLeave()) {
            $this->releasePointer();   // 释放路径 ①：指针抬起 / 离开窗口
            $this->host->focus()?->pressTo(null);
        }

        return $cursor;
    }

    private function pointerScrollBarStage(PointerEvent $event, Element $root, FocusManager $focus, bool &$handled): ?CursorShape
    {
        $handled = false;
        if ($this->scrollInput->isDraggingThumb()) {
            $handled = true;
            if ($event->isMove()) {
                $this->scrollInput->dragThumb($event);

                return null;
            }
            $this->scrollInput->finishThumbDrag();

            return null;
        }
        if ($event->isDown() && $event->isPrimary()
            && $this->scrollInput->beginBarPress($event->x, $event->y, $root, $focus)) {
            $handled = true;

            return null;
        }

        return null;
    }

    private function pointerHitAndPhaseStage(
        PointerEvent $event,
        Element $root,
        FocusManager $focus,
        ?float $timestampMs,
        ?array $pendingBeforeDown,
        bool &$handled,
    ): ?CursorShape {
        $handled = true;
        $hit = $focus->hitTest($event->x, $event->y, $root);   // 只走一次树
        $element = $hit === null ? null : $focus->elementAt($root, $hit);

        if ($event->isDown()) {
            return $this->dispatchPointerDown($event, $hit, $element, $root, $focus, $timestampMs, $pendingBeforeDown);
        }

        if ($event->isMove()) {
            $this->textEditing->extendTextSelection($event->x, $event->y);

            $arena = $this->gestureArena;
            if ($arena !== null && !$arena->isClosed()) {
                $arena->move($event->x, $event->y, $timestampMs);
            }

            if ($this->drag !== null && $this->drag->isDragging()) {
                $this->updateDrag($event->x, $event->y);
            }

            $focus->hoverTo($element);

            return $this->cursorFor($hit, $event->x, $event->y);
        }

        if ($event->isUp()) {
            // 抬起即清按下态（在激活 / 结算之前）：命令失败也不该让按钮一直按着。
            $focus->pressTo(null);

            $arena = $this->gestureArena;
            if ($arena !== null && !$arena->isClosed()) {
                $arena->up($event->x, $event->y, $timestampMs);
            }

            $this->gestureArena = null;
            $this->doubleTapArmed = null;

            if ($this->drag !== null && $this->drag->isDragging()) {
                $this->dropDrag();
            }

            $this->textEditing->finishSelection();

            return null;
        }

        // leave：与窗口失活共用同一条收口路径。
        $this->cancelActiveGestures();

        return null;
    }

    private function dispatchPointerDown(
        PointerEvent $event,
        ?RenderBox $hit,
        ?Element $element,
        Element $root,
        FocusManager $focus,
        ?float $timestampMs,
        ?array $pendingBeforeDown,
    ): ?CursorShape {
        foreach (self::POINTER_PRESS_STAGES as $stage) {
            switch ($stage['id']) {
                case 'contextMenu':
                    if ($event->isSecondary()) {
                        $this->openContextMenu($element, $event->x, $event->y);

                        return null;
                    }
                    break;
                case 'nonPrimary':
                    if (!$event->isPrimary()) {
                        return null;
                    }
                    break;
                case 'disabled':
                    // 必须排在 pointer() / Draggable 之前：它们在 focusHit 前接管，focusHit 拦不住。
                    if ($hit !== null && $hit->isDisabled()) {
                        return null;
                    }
                    break;
                case 'windowDrag':
                    // 排在 pointerOwner 之前 —— 拖窗时这次按下不进控件树。
                    $windowDrag = $this->windowDragOwner($element);
                    if ($windowDrag !== null) {
                        $this->beginWindowDrag($windowDrag);

                        return null;
                    }
                    break;
                case 'pressFeedback':
                    // 先于归属：激活可能被手势推迟到 up，按下反馈不能等到那时。
                    $focus->pressTo($element);
                    break;
                case 'pointerOwner':
                    // 排在 Draggable / arena 之前：pointer(ownsPress) 是最深的自处理声明。
                    $pointerOwner = $this->pointerOwner($element);
                    if ($pointerOwner !== null) {
                        $focus->focusHit($hit, $root);
                        $this->capturePointer($pointerOwner);

                        return $this->dispatchToCapture($pointerOwner, $event);
                    }
                    break;
                case 'gestureArena':
                    $owner = $this->gestureOwner($element);
                    $isSecondTap = $pendingBeforeDown !== null
                        && $event->clickCount === 2
                        && $timestampMs !== null
                        && $timestampMs <= $pendingBeforeDown['dueMs']
                        && $owner === $pendingBeforeDown['owner'];
                    if ($isSecondTap) {
                        $this->doubleTapArmed = $pendingBeforeDown['doubleTap'];
                    }
                    if ($owner !== null) {
                        $this->beginGestureArena($owner, $hit, $root, $focus, $event, $timestampMs);

                        return $this->cursorFor($hit, $event->x, $event->y);
                    }
                    break;
                case 'activate':
                    if ($focus->focusHit($hit, $root)) {
                        $this->activateFocusedWidget();
                        $this->textEditing->beginTextSelection($event->x, $event->y, $event->clickCount, $event->shift);
                    }

                    return $this->cursorFor($hit, $event->x, $event->y);
                default:
                    throw new \LogicException('未知按下裁决阶段：' . $stage['id']);
            }
        }

        return null;
    }

    /**
     * 指针落在浮层**层内**：模态遮罩、主键分流、按下态 / 悬停、光标。
     *
     * 与主树分支分开是因为规则不同，不是按行数切的：
     *   · 浮层里没有拖拽裁决 ⇒ 按下态的寿命就是 down..up；
     *   · 非主键在面板里**什么都不做** —— 菜单项是 `Button`，当成激活会在菜单上
     *     右键**执行那一项**（Windows / WPF / Qt 都不把右键当激活）。
     */
    private function dispatchInsideOverlay(
        OverlayEntry $e,
        RenderBox $box,
        PointerEvent $event,
        FocusManager $focus,
    ): ?CursorShape {
        // 模态：ModalHost 盖满客户区 ⇒ 命中恒非 null；点遮罩 = 关闭意图
        if ($e->policy->paintsScrim() && !$this->hitsModalPanel($box)) {
            if ($event->isDown()) {
                $this->releasePointer();   // 浮层优先于捕获

                if ($e->policy->dismissesOnTapOutside()) {
                    $this->overlayHost->dismissOverlay($e);
                }

                return null;   // 不可关时同样吞掉（遮罩后面不能动）
            }

            if ($event->isMove() || $event->isLeave()) {
                $focus->hoverTo(null);
            }

            return null;
        }

        if ($event->isDown()) {
            if (!$event->isPrimary()) {
                return null;
            }

            // 浮层接管这次按下 ⇒ 捕获让位（用户主动点浮层，不该被拖拽者吃掉）
            $this->releasePointer();

            // 菜单项也是按钮 ⇒ 一样要有按下反馈
            $focus->pressTo($focus->elementAt($e->element, $box));

            // 焦点落在本次点击上 ⇒ 立即激活；命令经 dispatch() 分发 ⇒ 与键盘 Enter 同路
            if ($focus->focusHit($box, $e->element)) {
                $this->activateFocusedWidget();
            }
        } elseif ($event->isUp()) {
            $focus->pressTo(null);
        } elseif ($event->isMove()) {
            $focus->hoverTo($focus->elementAt($e->element, $box));
        } elseif ($event->isLeave()) {
            $focus->hoverTo(null);
            $focus->pressTo(null);
        }

        return $event->isDown() || $event->isMove() ? $this->cursorFor($box, $event->x, $event->y) : null;
    }

    /**
     * 收口所有进行中的指针手势（指针离开客户区 / 窗口失活）。
     * 五处必须一起清，漏一个就是"拖到一半不动"或"某控件永久只收它的事件"：
     * `$captureNode` · `$gestureArena` · `$drag` · thumb 拖动 · 框选手势。不关浮层（失焦 ≠ 放弃）；幂等。
     */
    public function cancelActiveGestures(): void
    {
        $this->releasePointer();
        $this->scrollInput->finishThumbDrag();
        $this->textEditing->finishSelection();

        if ($this->gestureArena !== null) {
            $this->gestureArena->leave();
            $this->gestureArena = null;
        }
        $this->cancelPendingTap();

        if ($this->drag !== null && $this->drag->isDragging()) {
            $this->cancelDrag();
        }

        // 悬停也是手势的一部分（指针已经不在这扇窗上）—— 树没了就不用清
        $this->host->focus()?->hoverTo(null);

        // 按下态同理：拖出窗外 / 窗口失活之后再回来，按钮不该还"按着"
        $this->host->focus()?->pressTo(null);
    }

    /**
     * 开手势竞技场。成员 = Tap + Drag + LongPress，**Tap 必须排首位** —— 默认胜者是 `members[0]`。
     */
    private function beginGestureArena(
        Element $owner,
        ?RenderBox $hit,
        Element $root,
        FocusManager $focus,
        PointerEvent $event,
        ?float $timestampMs,
    ): void {
        $spec = $owner->widget()->interaction();
        $arena = new GestureArena($event->x, $event->y, $timestampMs);

        // Tap：up 无人 claim ⇒ 胜；声明了 doubleTap 时挂起到连击窗口过期
        $arena->add(GestureRecognizer::tap(function (float $tx, float $ty) use (
            $focus, $hit, $root, $owner, $spec, $timestampMs
        ): void {
            if ($this->doubleTapArmed !== null) {
                $handler = $this->doubleTapArmed;
                $this->doubleTapArmed = null;
                $handler($tx, $ty);

                return;
            }
            $fire = function () use ($focus, $hit, $root): void {
                if ($focus->focusHit($hit, $root)) {
                    $this->activateFocusedWidget();
                }
            };
            if ($spec->doubleTapHandler !== null && $timestampMs !== null) {
                $this->pendingTap = [
                    'fire' => $fire,
                    'dueMs' => $timestampMs + TapTracker::DEFAULT_INTERVAL_MS,
                    'owner' => $owner,
                    'doubleTap' => $spec->doubleTapHandler,
                ];

                return;
            }
            $fire();
        }));

        if ($spec->draggable !== null) {
            $draggable = $spec->draggable;
            $arena->add(GestureRecognizer::drag(
                GestureArena::DRAG_THRESHOLD_PX,
                function (float $cx, float $cy) use ($draggable, $owner): void {
                    $this->doubleTapArmed = null;
                    $this->drag()->begin($draggable, $owner);
                    $this->updateDrag($cx, $cy);
                }
            ));
        }

        if ($spec->longPressHandler !== null) {
            $handler = $spec->longPressHandler;
            $arena->add(GestureRecognizer::longPress(
                $spec->longPressMs,
                function (float $x, float $y) use ($handler): void {
                    $this->doubleTapArmed = null;
                    $handler($x, $y);
                }
            ));
        }

        $this->gestureArena = $arena;
    }

    /** 作废挂起的单击与双击待触发态（新 down / 取消 / 失焦共用） */
    private function cancelPendingTap(): void
    {
        $this->pendingTap = null;
        $this->doubleTapArmed = null;
    }

    /** 帧时钟推进：长按到点 / 双击窗口过期，时间由平台注入 */
    public function tick(float $nowMs): void
    {
        $arena = $this->gestureArena;
        if ($arena !== null && !$arena->isClosed()) {
            $arena->poll($nowMs);
        }
        if ($this->pendingTap !== null && $nowMs >= $this->pendingTap['dueMs']) {
            $pending = $this->pendingTap;
            $this->pendingTap = null;
            ($pending['fire'])();
        }
    }

    /** 最近到期的手势时刻（绝对毫秒）；`null` = 没有定时手势 */
    public function nextDeadlineMs(): ?float
    {
        $due = $this->gestureArena?->nextDeadlineMs();
        if ($this->pendingTap !== null) {
            $tapDue = $this->pendingTap['dueMs'];
            if ($due === null || $tapDue < $due) {
                $due = $tapDue;
            }
        }

        return $due;
    }

    /** 沿父链找最近的 draggable / longPress / doubleTap 声明者（子声明覆盖祖先） */
    private function gestureOwner(?Element $element): ?Element
    {
        for ($node = $element; $node !== null; $node = $node->parent()) {
            $spec = $node->widget()->interaction();
            if ($spec->draggable !== null
                || $spec->longPressHandler !== null
                || $spec->doubleTapHandler !== null) {
                return $node;
            }
        }

        return null;
    }

    /**
     * 沿父链找最近的、**声明"按下归我"**的 `pointer()` 声明者。
     * 只看 `ownsPress`，不看有没有 handler：`ownsPress: false` 的中间层只是"想在捕获期收事件"，
     * 不该拦住祖先的接管声明。找到的节点自己必然有 handler，`dispatchToCapture()` 第一跳就命中它。
     */
    private function pointerOwner(?Element $element): ?Element
    {
        for ($node = $element; $node !== null; $node = $node->parent()) {
            $widget = $node->widget();

            if ($widget->interaction()->pointerOwnsPress) {
                return $node;
            }

            // 更近的"自己处理按下"的控件（可聚焦 / `Activatable`）⇒ 让位并返回 null。
            // 否则行级 `ownsPress` 会抢走 cell 里按钮的按下 —— 表格里放按钮点不动，且不报错。
            if ($widget->isFocusable() || $widget instanceof Activatable) {
                return null;
            }
        }

        return null;
    }

    /**
     * 沿父链找最近的、**声明"窗口拖动"**的控件。
     * 窗口拖动是兜底语义：遇到"自己处理按下"的控件就让位（返回 null），不是"找到更近的就换人" ——
     * 否则 AppBar 上的按钮会被祖先抢走按下。让位判据缺一不可：`isFocusable()` / `Activatable` / `pointer()` 声明。
     */
    private function windowDragOwner(?Element $element): ?Element
    {
        for ($node = $element; $node !== null; $node = $node->parent()) {
            $widget = $node->widget();

            if ($widget->isFocusable()
                || $widget instanceof Activatable
                || $widget->interaction()->pointerHandler !== null) {
                return null;
            }

            if ($widget->interaction()->windowDragHandler !== null) {
                return $node;
            }
        }

        return null;
    }

    /**
     * 调一次窗口拖动闭包。
     * 不捕获指针：Win32 的 `WM_NCLBUTTONDOWN` 自己 SetCapture 并进入模态移动循环，框架再捕获 ⇒
     * 拖动结束后 `$captureNode` 还钉在这个控件上，之后每个指针事件都发给它。
     * 异常 ⇒ 报错但不吞泵：拖窗失败最多是"这次没拖动"，不该让窗口冻住。
     */
    private function beginWindowDrag(Element $owner): void
    {
        $handler = $owner->widget()->interaction()->windowDragHandler;

        if ($handler === null) {
            return;
        }

        try {
            $handler();
        } catch (\Throwable $e) {
            Errors::report(sprintf(
                '窗口拖动：回调未捕获异常 —— %s',
                Errors::describe($e),
            ), Errors::RECOVERABLE);
        }
    }

    /**
     * 上下文菜单入口：沿起点 Element 的父链找最近的声明者。
     * 两个触发源共用它 —— 指针右键（起点 = 最深命中，`$atX/$atY` = 指针位置）与
     * 键盘（起点 = 焦点元素，无点 ⇒ 落位退化为元素盒）。
     * 找不到 ⇒ 什么也不做（右键不是"选中"，不报错也不落给焦点）。
     */
    private function openContextMenu(?Element $hit, ?float $atX = null, ?float $atY = null): void
    {
        $this->cancelPendingTap();

        for ($element = $hit; $element !== null; $element = $element->parent()) {
            $menu = $element->widget()->interaction()->contextMenu;

            if ($menu !== null) {
                $this->overlayHost->showMenu($menu->panel(), $element, $atX, $atY);

                return;
            }
        }
    }

    /** 焦点控件的 Enter / Space ⇒ 激活；指针路径同样以 `activateFocusedWidget()` 为终点。 */
    private function activateFocused(KeyEvent $event): void
    {
        if (!$event->chord->is(KeyChord::enter()) && !$event->chord->is(KeyChord::make('Space'))) {
            return;
        }

        $this->activateFocusedWidget();
    }

    /**
     * 激活当前焦点控件 —— 键盘（Enter/Space）与指针（按下）两路径的**唯一**入口。
     * 激活的语义归控件自己（`Activatable`）：本方法只做"声明式浮层优先"与打包上下文，
     * 零具体控件类认知。
     */
    private function activateFocusedWidget(): void
    {
        $element = $this->host->focus()?->focused();
        $widget = $element?->widget();

        // 声明式浮层（`overlayPanel()`）优先：激活它 = 开/关那个面板，不走 `onPressed` / 命令。
        // 按"能力"而非"类型"判 —— 唯一没有 `instanceof` 的分支。
        $factory = $widget?->interaction()->overlayPanelFactory;
        if ($factory !== null && $element !== null) {
            $this->overlayHost->toggleWidgetPanel($element, $factory);

            return;
        }

        // 能力接口：`Menu` 覆写 `activate()` 即生效，多态天然优先，顺序纪律消失。
        if (!$widget instanceof Activatable) {
            return;
        }

        $widget->activate(new ActivationContext(
            $element,
            function (string $command, CommandArg $arg): void {
                $this->host->dispatch($command, $arg);
            },
        ));
    }

    /**
     * 命中的盒是否落在**模态面板**里（而非遮罩上）。
     * 判据是"父链上有一个自称面板的盒"（`panelRect() !== null`）—— 遮罩上的命中停在
     * `Center` / `ModalHost`。面板盒含 `shadowBlur` 的投影留白 ⇒ 那几像素也算"面板内"。
     */
    private function hitsModalPanel(?RenderObject $hit): bool
    {
        for ($node = $hit; $node !== null; $node = $node->parent()) {
            if ($node->panelRect() !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * 把一条指针事件交给捕获者。
     * 坐标不换算：回调拿到客户区坐标（与 `PointerEvent` 同源），要局部坐标自己减 `absoluteOrigin()`。
     * 回调抛异常 ⇒ 报错并释放捕获，否则之后每个指针事件都炸一次且树里没人能收（静默冻住）。
     */
    private function dispatchToCapture(Element $node, PointerEvent $event): ?CursorShape
    {
        $handler = null;
        for ($n = $node; $n !== null; $n = $n->parent()) {
            $candidate = $n->widget()->interaction()->pointerHandler;
            if ($candidate !== null) {
                $handler = $candidate;

                break;
            }
        }

        if ($handler === null) {
            return null;   // 捕获者没声明回调：合法（捕获只用于"吃掉事件"）
        }

        try {
            $result = $handler($event, $node);
        } catch (\Throwable $e) {
            Errors::report(sprintf(
                '指针捕获：回调未捕获异常 —— %s',
                Errors::describe($e),
            ), Errors::RECOVERABLE);
            $this->releasePointer();

            return null;
        }

        return $result instanceof CursorShape ? $result : null;
    }

    /**
     * 光标解析的唯一入口：先问命中的盒（`cursorAt`），它不表态才回落到 `Widget::cursor()` 父链。
     * 局部坐标 = 客户区 − `absoluteOrigin()`，与 `hitTest()` 同口径。
     */
    private function cursorFor(?RenderBox $hit, float $x, float $y): CursorShape
    {
        if ($hit !== null) {
            [$ox, $oy] = RenderBox::absoluteOrigin($hit);
            $shape = $hit->cursorAt($x - $ox, $y - $oy);
            if ($shape !== null) {
                return $shape;
            }
        }

        return $this->host->focus()?->cursorOf($hit) ?? CursorShape::Default;
    }

    /**
     * 捕获指针：从这个节点起的指针事件**只发给它**，不再命中测试。
     * 没有引用计数，后一次覆盖前一次（平台单指针）；释放有四条路，少一条就是死节点收事件。
     * @api 壳在 `Application::capturePointer()`（控件经 `application()` 调它）。
     */
    public function capturePointer(Element $node): void
    {
        $this->cancelPendingTap();
        $this->captureNode = $node;
    }

    /**
     * 释放指针捕获（幂等；没捕获 ⇒ 无事发生）。
     * @api 壳在 `Application::releasePointer()`。
     */
    public function releasePointer(): void
    {
        $this->captureNode = null;
    }

    /** 当前捕获者（测试 / devtools；@internal 壳在 `Application::captureNode()`） */
    public function captureNode(): ?Element
    {
        return $this->captureNode;
    }

    // ── 应用内拖放：声明住 Widget，状态机住 `DragController` ──────────
    //
    // ★ 三个相位方法全是 **private**：拖动是指针手势，只能由 `dispatchPointer()`
    //   推进。public 直调入口会让"拖动源是谁"有两个答案 —— 命中链的声明者（精确）
    //   与 `focus()->lastHit()`（猜的），同一概念两套规则迟早不一致。

    /**
     * 拖动状态机（读面）。`down` 在 `Draggable` 上开竞技场，`move` 过阈值才 `begin`。
     */
    public function drag(): DragController
    {
        return $this->drag ??= new DragController();
    }

    /** 指针移动：刷新悬停目标（**目标变化才通知** `onHover`） */
    private function updateDrag(float $x, float $y): void
    {
        $root = $this->host->root();
        $focus = $this->host->focus();
        $drag = $this->drag;

        if ($root === null || $focus === null || $drag === null || !$drag->isDragging()) {
            return;
        }

        $hit = $focus->hitTest($x, $y, $root);

        $drag->hoverTo($hit === null ? null : $focus->elementAt($root, $hit));
    }

    /**
     * 放下：命中 `DragTarget` ⇒ 交出负载。
     *
     * @return bool 是否被接收
     */
    private function dropDrag(): bool
    {
        return $this->drag?->drop() ?? false;
    }

    /** 取消拖动（ESC 也会 cancel —— 见 `dispatch()` 的 ESC 分支） */
    private function cancelDrag(): void
    {
        $this->drag?->cancel();
    }
}
