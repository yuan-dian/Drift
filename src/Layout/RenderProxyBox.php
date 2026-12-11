<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Rendering\Canvas;

/**
 * 单子代理盒：`Padding` / `Card` / `Button` / `ScrollView` 的共同基座。
 *
 * ★ **默认布局是"孩子铺满内容盒"**（本类的 `performLayout()`）：内距 / 尺寸 / 居中 /
 *   flex 全是 `mods` 里的字段（W5「修饰是字段，不是节点」）⇒ 只施加修饰的代理盒
 *   不必再写布局，要别的策略才覆写（`RenderToggle` 让标签吃剩下的宽）。
 * ★ 这条契约原先在三个盒里各抄一份（`RenderProxy` / `RenderAnimatedProxy` /
 *   `RenderBackdropFilter`）—— 改一处漏两处的失效形态是"某个盒差几十像素"，无声。
 *
 * @api
 */
abstract class RenderProxyBox extends RenderBox
{
    protected ?RenderBox $child = null;

    public function setChild(RenderBox $child): void
    {
        $this->child = $child;
        $this->adoptChild($child);
    }

    /** 摘掉子（`null` 子槽的唯一入口：复用盒时必须清，否则旧子继续被布局与绘制） */
    public function clearChild(): void
    {
        $this->child = null;
    }

    /** @api 当前子盒；`null` = 没有子 */
    public function child(): ?RenderBox
    {
        return $this->child;
    }

    public function visitChildren(callable $visitor): void
    {
        if ($this->child !== null) {
            $visitor($this->child);
        }
    }

    public function childCount(): int
    {
        return $this->child === null ? 0 : 1;
    }

    public function childAt(int $index): ?RenderObject
    {
        return $index === 0 ? $this->child : null;
    }

    protected function contentIntrinsicWidth(float $height): float
    {
        return $this->child?->intrinsicWidth($height) ?? 0.0;
    }

    /**
     * 唯一的孩子铺满内容盒，本盒不加任何几何。
     *
     * ★ `setOffset(0.0, 0.0)` 必须显式写：契约要求"给子 `layout()` 并 `setOffset()`"，
     *   省略在新建盒那一路能过（字段初值就是 0），但**复用旧盒**时孩子可能还留着
     *   上一轮的位置 —— 那是"只有 resize 之后才错"的一类失败。写出来是一行。
     */
    protected function performLayout(BoxConstraints $constraints): Size
    {
        $child = $this->child;
        if ($child === null) {
            return $constraints->constrain(new Size(0.0, 0.0));
        }

        $child->layout($constraints);
        $child->setOffset(0.0, 0.0);

        $size = $child->size();
        if ($size === null) {
            // 不可能：`layout()` 返回前一定写了 `size`。留着是为了 AOT 能推成
            // `Size` 而不是 `?Size`（`constrain()` 收的是非空值）。
            return $constraints->constrain(new Size(0.0, 0.0));
        }

        return $constraints->constrain($size);
    }

    protected function contentIntrinsicHeight(float $width): float
    {
        return $this->child?->intrinsicHeight($width) ?? 0.0;
    }

    protected function paintContent(Canvas $canvas): void
    {
        if ($this->child === null) {
            return;
        }

        $this->paintChildAt($canvas, $this->child);
    }
}
