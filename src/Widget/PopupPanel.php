<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Geometry\EdgeInsets;
use Drift\Geometry\EdgeInsetsDirectional;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderPopupPanel;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;

/**
 * 浮层面板。
 *
 * 只管形体（底 / 边框 / 投影 / 内边距 / 统一宽），"浮在哪儿"归 `Application`：
 * 它管生命周期与落位，控件只管形体。
 * ★ 默认底 / 边框 / 圆角取主题 token，应用想改就用通用修饰 `->background()` / `->border()` /
 *   `->radius()`。
 *
 * @api
 */
final class PopupPanel extends SingleChildRenderObjectWidget
{
    private EdgeInsets|EdgeInsetsDirectional $padding;

    private float $minWidth = 0.0;

    private float $shadowBlur = 6.0;

    /** 内容高度上限（`0` = 不限）；语义见 `maxHeight()` */
    private float $maxHeight = 0.0;

    public function __construct(Widget $content)
    {
        parent::__construct($content);
        $this->padding = EdgeInsets::all(4.0);
    }

    public static function make(Widget $content): self
    {
        return new self($content);
    }

    public function padding(EdgeInsets|EdgeInsetsDirectional $value): static
    {
        $this->mutate();
        $this->padding = $value;

        return $this;
    }

    /** 面板最小宽（菜单给个下限更好看；最终宽 = max(此值, 最宽子项)） */
    public function minWidth(float $value): static
    {
        $this->mutate();
        $this->minWidth = $value;

        return $this;
    }

    /**
     * 投影的模糊半径（**逻辑像素**；`0` = 不画投影）。
     *
     * ★ 与 `Elevation::Raised` 那些档位**不是同一把尺子**：档位是黑色浓度（0..1），
     *   本方法收像素。面板的盒内留白要按它算（`2×` 该值），浓度推不出留白 ——
     *   所以这里不收浓度，也不接受 `BoxShadow`（那需要从 blur + dy + spread 反推留白）。
     * ★ 留白由本值决定 ⇒ 落位夹紧用的是**面板矩形**，不是含留白的盒。
     */
    public function shadowBlur(float $px): static
    {
        $this->mutate();
        $this->shadowBlur = $px;

        return $this;
    }

    /**
     * 面板内容高度上限（逻辑像素；`0` = 不限）。
     *
     * ★ 超长才滚、够短贴着内容：判断在 `RenderPopupPanel` 里用实测做（先无界量自然高，
     *   超上限才重排），少选项面板不会凭空变成空白。
     * ★ 不设上限时，长列表被夹成整个客户区高、超出部分被 Clip ⇒ 第 N 项之后点不到，
     *   而落位夹紧只挪 x/y 不改高，救不了。
     * ★ `Modal` / `Snackbar` / `Tooltip` 不设 —— 内容由应用自己管。
     */
    public function maxHeight(float $value): static
    {
        $this->mutate();
        $this->maxHeight = $value;

        return $this;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        $padding = $this->padding instanceof EdgeInsetsDirectional
            ? $this->padding->resolve($context->textDirection())
            : $this->padding;

        return new RenderPopupPanel(
            $padding,
            $this->minWidth,
            $this->shadowBlur,
            $this->resolveBoxStyle($context) ?? BoxStyle::none(),
            $this->maxHeight,
        );
    }

    /**
     * 主题基线：`Surface` 底 + 1px `Border` + `Radius` 圆角；用户声明逐轴盖上去。
     *
     * ★ 圆角取 `MetricToken::Radius`（与按钮同一档）：浮层与按钮同族，主题调一处两边一起变；
     *   要直角写 `->radius(0)`（A177 之后表达得出）。
     * ★ 面板**不裁内容**（与 `Card` 同口径）：内容贴边内缩 ≥ `0.3×radius` 时角上不会露出来，
     *   当前消费者内距都 ≥ 4；全出血内容得自己内缩或 `->radius(0)`。
     */
    #[\Override]
    protected function themeBoxStyle(BuildContext $context): ?BoxStyle
    {
        return BoxStyle::none()
            ->withBackground($context->color(ColorToken::Surface))
            ->withBorder($context->color(ColorToken::Border), 1.0)
            ->withRadius($context->metric(MetricToken::Radius));
    }

    /** @internal 见 `RenderBoxWidget::paintsBoxChrome()`：`RenderPopupPanel` 自己画底与边 */
    public function paintsBoxChrome(): bool
    {
        return true;
    }
}
