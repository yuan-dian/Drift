<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\Alignment;
use Drift\Geometry\AlignmentDirectional;
use Drift\Layout\LayoutTolerance;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderStack;
use Drift\Layout\StackFit;

/**
 * 层叠容器（arch-v2 `04` §4，W6 L4-4）：**后加的子压在上面**。
 *
 * ```php
 * Stack::make()
 *     ->alignment(Alignment::topRight())
 *     ->fit(StackFit::Loose)
 *     ->children([$content, $badge->positioned(right: 8.0, top: 8.0)]);
 * ```
 *
 * ## 定位（`A4`）
 *
 * 子控件上 `->positioned(left:, top:, right:, bottom:)` 声明它相对**本盒**的位置：
 * 声明**一条边** ⇒ 贴那边；声明**两条对边** ⇒ 那一轴被**拉伸**；没声明的轴按
 * `alignment()`。细节与三条契约见 `RenderStack::layoutPositioned()` 与
 * `tests/Unit/Layout/StackPositionedTest.php`。
 *
 * ★ **对齐只认 `alignment()`**：`->alignContent()` 是单子控件的"内容在盒内对齐"，
 *   在本类里它只在"盒比内容大"时把整块内容平移一次，不改子之间的摆放 —— 写了
 *   十次有九次看不出变化。走错了会留一条诊断（`stack-align-content`）。
 *
 * ★ **定位子不撑大本盒** ⇒ 只有定位子的 `Stack` 尺寸是 0 ⇒ 那种写法要自己套
 *   `SizedBox`。这是设计决定（解开"套尺寸 ↔ 摆位置"的循环依赖），不是缺陷。
 *
 * ★ **结构节点，不是 `BoxWidget`**：它有布局职责，样式（背景 / 圆角 / 内距）由
 *   `Widget` 基类的修饰字段提供 —— W5 之后修饰是**字段**，任何控件都有。
 *
 * ★ **没有 `zIndex`**：绘制顺序 = `children` 顺序。要改层叠就改顺序。
 *   两套顺序必然打架，且"同 z 值时谁在上"需要稳定排序规则，规则一复杂就没人记得住。
 *
 * ★ **没有 `overflow()`**（`04` §4.2 的裁决）：本盒尺寸就是子的最大尺寸 ⇒ 不会超；
 *   而 `Overflow::Clip` 今天不真裁（`src/Rendering/` 没有裁剪 API）。加一个不生效的
 *   必填参数是假保障。真裁剪归 `Modifier::clip`（未排期）。
 *
 * @api
 */
final class Stack extends MultiChildRenderObjectWidget
{
    /** @var list<Widget> */
    private array $children = [];
    private Alignment|AlignmentDirectional|null $align = null;   // null = TopLeft（RenderStack 的默认）
    private StackFit $fit = StackFit::Loose;

    /** @param list<Widget> $children 顺序即层叠序（后面的压在上面） */
    public static function make(array $children = []): self
    {
        return (new self())->children($children);
    }

    /** @param list<Widget> $children 顺序即层叠序（后面的压在上面） */
    public function children(array $children): static
    {
        $this->mutate();
        $this->children = $children;

        return $this;
    }

    public function alignment(Alignment|AlignmentDirectional $value): static
    {
        $this->mutate();
        $this->align = $value;

        return $this;
    }

    public function fit(StackFit $value): static
    {
        $this->mutate();
        $this->fit = $value;

        return $this;
    }

    /**
     * 走错对齐路的留痕（见类注释）。两个建盒入口都要过：`createRenderObject` 只在
     * "盒不复用"时调，`updateRenderObject` 才是"先 alignment 再 alignContent"的路径。
     */
    private function noteContentAlign(): void
    {
        if ($this->mods()->alignment() !== null) {
            LayoutTolerance::noted(
                'stack-align-content',
                'Stack 的对齐用 alignment()：alignContent() 是单子控件的"内容在盒内对齐"，'
                    . '在本类里它只平移整块内容、不改子之间的摆放，多数场景看不出变化。',
            );
        }
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        $this->noteContentAlign();

        $align = $this->align instanceof AlignmentDirectional
            ? $this->align->resolve($context->textDirection())
            : $this->align;

        return new RenderStack($align, $this->fit);
    }

    /**
     * 对齐 / 撑满策略全同 ⇒ 复用盒（子列表增删由 `adoptBoxes()` 单独标脏）。
     *
     * `$this->align` 的 `null` 是"默认 TopLeft"哨兵，交给盒解析后比。
     */
    #[\Override]
    public function updateRenderObject(RenderBox $box, BuildContext $context): bool
    {
        $this->noteContentAlign();

        if (!$box instanceof RenderStack) {
            return false;
        }

        $align = $this->align instanceof AlignmentDirectional
            ? $this->align->resolve($context->textDirection())
            : $this->align;

        return $box->matchesConfiguration($align, $this->fit);
    }

    /** @return list<Widget> */
    public function buildChildren(BuildContext $context): array
    {
        return $this->children;
    }
}