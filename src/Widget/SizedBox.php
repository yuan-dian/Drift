<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Layout\RenderBox;
use Drift\Layout\RenderProxy;

/**
 * 空盒：无内容、可定尺寸、可接装饰（`Spacer` 是 flex，这个是绝对值）。
 *
 * 给**有孩子**的组件定尺寸不要用本类：`->width()` / `->height()` / `->boxSize()`
 * 是所有 Widget 的通用修饰，套一层 SizedBox 只会多一个 Element，布局结果相同。
 * `Padding` 也替不了 —— 它只能把尺寸撑大，定不到比内容更小的固定值。
 *
 * 两轴独立，`null` = 该轴透传（不是"未设置"哨兵）；父约束更紧时听父的。
 * `make($kid)` 只在需要独立约束落点时保留（如 `LayoutBuilder`）。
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
     * 零尺寸 —— "这一帧不存在"。
     *
     * `build()` 必须返回 Widget，条件渲染没有 `null` 可交；空 `Text` 又会在 `Column`
     * 里占一行。不叫 `shrink()`：那是 `WidgetModifiers` 的 flex 收缩权重。
     */
    public static function zero(): self
    {
        return self::make()->size(0.0, 0.0);
    }

    /**
     * 两轴一起定（等价于 `->width($w)->height($h)`，只是少一次 mutate）。
     *
     * ★ 只服务"无 kid 占位"。有 kid 时别包本类：`SizedBox::make($kid)->size($w, $h)`
     *   与 `$kid->boxSize($w, $h)` 布局结果相同，后者少一个 Element（见类注释）。
     */
    public function size(float $width, float $height): static
    {
        return $this->boxSize($width, $height);
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderProxy();
    }
}
