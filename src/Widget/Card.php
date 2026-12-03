<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Layout\RenderBox;
use Drift\Layout\RenderProxy;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\ColorToken;

/**
 * 卡片：一个内容块 —— 主题默认的底 / 边 / 圆角 + 16 内距。
 *
 * 卡片是一个预设、一层盒（与 `SizedBox` / `Padding` 同一个 `RenderProxy`），样式不注入孩子：
 * 用户设的进继承的 `$mods`，没设的主题默认由 `defaultBoxStyle()` 补。这样 `Modifier`
 * 新增视觉维会零改动自动生效，也不会把卡片的底写成孩子的底。
 *
 * ★ 代价是多一层盒，换来正确的层次（卡片画自己的底、孩子画自己的）。默认内距 16 在
 *   构造器里落到 `$mods`，与 `Padding::make()->all(16)` 同一条路。
 *
 * @api
 */
final class Card extends NullableChildRenderObjectWidget
{
    public function __construct(?Widget $kid = null)
    {
        parent::__construct($kid);
        $this->paddingAll(16.0);
    }

    public static function make(?Widget $kid = null): self
    {
        return new self($kid);
    }

    public function kid(): ?Widget
    {
        return $this->kid;
    }

    /** 纯转发盒：尺寸与内容原点全由 `RenderBox::layout()` 的 ②⑤ 步按 `mods.padding` 施加 */
    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderProxy();
    }

    /**
     * 主题默认：`Surface` 底 + 1px `Border` + 2 圆角。
     *
     * ★ 只在用户一个盒样式字段都没设过时生效（判据 `BoxStyle::isBlank()`）；调了
     *   `background()` / `border()` / `radius()` 任何一个 ⇒ 整套默认让位。
     * ★ 阴影不在默认里：要"浮起来"得显式 `->shadow(BoxShadow::elevation(0.08))`。
     */
    #[\Override]
    public function defaultBoxStyle(BuildContext $context): ?BoxStyle
    {
        $theme = $context->theme();

        return BoxStyle::none()
            ->withBackground($theme->color(ColorToken::Surface))
            ->withBorder($theme->color(ColorToken::Border), 1.0)
            ->withRadius(2.0);
    }
}
