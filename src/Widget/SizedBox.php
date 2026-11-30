<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Layout\RenderBox;
use Drift\Layout\RenderProxy;

/**
 * 空盒：没有内容、可以定尺寸、可以接装饰。
 *
 * ```php
 * // 两个块之间留 12px 空隙（`Spacer` 是 flex，这个是绝对值）
 * SizedBox::make()->width(12.0);
 *
 * // 定尺寸的空色块
 * SizedBox::make()->size(160.0, 64.0)->background($color)->radius(4.0);
 *
 * // 这一帧不显示
 * SizedBox::zero();
 * ```
 *
 * ## ★ 给一个**有孩子**的组件定尺寸，不要用它
 *
 * `size()` / `width()` / `height()` 都继承自 `WidgetModifiers`，**任何 Widget 都能调**：
 *
 * ```php
 * $sidebar->width(200.0);      // 对，直接设
 * $row->height($h);
 * ```
 *
 * 写成 `SizedBox::make($sidebar)->width(200.0)` 多一层 Element、多一行代码，
 * 而夹取规则走的是同一个 `Modifier::tighten()`，**布局结果一模一样**。
 * 本类只在"没有孩子、但需要一个有尺寸的东西"时才必要。
 *
 * ★ **为什么它不能由 `Padding` 顶替**：`Padding` 只能**加**内边距（尺寸 = 内容 + insets），
 *   永远**不能小于内容**。`Row` 里想让侧栏固定 200 而内容只有 148，`Padding` 只会
 *   变成 148 + 2×padding，是"内容驱动"的另一种写法，不是定尺寸。
 *
 * ★ **`null` = 该轴透传**（不是哨兵）：只调 `->width()` 就是"只定宽、高随内容"。
 *   两个轴各自独立，这跟 §15.2 要禁的"拿 null 当缺省值"是两回事 —— 这里
 *   "不定这一轴"本身就是一个合法且常用的语义。
 *
 * ★ **父约束更紧时听父的**（`tight(100)` 里塞 `width(200)` 得到 100，不报错）——
 *   约束是父给的，子无权突破（§13.1 C2）。
 *
 * ## W5：`width` / `height` 不再住这里
 *
 * 它们继承自 `Widget`，写进 `mods`；夹取规则搬进 `Modifier::tighten()`（与原来
 * `RenderSizedBox` 的逐轴夹取**逐行同构**，含"父更紧 ⇒ 听父的"）。于是本类只剩
 * 便利方法 `size()` 与"壳"的职责：`createRenderObject()` 给纯转发盒 `RenderProxy`。
 *
 * ## 仍保留 `make($kid)` 的唯一理由
 *
 * `LayoutBuilderState` 需要一个**独立的约束落点**：拿它当壳，让
 * `effectiveBox()->constraints()` 读到的不是子树内部某层盒的约束。那种场景
 * 不涉及尺寸，也换不成 `$kid->width()`，所以这个重载留着。
 *
 * @api
 */
final class SizedBox extends NullableChildRenderObjectWidget
{
    public static function make(?Widget $kid = null): self
    {
        $self = new self();
        if ($kid !== null) {
            $self->kid = $kid;
        }

        return $self;
    }

    /**
     * 零尺寸 —— "这一块这一帧不存在"。
     *
     * ★ `build()` 必须返回 Widget，条件渲染没有 `null` 可交；而空 `Text` 会在
     *   `Column` 里占一行高度。这是表达"不显示"的唯一写法，给它一个自解释的名字。
     * ★ **不能叫 `shrink()`**：那个名字在 `WidgetModifiers` 里是 flex 收缩权重
     *   （`shrink(int $weight)`），含义完全不同。
     */
    public static function zero(): self
    {
        return self::make()->size(0.0, 0.0);
    }

    /** 两轴一起定（等价于 `->width($w)->height($h)`，只是少一次 mutate） */
    public function size(float $width, float $height): static
    {
        return $this->boxSize($width, $height);
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderProxy();
    }
}
