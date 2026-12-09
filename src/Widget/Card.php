<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Layout\RenderBox;
use Drift\Layout\RenderProxy;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;

/**
 * 卡片：一个内容块 —— 主题默认的底 / 边 / 圆角 + 16 内距。
 *
 * 卡片是一个预设、一层盒（与 `SizedBox` / `Padding` 同一个 `RenderProxy`），样式不注入孩子：
 * 用户设的进继承的 `$mods`（声明），主题基线由 `themeBoxStyle()` 给。这样 `Modifier`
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
     * 主题基线：`Surface` 底 + `BorderWidth` 边 + 族内 2 圆角。
     *
     * ★ 边框宽度走 `MetricToken::BorderWidth`（与 AppBar 同口径）；圆角 2.0 是 **Card 族内
     *   默认值**：比通用 `Radius`（6）收敛，不接它 —— 接了就把 Card 与 Button 绑死。
     *   要全局改 Card 观感须另立组件主题（有真实消费者再开）。
     * ★ 用户声明**逐轴**盖上去：只 `->radius(12)` 就只改圆角，底与边照旧；`->radius(0)`
     *   是明确的直角（旧实现两态合并时它会被当成"没设"，静默回退成 2.0）。
     * ★ 阴影不在基线里：要"浮起来"得显式 `->shadow(BoxShadow::elevation(0.08))`。
     */
    #[\Override]
    protected function themeBoxStyle(BuildContext $context): ?BoxStyle
    {
        $theme = $context->theme();

        return BoxStyle::none()
            ->withBackground($theme->color(ColorToken::Surface))
            ->withBorder($theme->color(ColorToken::Border), $theme->metric(MetricToken::BorderWidth))
            ->withRadius(2.0);
    }
}
