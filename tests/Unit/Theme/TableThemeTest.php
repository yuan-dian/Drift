<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Theme;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Theme\TableTheme;
use Drift\Theme\ThemeData;

/**
 * 表格配色的收口：默认从主题推导、可按项覆盖、身份稳定。
 *
 * ★ 身份稳定这条不是性能测试 —— `AppScope::enter()` 用 `!=` 判"多窗口主题是否一致"，
 *   `fallback()` 每次 new 的话，两个窗口的主题会因为"缓存冷热不同"判不等，
 *   报一条假的主题不一致。
 */
final class TableThemeTest extends SmokeTestCase
{
    public function testAbsentExtensionFallsBackToTokens(): void
    {
        $theme = ThemeData::light();
        $table = $theme->tableTheme();

        check(
            '表格主题 · 未挂扩展时选中底 = Accent 压 36/255',
            $table->selectedFill($theme)->equals(ColorToken::Accent->lightValue()->withAlpha(36)),
            'selected',
        );
        check(
            '表格主题 · 未挂扩展时悬停 / 斑马 / 排序箭头 / 分割线各取对应 token',
            $table->hoverFill($theme)->equals(ColorToken::Hover->lightValue())
                && $table->stripedFill($theme)->equals(ColorToken::Pane->lightValue())
                && $table->sortArrow($theme)->equals(ColorToken::Accent->lightValue())
                && $table->divider($theme)->equals(ColorToken::Border->lightValue())
                && $table->activeDivider($theme)->equals(ColorToken::Accent->lightValue()),
            'others',
        );

        $this->flushChecks();
    }

    /** 深色主题下默认值必须跟着换 —— 否则"控件读主题"只是形式。 */
    public function testDefaultsFollowDarkTheme(): void
    {
        $theme = ThemeData::dark();
        $table = $theme->tableTheme();

        check(
            '表格主题 · 深色主题的默认悬停 / 斑马取自深色 token',
            $table->hoverFill($theme)->equals(ColorToken::Hover->darkValue())
                && $table->stripedFill($theme)->equals(ColorToken::Pane->darkValue()),
            'dark',
        );

        $this->flushChecks();
    }

    /** 只覆盖一项：其余仍走默认，不是"整对象替换"（那会让改一个字要重写全部）。 */
    public function testPartialOverrideKeepsOtherDefaults(): void
    {
        $custom = Color::fromRgb(1, 2, 3);
        $theme = ThemeData::light()->withExtension(new TableTheme(selectedFill: $custom));
        $table = $theme->tableTheme();

        check(
            '表格主题 · 只覆盖选中底时，悬停与分割线仍取主题默认',
            $table->selectedFill($theme)->equals($custom)
                && $table->hoverFill($theme)->equals(ColorToken::Hover->lightValue())
                && $table->divider($theme)->equals(ColorToken::Border->lightValue()),
            'partial',
        );

        $this->flushChecks();
    }

    public function testExtensionIsReachableByClassKey(): void
    {
        $theme = ThemeData::light()->withExtension(new TableTheme(sortArrow: Color::fromRgb(7, 7, 7)));

        check(
            '表格主题 · withExtension 后用类名取回同一实例（key 是编译期常量，拼错不会静默拿到 null）',
            $theme->tableTheme()->sortArrow($theme)->equals(Color::fromRgb(7, 7, 7)),
            'reachable',
        );

        $this->flushChecks();
    }

    public function testFallbackInstanceIsShared(): void
    {
        $a = TableTheme::fallback();
        $b = TableTheme::fallback();

        check(
            '表格主题 · 未挂扩展时共用同一实例（每行取一次底色，每次 new 就是每行一次分配）',
            $a === $b,
            'identity',
        );
        check(
            '表格主题 · 两个不同主题在同样未挂扩展时拿到同一 fallback',
            ThemeData::light()->tableTheme() === ThemeData::dark()->tableTheme(),
            'cross-theme',
        );

        $this->flushChecks();
    }

    /** 挂了扩展的主题仍是值对象：同配置相等，`AppScope::enter()` 的 `!=` 判据才成立。 */
    public function testThemeWithExtensionStaysComparable(): void
    {
        $config = static fn (): ThemeData => ThemeData::light()
            ->withExtension(new TableTheme(selectedFill: Color::fromRgb(9, 9, 9)));

        check(
            '表格主题 · 同配置的两个主题相等（AppScope 靠 != 判多窗口一致性）',
            $config() == $config(),
            'value-semantics',
        );
        check(
            '表格主题 · 配置不同则不相等',
            $config() != ThemeData::light()->withExtension(new TableTheme(selectedFill: Color::fromRgb(8, 8, 8))),
            'differs',
        );

        $this->flushChecks();
    }

    /** 叠加档与遮罩：两套主题同值，遮罩在高对比度下更重。 */
    public function testOverlayAndScrimTokens(): void
    {
        $overlay = ColorToken::OverlayHover->lightValue();

        check(
            '色 token · OverlayHover / OverlayPressed 是半透明白，且按下比悬停更重',
            $overlay->equals(Color::fromRgba(255, 255, 255, 40))
                && ColorToken::OverlayPressed->lightValue()->equals(Color::fromRgba(255, 255, 255, 70)),
            'overlay',
        );
        check(
            '色 token · 叠加档两套主题同值（提亮量相对底色，底色本身已随主题变）',
            ColorToken::OverlayHover->lightValue()->equals(ColorToken::OverlayHover->darkValue())
                && ColorToken::OverlayPressed->lightValue()->equals(ColorToken::OverlayPressed->darkValue()),
            'overlay-parity',
        );
        check(
            '色 token · Scrim 是半透明黑，高对比度下更重（HC 背景纯色，90 压不住）',
            ColorToken::Scrim->lightValue()->equals(Color::fromRgba(0, 0, 0, 90))
                && ColorToken::Scrim->highContrastValue() !== null,
            'scrim',
        );
        check(
            '色 token · 叠加档没有高对比形态（与 Hover / Pressed 同判据：没有就说没有）',
            ColorToken::OverlayHover->highContrastValue() === null
                && ColorToken::OverlayPressed->highContrastValue() === null,
            'overlay-hc',
        );

        $this->flushChecks();
    }
}
