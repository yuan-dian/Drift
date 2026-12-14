<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\Axis;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderSplitView;

/**
 * 可拖动分隔的两栏（侧栏 | 内容 / 列表 | 详情）。
 *
 * ```php
 * SplitView::make($this->sidebar(), $this->content())
 *     ->minFirst(180.0)
 *     ->minSecond(320.0)
 *     ->fraction($this->store->sidebar())
 *     ->onChanged(fn (float $f) => $this->store->setSidebar($f))
 * ```
 *
 * ★ **为什么只有两栏**：N 栏 = N-1 个分隔条 + N-1 份分配，拖第 k 个条要改相邻
 *   两子的份额。表达它要么上 flex 权重数组（int ⇒ 拖动跳格），要么"比例归一"
 *   （累积误差）。两栏覆盖绝大多数场景，多栏由**嵌套**表达 ——
 *   `SplitView::make($nav, SplitView::make($list, $detail))`，VS Code / IntelliJ
 *   的面板树本来就是嵌套的。
 * ★ **fraction 是比例不是像素**：窗口缩放时两侧按比例跟随，应用不必在 resize
 *   时重算。像素下限由 `minFirst` / `minSecond` 兜 —— 窗口太小时比例让位于下限。
 * ★ **受控**：`fraction()` 是唯一来源，拖动只 `onChanged(新值)`，与 `Slider` 同
 *   范式。拖动期的跟手由渲染盒的临时值（`$dragFraction`）保证，松手交回受控值
 *   —— 所以**应用必须写回**，不写回就是"拖得动、松手回弹"。
 * ★ 没给 `onChanged` 时分隔条**不可拖**（不亮光标、不接指针）：光标是"这里能拖"
 *   的承诺，空许比不能拖更像 bug。固定分栏用 `Dock` / `Flex`，别用本控件。
 * ★ `padding()` **有效**（`RenderBox` 基类接管：`performLayout()` 拿到的是内容盒
 *   约束，`setOffset()` 也在内容盒原点）。但它会把分隔条一起内缩 —— 要线贯通
 *   整个高度，两侧留白在各自内部声明，别用父级 padding。
 *
 * @api
 */
final class SplitView extends MultiChildRenderObjectWidget
{
    private Widget $first;
    private Widget $second;
    private Axis $axis = Axis::Horizontal;
    private float $fraction = 0.3;
    private float $minFirst = 0.0;
    private float $minSecond = 0.0;
    private float $dividerWidth = 6.0;
    private ?\Closure $onChanged = null;

    /**
     * 自己的盒（拖动回调要 `nudge()` 它）。
     *
     * ★ 描述 → 渲染态是单向的，盒不会反过来持 Widget；两者同生共死（盒由本
     *   Widget 的 Element 造，Widget 被丢弃时盒一起走）。
     * ★ **同一个 `SplitView` 实例不要挂到两处**：`createRenderObject()` 每次覆盖
     *   本字段，挂两处时后一个会把前一个的引用顶掉，拖动就操作到别人的盒上。
     *   `buildChildren()` 只拿得到 `BuildContext`（不持 Element），所以没有"从 Element
     *   反查盒"的第二条路 —— 这是零 State 的代价，换的是拖动期不重建任何 Widget。
     * ★ 类型写 `RenderBox` 而不是 `RenderSplitView`：`updateRenderObject()` 的形参
     *   静态类型是 `RenderBox`，赋给窄类型属性是 **AOT 编译期**硬错误（不是运行时才炸），
     *   且 `instanceof` 收窄只对**局部变量**生效、对属性赋值不生效。用时判。
     */
    private ?RenderBox $box = null;

    private function __construct(Widget $first, Widget $second)
    {
        $this->first = $first;
        $this->second = $second;

        parent::__construct();
    }

    /** 第一块（左 / 上）与第二块（右 / 下）—— 第二块吃剩余空间 */
    public static function make(Widget $first, Widget $second): self
    {
        return new self($first, $second);
    }

