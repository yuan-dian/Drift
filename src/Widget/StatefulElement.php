<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Layout\RenderBox;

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
    public function mount(?Element $parent, BuildContext $context, bool $activate = true): void
    {
        $state = $this->widget->createState();
        $state->attach($this, $this->widget);
        $this->state = $state;

        parent::mount($parent, $context, $activate);

        // Offstage 的 parked 子树等转可见才激活；callActivate 幂等，两条路只跑一次
        if ($activate && $this->isActive()) {
            $this->state?->callActivate();
        }
    }

    /**
     * 造盒：**先问 State，再走基座**（换盒收口仍由基类 `Element::syncBox()` 负责）。
     *
     * @internal
     */
    #[\Override]
    protected function createBox(): ?RenderBox
    {
        $state = $this->state;
        $widget = $this->widget;
        if ($state !== null && $widget instanceof StatefulWidget) {
            $box = $widget->createRenderObjectFromState($this->context, $state);
            if ($box !== null) {
                $this->boxFromState = true;

                return $box;
            }
        }

        $this->boxFromState = false;

        return parent::createBox();
    }

    /** 既有盒是否与当前 State / 描述等价（State 叶控件实现 `updateRenderObjectFromState()`） */
    #[\Override]
    protected function reuseBox(): bool
    {
        $box = $this->box;
        $state = $this->state;
        $widget = $this->widget;
        if ($box !== null && $this->boxFromState && $state !== null && $widget instanceof StatefulWidget) {
            return $widget->updateRenderObjectFromState($box, $this->context, $state);
        }

        return parent::reuseBox();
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

        // 叶子：State 直产盒，不产子、不调 build()；盒里带 State 当前值。
        // `consumeDirty()`（上面那句）不能省，否则 settle() 的重建判据永远为真。
        if ($this->boxFromState) {
            // 叶子不调 noteRebuilt()：rebuiltCount 量的是 build 次数，叶子只换盒 / 就地推进盒
            // 不跑 build。LiveTextTest 钉住"值变零重建"，加计数会误判成走了通用 build 路径。
            $this->syncBox();

            return;
        }

        $state->noteRebuilt();     // 收敛循环的"有没有重建"判据（settle() 用前后差）
        // 标记 + 采集 + 订阅由 State 自己配对：只包 build() 不包 updateChildren()
        // —— 子节点有自己的 State。
        $built = $state->runBuild($this->context);

        $this->updateChildren([$built]);
    }

    #[\Override]
    protected function onMount(bool $activate): void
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
