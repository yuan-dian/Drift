<?php
declare(strict_types=1);

namespace Drift\Widget\Animation;

use Drift\Layout\RenderAnimatedProxy;
use Drift\Layout\RenderBox;
use Drift\Widget\BuildContext;
use Drift\Widget\SingleChildRenderObjectWidget;
use Drift\Widget\Widget;

/**
 * **隐式动画的盒修饰**：只写目标值，修饰变了它自己滑过去。
 *
 * ```php
 * // 悬停时留白 8 → 12、圆角 6 → 10，共用一条斜坡
 * AnimatedBox::make($content)
 *     ->paddingAll($hovered ? 12.0 : 8.0)
 *     ->radius($hovered ? 10.0 : 6.0)
 * ```
 *
 * ★ **一个控件覆盖全部修饰**：Flutter 每个属性一个 `Animated*`，因为它的样式是各控件
 *   的构造参数，只能逐个补间；这里的样式是**值对象**（`Modifier` 一次递到盒上）⇒
 *   补间只有一个入口 `Modifier::lerp()`，加一个修饰就自动能动画，不必加控件。
 * ★ 三条语义（首挂不播 / 中途改目标从当前值起 / 意图字段立刻生效）见
 *   `RenderAnimatedProxy` —— 机制住在盒里，不住 `State` 里（A114）。
 * ★ 要动画的修饰写在**本控件**上；孩子自己的同类修饰是**叠加**（它有自己的盒），
 *   与 `Opacity` 嵌套同一条规则。
 * ★ 逐帧只改盒的修饰，**不重建、不重排**：只有几何字段真的变了才重排
 *   （`Modifier::diff()` 判）。几何字段逐帧变 = 逐帧重排，别把大段文字放进来。
 *
 * @api
 */
final class AnimatedBox extends SingleChildRenderObjectWidget
{
    private function __construct(Widget $child)
    {
        parent::__construct($child);
    }

    public static function make(Widget $child): self
    {
        return new self($child);
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderAnimatedProxy();
    }
}
