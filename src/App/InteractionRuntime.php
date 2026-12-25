<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Core\Pipeline;
use Drift\Input\CursorShape;
use Drift\Input\InputEvent;
use Drift\Input\KeyEvent;
use Drift\Input\PointerEvent;
use Drift\Input\ScrollEvent;
use Drift\Input\TapTracker;
use Drift\Rendering\Canvas;
use Drift\Rendering\ColorToken;
use Drift\Rendering\Paint;
use Drift\Theme\ThemeData;
use Drift\Widget\Element;

/**
 * 交互域：输入模态、点击链、输入时刻，以及一条输入从到达到交给路由的编排。
 *
 * ★ 焦点环的三维（可见 / 目标 / 已画）只住这里。散在壳里时要四处手工同步，
 *   漏一处就是"焦点变了但环不刷新"或"静止应用空转"。
 * ★ 顺序是契约：切管线 ⇒ 记时刻 ⇒ 标点击链 ⇒ 翻模态 ⇒ 守卫 ⇒ 语义 ⇒ 路由。
 *   模态在守卫之前（失活事件也要翻），语义在守卫之后（未挂载没有树）。
 *
 * @internal 由 `AppShell` 持有
 */
final class InteractionRuntime
{
    private readonly TapTracker $taps;

    /** 输入模态：`true` = 最近一次是键盘（`:focus-visible` 的依据） */
    private bool $keyboardVisible = false;

    private float $lastInputMs = 0.0;

    private ?Element $paintedRing = null;

    public function __construct(
        private readonly InputHost $host,
        private readonly InputRouter $router,
        private readonly SemanticsRuntime $semantics,
        private readonly Pipeline $pipeline,
    ) {
        $this->taps = new TapTracker();
    }

    /** 最近一次输入时刻 —— `after()` 的计时基准之一，取它与上一帧的较大者 */
    public function lastInputMs(): float
    {
        return $this->lastInputMs;
    }

    /** 本帧该画焦点环的目标（`null` = 指针模态或没有焦点） */
    public function ringTarget(): ?Element
    {
        return $this->keyboardVisible ? $this->host->focus()?->focused() : null;
    }

    /** 上一次真的画上屏的环目标（`null` = 上次没画） */
    public function paintedRing(): ?Element
    {
        return $this->paintedRing;
    }

    public function markRingPainted(?Element $element): void
    {
        $this->paintedRing = $element;
    }

    /**
     * 这个环还没上屏吗（本帧要不要画）。
     *
     * `null` ⇒ 用当前目标。跑帧前传快照（决定本帧画不画），帧末不传（决定还欠不欠
     * 一帧）—— 两处同一个判据，分开写两份必然漂移。
     */
    public function ringPending(?Element $element = null): bool
    {
        return ($element ?? $this->ringTarget()) !== $this->paintedRing;
    }

    /**
     * 把焦点环画到最上层 —— 应用级叠加，不侵入任何控件。
     *
     * ★ 挂在 `Frame::run()` 的 afterPaint：树与浮层都画完之后再画，环才压在最上层。
     * ★ 不做成 `Modifier` 或各控件自绘：盒状态跨重建会丢，给 `RenderObject` 注入
     *   焦点查询也比这一处多。
     * ★ 形状由盒回答（`outlineRadius()`），这里只决定画不画与颜色：主题 `Accent`
     *   2px 外扩描边，圆角跟随控件。
     */
    public function paintRing(Canvas $canvas, ThemeData $theme): void
    {
        $focused = $this->ringTarget();

        if ($focused === null) {
            return;
        }

        $box = $focused->effectiveBox();

        if ($box === null || !$box->hasSize()) {
            return;
        }

        $box->paintOutline(
            $canvas,
            Paint::stroke($theme->color(ColorToken::Accent), 2.0),
        );
    }

    /** 窗口失活：拖到一半切走时 up / leave 不会来，点击链同样断 */
    public function cancelGestures(): void
    {
        $this->router->cancelActiveGestures();
        $this->taps->reset();
    }

    /**
     * 喂一条已过窗口级分流的输入。
     *
     * 先记时刻再判守卫：守卫提前返回也不该丢掉"用户动了一下"这个事实。
     */
    public function dispatch(InputEvent $event, ?float $timestampMs = null): ?CursorShape
    {
        // 输入入口一个作用域：回调里的 `setState()` 是帧外写，不切会记到别的窗口账上；
        // 退出恢复外层（嵌套驱动别的窗口时不会把本窗后续记账劫持过去）。
        /** @var ?CursorShape $result */
        $result = Pipeline::scoped($this->pipeline, function () use ($event, $timestampMs): ?CursorShape {
            return $this->dispatchInScope($event, $timestampMs);
        });

        return $result;
    }

    private function dispatchInScope(InputEvent $event, ?float $timestampMs): ?CursorShape
    {
        if ($timestampMs !== null) {
            $this->lastInputMs = $timestampMs;
        }

        // 标注按时间算，脚本记的是输入本身 —— 所以必须在 `Recorder::tapInput()` 之后
        if ($event instanceof PointerEvent && $timestampMs !== null) {
            $event = $this->taps->annotate($event, $timestampMs);
        }

        $this->trackModality($event);

        $root = $this->host->root();
        $focus = $this->host->focus();
        if ($root === null || $focus === null) {
            return null;
        }

        // UIA 的四个半边：读屏把意图翻成输入事件，与其他事件同队；不是指针 ⇒ 不改光标
        if ($this->semantics->dispatchEvent($event)) {
            return null;
        }

        return $this->router->dispatch($event, $root, $focus, $timestampMs);
    }

    /** 帧时钟推进定时手势（长按 / 双击窗口） */
    public function tick(float $nowMs): void
    {
        Pipeline::scoped($this->pipeline, function () use ($nowMs): void {
            $this->router->tick($nowMs);
        });
    }

    /** 最近到期的手势时刻（绝对毫秒） */
    public function nextDeadlineMs(): ?float
    {
        return $this->router->nextDeadlineMs();
    }

    /**
     * 导航键 ⇒ 键盘态；指针 / 滚轮 ⇒ 指针态；编辑键不改（点进输入框再打字不该冒出蓝框）。
     *
     * ★ 只在真翻转时排帧：模态是焦点环的另一半，而环不走 `setState` ⇒ 没有别的脏信号。
     *   无脑每次都调会让鼠标移动把帧时钟钉死。
     */
    private function trackModality(InputEvent $event): void
    {
        if ($event instanceof KeyEvent && $event->isFocusNavigation()) {
            if (!$this->keyboardVisible) {
                $this->keyboardVisible = true;
                $this->pipeline->scheduleFrame();
            }

            return;
        }

        if (($event instanceof PointerEvent || $event instanceof ScrollEvent) && $this->keyboardVisible) {
            $this->keyboardVisible = false;
            $this->pipeline->scheduleFrame();
        }
    }
}
