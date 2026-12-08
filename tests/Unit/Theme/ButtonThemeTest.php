<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Theme;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Layout\RenderButton;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;
use Drift\Theme\ButtonTheme;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\ButtonVariant;

/**
 * 按钮盒样式归主题（R2）：变体 → 样式的**值**住 `ButtonTheme`，`Button` 只分派。
 *
 * 四级优先级各一条断言，改一级只有该级生效：
 *   显式修饰 > 主题表 > 变体内置 > 未挂扩展时的内置。
 *
 * ★ 判据在声明层：`createRenderObject()` 是纯函数（主题在 context 里），不推帧。
 */
final class ButtonThemeTest extends SmokeTestCase
{
    private const int GREEN = 0xFF1F883D;

    /** 未挂扩展 ⇒ 变体内置（token 推导），不是"什么都不画" */
    public function testBuiltinDerivesFromTokens(): void
    {
        $box = self::boxOf(Button::make('x')->variant(ButtonVariant::Default), smokeContext());
        $theme = smokeContext()->theme();

        check(
            'Button · 未挂扩展 ⇒ Default 取 Chrome 底 + Border 边 + 主题圆角',
            $box->background?->toArgb() === $theme->color(ColorToken::Chrome)->toArgb()
                && $box->borderColor?->toArgb() === $theme->color(ColorToken::Border)->toArgb()
                && $box->borderWidth === $theme->metric(MetricToken::BorderWidth)
                && $box->radius === $theme->metric(MetricToken::Radius),
        );

        $primary = self::boxOf(Button::make('x')->variant(ButtonVariant::Primary), smokeContext());
        check(
            'Button · Primary 是实心无描边（描边压在同色底上看不见，只多一次抗锯齿）',
            $primary->background?->toArgb() === $theme->color(ColorToken::Accent)->toArgb()
                && !$primary->hasBorder(),
        );

        $flat = self::boxOf(Button::make('x')->variant(ButtonVariant::Flat), smokeContext());
        check('Button · Flat 什么也不画（视觉无盒，行为仍是按钮）', $flat->isNone());

        $this->flushChecks();
    }

    /** 挂了扩展但没给这个变体 ⇒ 该变体仍走内置（不是"整张表被替换"） */
    public function testExtensionOnlyOverridesDeclaredVariant(): void
    {
        $theme = smokeContext()->theme()->withExtension(
            new ButtonTheme(primary: new BoxStyle(Color::fromArgb(self::GREEN))),
        );
        $ctx = self::contextWith($theme);

        $primary = self::boxOf(Button::make('x')->variant(ButtonVariant::Primary), $ctx);
        $default = self::boxOf(Button::make('x')->variant(ButtonVariant::Default), $ctx);

        check(
            'ButtonTheme · 只声明 primary ⇒ Primary 用注册的那份',
            $primary->background?->toArgb() === self::GREEN,
        );
        check(
            'ButtonTheme · 没声明 Default ⇒ Default 仍走内置（不是整表替换）',
            $default->background?->toArgb() === $theme->color(ColorToken::Chrome)->toArgb(),
        );

        $this->flushChecks();
    }

    /** 主题表是**整份**替换该变体：应用能改出"无描边"这种内置表给不出的形态 */
    public function testThemeTableReplacesTheVariantWholesale(): void
    {
        $registered = new BoxStyle(Color::fromArgb(self::GREEN), null, 0.0, 8.0);
        $theme = smokeContext()->theme()->withExtension(new ButtonTheme(default: $registered));
        $box = self::boxOf(Button::make('x'), self::contextWith($theme));

        check(
            'ButtonTheme · 注册的整份生效（含"去掉描边"—— 字段级合并表达不了这个）',
            $box->background?->toArgb() === self::GREEN && !$box->hasBorder() && $box->radius === 8.0,
        );
        check(
            'ButtonTheme · 不复制、不合并：返回的就是注册的那个实例',
            $box === $registered,
        );

        $this->flushChecks();
    }

    /** 显式修饰压过主题表，且是字段级：只设底色，描边仍来自主题表 */
    public function testExplicitModifierWinsOverThemeTable(): void
    {
        $registered = new BoxStyle(Color::fromArgb(self::GREEN), Color::fromArgb(0xFF884400), 2.0, 10.0);
        $theme = smokeContext()->theme()->withExtension(new ButtonTheme(default: $registered));
        $ctx = self::contextWith($theme);

        $blue = Color::fromArgb(0xFF0000FF);
        $box = self::boxOf(Button::make('x')->background($blue), $ctx);

        check(
            'Button · 显式 background() 压过主题表',
            $box->background?->toArgb() === $blue->toArgb(),
        );
        check(
            'Button · 没声明的维度仍取主题表（字段级合并，不是整份替换）',
            $box->borderColor?->toArgb() === 0xFF884400 && $box->borderWidth === 2.0 && $box->radius === 10.0,
        );

        $this->flushChecks();
    }

    private static function contextWith(\Drift\Theme\ThemeData $theme): BuildContext
    {
        $base = smokeContext();

        return new BuildContext(320.0, 240.0, $theme, $base->metrics());
    }

    private static function boxOf(Button $button, BuildContext $context): BoxStyle
    {
        $box = $button->createRenderObject($context);

        return $box instanceof RenderButton ? $box->boxStyle() : BoxStyle::none();
    }
}
