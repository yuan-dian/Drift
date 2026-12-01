<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\Layout;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Layout\RenderBox;
use Drift\Rendering\Canvas;

/**
 * @internal 冒烟夹具：**主轴尺寸随交叉轴变化**的叶子盒（模拟 `aspect` 修饰）。
 *
 * 松交叉轴时按 `$natural` 排；交叉轴定死时按比例反推主轴 —— 正是
 * `BoxConstraints::applyAspect()` 的求解口径。用来证明 `Wrap` 的拉伸确实
 * 处理了"拉完之后行变宽"这条路径（不处理就是静默重叠）。
 */
final class CrossDrivenBox extends RenderBox
{
    public function __construct(
        private readonly Size $natural,
        private readonly float $ratio,
    ) {
    }

    protected function performLayout(BoxConstraints $constraints): Size
    {
        $tightCross = !\is_infinite($constraints->maxHeight)
            && $constraints->minHeight === $constraints->maxHeight;
        if (!$tightCross) {
            return $constraints->constrain($this->natural);
        }

        $height = $constraints->maxHeight;

        return $constraints->constrain(new Size($height * $this->ratio, $height));
    }

    protected function contentIntrinsicWidth(float $height): float
    {
        return $this->natural->width;
    }

    protected function contentIntrinsicHeight(float $width): float
    {
        return $this->natural->height;
    }

    public function visitChildren(callable $visitor): void
    {
    }

    protected function paintContent(Canvas $canvas): void
    {
    }
}
