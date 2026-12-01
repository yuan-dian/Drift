<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Layout\RenderAnimatedProxy;
use Drift\Layout\RenderBox;

/**
 * **隐式动画的盒修饰**：只写目标值，修饰变了它自己滑过去。
 *
 * ```php
 * // 悬停时留白 8 → 12、圆角 6 → 10、底色淡入强调色
 * AnimatedBox::make($content)
 *     ->paddingAll($hovered ? 12.0 : 8.0)
 *     ->radius($hovered ? 10.0 : 6.0)
 *     ->background($hovered ? $accent : $idle)
 * ```
 *
 * ## 为什么是**一个**控件，而不是 `AnimatedPadding` / `AnimatedColor` / …
 *
 * Flutter 每个属性一个 `Animated*`，因为它的样式是**各控件的构造参数**
 * （`Container(padding:)` / `Container(color:)`）—— 属性散在 N 个类的构造签名里，
 * 只能逐个补间。Drift 的样式是**值对象**（`Modifier` 一次性递到盒上），
 * 所以补间只需要一个入口：`Modifier::lerp()`。加一个修饰就自动能动画，不必加控件。
 *
 * ## 三条语义
 *
 * - **首次挂载不播**：初值就是目标值。要淡入就让子先以旧值挂载、再改 ——
 *   隐式动画的语义是"追目标"，不是"入场效果"。
 * - **中途改目标不跳**：从**当前值**起一条新斜坡，不是从上一个目标起。
 * - **意图字段立刻生效**：`disabled` / `clip` / 弹性份额不插值（让禁用态慢慢生效
 *   是错的行为，不是少的动画）。尺寸的 `NAN`（未设）也直接取目标 —— "自然尺寸"
 *   没有数值可插。
 *
 * ★ 要动画的修饰写在**本控件**上；孩子自己的同类修饰是**叠加**（它有自己的盒），
 *   不是替换 —— 与 `Opacity` 嵌套同一条规则。
 * ★ 逐帧只改盒的修饰（`setMods()`），**不重建、不重排**（只有几何字段真的变了
 *   才重排，判定在 `Modifier::diff()`）。
 *
 * @api
 */
final class AnimatedBox extends SingleChildRenderObjectWidget
{
    private function __construct(Widget $kid)
    {
        parent::__construct($kid);
    }

    public static function make(Widget $kid): self
    {
        return new self($kid);
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderAnimatedProxy();
    }
}
