<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\Axis;
use Drift\Geometry\FlexAlign;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderWrap;

/**
 * 流式换行容器：放不下的子自动掉到下一行。
 *
 * ★ `Row` / `Grid` 一行放几个由应用决定，`Wrap` 量完才知道（贪心累加，装不下就断行）。
 *   子项数量运行时才知道且必须自动换行时只能用 `Wrap`（标签云 / 自适应工具栏）。
 *
 * ★ `alignment(Stretch)` ⇒ 每个子拉满**本行**行高（行高 = 该行最高子，拉伸前后
 *   不变 ⇒ 一步收敛，不是迭代）。已经等于行高的子不重排。
 *   `runAlignment(Stretch)` ⇒ 把盒子多出的高度按行均分。两者可同时给、互不覆盖。
 *
 * ★ 结构节点，不是 `BoxWidget`：样式由 `Widget` 基类的修饰字段提供。
 *
 * @api
 */
final class Wrap extends MultiChildRenderObjectWidget
{
    /** @var list<Widget> */
    private array $children = [];
    private Axis $direction = Axis::Horizontal;
    private float $spacing = 0.0;
    private float $runSpacing = 0.0;
    private FlexAlign $align = FlexAlign::Start;
    private FlexAlign $runAlign = FlexAlign::Start;

    /**
     * @param list<Widget> $children 顺序即分行序（贪心累加，装不下就断行）
     * @param float $spacing 同一行内相邻子项的间距
     */
    public static function make(array $children = [], float $spacing = 0.0): self
    {
        return (new self())->children($children)->spacing($spacing);
    }

    /** @param list<Widget> $children 顺序即分行序（贪心累加，装不下就断行） */
    public function children(array $children): static
    {
        $this->mutate();
        $this->children = $children;

        return $this;
    }

    /** `Horizontal` = 横向排、往下换行（默认）；`Vertical` = 竖着排、往右换列 */
    public function direction(Axis $value): static
    {
        $this->mutate();
        $this->direction = $value;

        return $this;
    }

    /** 同一行内相邻子项的间距 */
    public function spacing(float $value): static
    {
        $this->mutate();
        $this->spacing = $value;

        return $this;
    }

    /** 行与行之间的间距 */
    public function runSpacing(float $value): static
    {
        $this->mutate();
        $this->runSpacing = $value;

        return $this;
    }

    /** 行内子项在交叉轴上的对齐；`Stretch` ⇒ 拉满本行行高。 */
    public function alignment(FlexAlign $value): static
    {
        $this->mutate();
        $this->align = $value;

        return $this;
    }

    /**
     * 整块（所有行）在交叉轴上的分布（盒子比内容高时才有区别）。
     *
     * ★ `Stretch` = 把余量按行均分（CSS `align-content: stretch`）；没余量时退化为
     *   `Start`。与 `alignment(Stretch)` 是两件事：那个拉行内子，这个撑行高。
     */
    public function runAlignment(FlexAlign $value): static
    {
        $this->mutate();
        $this->runAlign = $value;

        return $this;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderWrap(
            $this->direction,
            $this->spacing,
            $this->runSpacing,
            $this->align,
            $this->runAlign,
            $context->textDirection(),
        );
    }

    /** 六元配置全同 ⇒ 复用盒（契约同 `Flex::updateRenderObject()`） */
    #[\Override]
    public function updateRenderObject(RenderBox $box, BuildContext $context): bool
    {
        if (!$box instanceof RenderWrap) {
            return false;
        }

        return $box->matchesConfiguration(
            $this->direction,
            $this->spacing,
            $this->runSpacing,
            $this->align,
            $this->runAlign,
            $context->textDirection(),
        );
    }

    /** @return list<Widget> */
    public function buildChildren(BuildContext $context): array
    {
        return $this->children;
    }
}
