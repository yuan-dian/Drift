<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Errors;
use Drift\Geometry\Axis;
use Drift\Layout\RenderScrollView;
use Drift\Widget\Traits\ScrollControllerHost;
use Drift\Widget\Traits\ScrollViewHost;

/**
 * `ScrollView` 的纯 UI 态：滚动偏移。
 *
 * ★ 偏移在 `State` 而不是 Store：它跨 build 存活、只影响这一棵子树；本容器
 *   不做虚拟化，承载它的 Element 不会被回收。
 *
 * ★ 唯一写入口是 `scrollBy()` ⇒ 夹取只有一处，不会出现两处各自夹、边界不一致。
 *
 * ★ `Scrollable` / `ScrollMetrics` 的读面在 `ScrollViewHost`，与 `LazyList` 共用；
 *   本类只留"这一种容器怎么写偏移"。
 *
 * @api
 */
final class ScrollViewState extends State implements Scrollable, ScrollMetrics
{
    use ScrollViewHost;

    use ScrollControllerHost;

    /**
     * 这根轴的滚动状态机（偏移 + 动画 + 淡出）。
     *
     * ★ 懒建只为不给"从没滚过的视口"多造对象；`ScrollLane` 内部也是懒的。
     *   没有"有没有滚过"这个额外状态，别再造一个。
     */
    private ?ScrollLane $lane = null;

    /** 外部句柄（`ScrollControllerHost` 只读写、不声明） */
    private ?ScrollController $boundController = null;

    /** 当前偏移（逻辑像素，≥ 0） */
    public function offset(): float
    {
        return $this->lane()->offset();
    }

    /** @internal 外部句柄进来时登记（挂载后调一次） */
    #[\Override]
    public function initState(): void
    {
        $this->bindScrollController();
    }

    /** @internal 卸载即解绑：句柄留着死 State 会滚到虚空的盒上 */
    #[\Override]
    public function dispose(): void
    {
        $this->unbindScrollController();
    }

    /** @internal 声明变了就换绑（换句柄 / 摘句柄都走这里） */
    #[\Override]
    public function didUpdateWidget(Widget $widget): void
    {
        parent::didUpdateWidget($widget);
        $this->bindScrollController();
    }

    /**
     * 滚动 Δ（逻辑像素；正 = 内容上移，即"往下看"）。
     *
     * ★ 入参是像素不是"格"：格→像素换算在 `Application::dispatchInput()` 完成。
     *
     * ★ 这里只夹下界 0，上界由 `RenderScrollView::appliedOffset()` 按本次布局的
     *   `maxScroll` 夹 —— 只有布局后才知道内容多长；内容变短时下一帧自动回弹。
     *
     * ★ 不调 `setState()`：偏移不改"有哪些子"，AOT 下重建整棵滚动内容占滚动帧大头。
     *   推给盒 + 标重排即可，Widget 树不动。
     *
     * ★ 夹取与回写盒夹过的值的契约在 `ScrollLane::move()`，本方法只找盒、交轴。
     */
    public function scrollBy(float $delta): void
    {
        // ★ 盒还没挂（首帧之前 / 盒被换掉）⇒ 只改字段：`build()` 会把值递下去。
        $box = $this->scrollBox();
        $axis = $this->mainAxis();

        $this->lane()->move(
            $delta,
            static function (float $value) use ($box, $axis): float {
                return $box === null ? $value : $box->setScrollOffset($axis, $value);
            },
        );

        // 唯一的写入口 ⇒ 句柄通知只挂这里（滑行动画帧也经此处落地）。
        $this->syncController();
    }

    public function build(BuildContext $ctx): Widget
    {
        return ScrollViewBox::make(
            $this->lane()->offset(),
            $this->view()->isVertical(),
            $this->view()->child(),
            null,
            0.0,
            $this->lane()->fade()->opacity(),
        );
    }

    protected function mainAxis(): Axis
    {
        return $this->view()->isVertical() ? Axis::Vertical : Axis::Horizontal;
    }

    protected function scrollBox(): ?RenderScrollView
    {
        $box = $this->element()?->effectiveBoxOf(RenderScrollView::class);

        return $box instanceof RenderScrollView ? $box : null;
    }

    protected function scrollController(): ?ScrollController
    {
        return $this->view()->controllerValue();
    }

    private function view(): ScrollView
    {
        $widget = $this->widget();
        if (!$widget instanceof ScrollView) {
            // 框架不变量：StatefulElement 按 get_class 配对，配错不可能发生
            Errors::report('ScrollViewState 只能配 ScrollView（框架内部不变量被破坏）');
        }

        return $widget;
    }
}
