<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Core\Tracker;

/**
 * `StatefulWidget` 的 Element。
 *
 * 在 Element 基座上多两件事：挂载时造 `State`（整个生命周期只造一次）、
 * 卸载时调 `dispose()`；diff / 子层展开复用基座。
 *
 * @api
 */
final class StatefulElement extends Element
{
    private ?State $state = null;

    /** 本节点的盒是不是 `State` 直接产的（决定 `rebuild()` 走哪条路） */
    private bool $boxFromState = false;

    public function __construct(StatefulWidget $widget)
    {
        parent::__construct($widget);
    }

    public function state(): ?State
    {
        return $this->state;
    }

    /** 滚动容器：`State` 实现 `ScrollMetrics` 就给（`ScrollView` / `LazyList` 走这条） */
    #[\Override]
    public function semanticsScrollMetrics(): ?ScrollMetrics
    {
        $s = $this->state;

        return $s instanceof ScrollMetrics ? $s : null;
    }

    #[\Override]
    public function mount(?Element $parent, BuildContext $context): void
    {
        $state = $this->widget->createState();
        $state->attach($this, $this->widget);
        $this->state = $state;

        parent::mount($parent, $context);

        // 直接挂在可见树里 ⇒ 挂载完成即"首次可见"。Offstage 隐藏页等转可见时
        // 由 OffstageElement 调 activateTree；两条路都只跑一次（callActivate 幂等）。
        if ($this->isActive()) {
            $this->state?->callActivate();
        }
    }

    /**
     * 造盒：**先问 State，再走基座**。
     *
     * @internal 由 `Element::mount()` / `syncChildren()` 调
     */
    #[\Override]
    protected function syncBox(): void
    {
        $box = null;
        $state = $this->state;
        $widget = $this->widget;
        if ($state !== null && $widget instanceof StatefulWidget) {
            $box = $widget->createRenderObjectFromState($this->context, $state);
        }

        if ($box !== null) {
            $this->box = $box;
            $this->boxFromState = true;
            // `setMods()` 不能省：少了它 `Spinner->padding(8)` 的修饰无处可去。
            $box->setCursor($widget->cursorShape());
            $box->setMods($widget->mods());

            return;
        }

        $this->boxFromState = false;
        parent::syncBox();
    }

    #[\Override]
    protected function didUpdateWidget(Widget $newWidget): void
    {
        // 顺序不能反：先由框架落新描述，再交给用户钩子 —— 覆写者不必记得
        // `parent::didUpdateWidget()`，漏调也不会让 `$this->widget` 停在旧值。
        $this->state?->adoptWidget($newWidget);

        // 换新描述，State 本身不换 —— 所以"跟手输入不丢、展开状态还在"
        $this->state?->didUpdateWidget($newWidget);
    }

    public function rebuild(): void
    {
        $this->state?->consumeDirty();
        $state = $this->state;
        if ($state === null) {
            return; // 未挂载：没有 State 就没有子层
        }

        // 叶子：只换盒，不产子、不调 build()；盒里带 State 当前值。
        // `consumeDirty()`（上面那句）不能省，否则 settle() 的重建判据永远为真。
        if ($this->boxFromState) {
            $this->syncBox();

            return;
        }

        $state->noteRebuilt();     // 收敛循环的"有没有重建"判据（settle() 用前后差）
        // enter/leave：标脏检测（E-FLUSH-CYCLE）+ 依赖采集（build 里读的 Cell 记到
        // 本 State）。只包 build() 不包 updateChildren() —— 子节点有自己的 State。
        $state->enterBuild();
        try {
            Tracker::enter();
            try {
                $built = $state->build($this->context);
            } finally {
                $read = Tracker::leave();
            }
        } finally {
            $state->leaveBuild();
        }

        // 先订再挂子层：`updateChildren()` 里子节点 mount 可能同步写格子，晚了会漏一帧
        $state->syncReactiveDeps($read);

        $this->updateChildren([$built]);
    }

    #[\Override]
    protected function onMount(): void
    {
        // 订阅只在 initState 里做，且必须在首次 build 之前
        $this->state?->callInit();
    }

    #[\Override]
    public function unmount(): void
    {
        parent::unmount();
        $state = $this->state;
        if ($state !== null) {
            $state->dispose();
            $state->dropDisposers();   // 订阅、命令、自定义清理框架侧兜底全退
        }
    }
}
