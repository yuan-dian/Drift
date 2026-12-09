<?php
declare(strict_types=1);

namespace Drift\Theme;

use Drift\Rendering\BoxStyle;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;

/**
 * 按钮的盒样式决策集中一处；字段 `null` = 按全局主题推导，应用只覆盖关心的项。
 *
 * ★ 每个变体一个字段而不是 `array<ButtonVariant, BoxStyle>`：`ButtonVariant` 住控件层，
 *   主题层不反向依赖控件层（与 `TableTheme` 同一条边界）。变体 → 字段的分派留在
 *   `Button::themeBoxStyle()`，那里本来就持有枚举。
 * ★ 只收 `BoxStyle`（基线），**不重复实现合并**：用户声明叠在基线之上只有
 *   `BoxSpec::resolve()` 一处。高度 / 内距不在这里 —— 它们是 `Modifier`
 *   的几何声明（`->height()`），再收一份就是第二套高度模型。
 *
 * @api
 */
final class ButtonTheme implements ThemeExtension
{
    use ThemeExtensionDefault;

    /**
     * @param ?BoxStyle $default 次级按钮：有底有边（Chrome + Border）
     * @param ?BoxStyle $primary 强调按钮：实心 Accent、无描边
     * @param ?BoxStyle $danger  危险按钮：实心 Danger、无描边
     * @param ?BoxStyle $flat    扁平：什么都不画，但仍占位、仍可点
     */
    public function __construct(
        private readonly ?BoxStyle $default = null,
        private readonly ?BoxStyle $primary = null,
        private readonly ?BoxStyle $danger = null,
        private readonly ?BoxStyle $flat = null,
    ) {
    }

    public function key(): string
    {
        return self::class;
    }

    /**
     * 次级按钮的盒样式。
     *
     * @api
     */
    public function defaultBox(ThemeData $theme): BoxStyle
    {
        return $this->default ?? new BoxStyle(
            $theme->color(ColorToken::Chrome),
            $theme->color(ColorToken::Border),
            $theme->metric(MetricToken::BorderWidth),
            $theme->metric(MetricToken::Radius),
        );
    }

    /**
     * 强调按钮的盒样式（实心、无描边 —— 描边压在同色底上看不见，只会多一次抗锯齿）。
     *
     * @api
     */
    public function primaryBox(ThemeData $theme): BoxStyle
    {
        return $this->primary ?? new BoxStyle(
            $theme->color(ColorToken::Accent),
            null,
            0.0,
            $theme->metric(MetricToken::Radius),
        );
    }

    /**
     * 危险按钮的盒样式。
     *
     * @api
     */
    public function dangerBox(ThemeData $theme): BoxStyle
    {
        return $this->danger ?? new BoxStyle(
            $theme->color(ColorToken::Danger),
            null,
            0.0,
            $theme->metric(MetricToken::Radius),
        );
    }

    /**
     * 扁平按钮：视觉无盒，行为仍是按钮。
     *
     * @api
     */
    public function flatBox(ThemeData $theme): BoxStyle
    {
        return $this->flat ?? BoxStyle::none();
    }

    private static ?self $fallback = null;

    /**
     * 未挂扩展时的实例。
     *
     * ★ 必须驻留：`themeBoxStyle()` 每次重建都取一次，每次 new 就是每个按钮每次重建
     *   一次分配；字段全 readonly，共享无副作用。
     *
     * @internal
     */
    public static function fallback(): self
    {
        return self::$fallback ??= new self();
    }
}