    /** 分栏方向：`Horizontal`（左右，默认）/ `Vertical`（上下） */
    public function axis(Axis $value): static
    {
        $this->mutate();
        $this->axis = $value;

        return $this;
    }

    /** 第一块占可用空间的比例（0..1），默认 0.3 */
    public function fraction(float $value): static
    {
        $this->mutate();
        $this->fraction = $value < 0.0 ? 0.0 : ($value > 1.0 ? 1.0 : $value);

        return $this;
    }

    /** 第一块的最小像素（窗口太小时比例让位于它） */
    public function minFirst(float $value): static
    {
        $this->mutate();
        $this->minFirst = $value > 0.0 ? $value : 0.0;

        return $this;
    }

    /** 第二块的最小像素 */
    public function minSecond(float $value): static
    {
        $this->mutate();
        $this->minSecond = $value > 0.0 ? $value : 0.0;

        return $this;
    }

    /** 分隔条可拖区厚度（像素，默认 6） */
    public function dividerWidth(float $value): static
    {
        $this->mutate();
        $this->dividerWidth = $value > 2.0 ? $value : 2.0;

        return $this;
    }

    /**
     * 拖动中回调新比例（每次位移一次）。
     *
     * @param callable(float): void $handler
     */
    public function onChanged(callable $handler): static
    {
        $this->mutate();
        $this->onChanged = \Closure::fromCallable($handler);

        return $this;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        $box = new RenderSplitView(
            $this->axis === Axis::Vertical,
            $this->dividerWidth,
            $this->minFirst,
            $this->minSecond,
            $this->fraction,
        );
        $this->box = $box;

        return $box;
    }

    /**
     * 配置全同 ⇒ 复用盒，顺手把比例写进去；配置变了交回框架造新盒。
     *
     * ★ **比例不在 `matchesConfiguration` 里**：它是值不是配置。判了它，拖动期
     *   每帧都会造新盒，`ownsPress` 建立的指针捕获留在旧盒上 ⇒ 拖一下就停。
     * ★ `instanceof` 而不是 `get_class` 判等：本盒是 `final`，两者等价，但
     *   `instanceof` 能把形参的静态类型收窄成 `RenderSplitView` —— AOT 下把
     *   `RenderBox` 赋给 `?RenderSplitView` 属性是硬错误（不是运行时才炸）。
     */
    #[\Override]
    public function updateRenderObject(RenderBox $box, BuildContext $context): bool
    {
        if (!$box instanceof RenderSplitView) {
            return false;
        }

        $same = $box->matchesConfiguration(
            $this->axis === Axis::Vertical,
            $this->dividerWidth,
            $this->minFirst,
            $this->minSecond,
        );

        if ($same) {
            $box->setFraction($this->fraction);
            $this->box = $box;
        }

        return $same;
    }

    /** @return list<Widget> */
    public function buildChildren(BuildContext $context): array
    {
        $horizontal = $this->axis !== Axis::Vertical;

        $handle = SplitHandle::make($horizontal ? Axis::Horizontal : Axis::Vertical)
            ->thickness($this->dividerWidth);

        // 没人接新比例 ⇒ 不接拖动。让 `SplitHandle` 看到 `dragHandler() === null`
        //   自己关掉光标与指针（见 `SplitHandleState::wire()`），比"拖了再回弹"诚实。
        if ($this->onChanged !== null) {
            $handle->onDrag(function (float $delta): void {
                $this->nudge($delta);
            })->onDragEnd(function (): void {
                $box = $this->box;
                if ($box instanceof RenderSplitView) {
                    $box->endDrag();
                }
            });
        }

        return [$this->first, $handle, $this->second];
    }

    /** 位移 ⇒ 盒重排 + 通知应用（没变化则不通知） */
    private function nudge(float $delta): void
    {
        $box = $this->box;
        if (!$box instanceof RenderSplitView) {
            return;
        }

        $next = $box->nudge($delta);
        if ($next === null) {
            return;
        }

        $handler = $this->onChanged;
        if ($handler !== null) {
            $handler($next);
        }
    }
}
