<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Rendering\Color;
use Drift\Text\FontSlant;
use Drift\Text\FontWeight;
use Drift\Text\FontWidth;
use Drift\Text\TextAlign;
use Drift\Text\TextRole;
use Drift\Text\TextStyle;
use Drift\Widget\TextStyleSpec;

/**
 * 逐轴矩阵（`TextStyleSpec::applyTo()`）：声明叠到一份基线上，**只落设过的轴**。
 *
 * ★ 纯函数、不吃主题 ⇒ 一张表判完，不建 `BuildContext`。主题相关的两步（基线取
 *   `style()` 还是角色样式、`tone` 解析成什么色）在 `TextStyleResolution` 里，由
 *   `TextColorTest` 从控件层判。
 * ★ 判据四组：没设 ⇒ 原样；显式 `0` / `false` ≠ 没设；显式值盖基线；基线自带的
 *   行数 / 省略号不被动（P1-1 的矩阵侧）。
 */
final class TextStyleSpecTest extends SmokeTestCase
{
    /** 一份"角色样式"的等价物：有字号、有颜色、不限行、不省略 */
    private static function base(): TextStyle
    {
        return TextStyle::of(14.0)->withArgb(0xFF1F2328)->withMaxLines(0)->withEllipsize(false);
    }

    public function testUnsetAxesLeaveTheBaseAlone(): void
    {
        $base = self::base();

        check('空声明 ⇒ 原样返回（同一实例，`RenderText` 的身份短路靠它）', TextStyleSpec::blank()->applyTo($base) === $base);
        check(
            '只声明了 role ⇒ 也不动样式（role 是查表输入，不是轴）',
            TextStyleSpec::blank()->withRole(TextRole::Title)->applyTo($base) === $base
        );

        $this->flushChecks();
    }

    public function testExplicitZeroAndFalseAreNotUnset(): void
    {
        $capped = self::base()->withMaxLines(3)->withEllipsize(true);

        check(
            '没设 ⇒ 基线里的 3 / true 留着',
            TextStyleSpec::blank()->applyTo($capped) === $capped
        );
        check(
            'maxLines(0) 是显式「不限行」（0 ≠ 没设）',
            TextStyleSpec::blank()->withMaxLines(0)->applyTo($capped)->maxLines === 0
        );
        check(
            'ellipsize(false) 是显式关闭',
            TextStyleSpec::blank()->withEllipsize(false)->applyTo($capped)->ellipsize === false
        );

        $this->flushChecks();
    }

    public function testAxesOverrideTheBase(): void
    {
        $style = TextStyleSpec::blank()->withSize(20.0)->withBold(false)->applyTo(self::base());
        check('size() 盖过基线字号', $style->size === 20.0);
        check('bold(false) 盖过基线字重', $style->weight === FontWeight::Regular);
        check(
            'bold() 盖成粗体',
            TextStyleSpec::blank()->withBold(true)->applyTo(self::base()->withWeight(FontWeight::Light))->weight === FontWeight::Bold
        );

        $hard = Color::fromHex('#123456');
        check(
            'color() 落成硬色（不查主题）',
            TextStyleSpec::blank()->withColor($hard)->applyTo(self::base())->argb === $hard->toArgb()
        );

        check(
            'align() 盖过基线对齐',
            TextStyleSpec::blank()->withAlign(TextAlign::End)->applyTo(self::base()->withAlign(TextAlign::Start))->align === TextAlign::End
        );

        $this->flushChecks();
    }

    public function testAlignAxisLeavesUnsetBaseAlone(): void
    {
        $base = self::base()->withAlign(TextAlign::Center);

        check('没设 align ⇒ 基线对齐不动', TextStyleSpec::blank()->applyTo($base)->align === TextAlign::Center);

        $this->flushChecks();
    }

    /**
     * P1-1 的矩阵侧：`style()` 里带的行数 / 省略号不该被"没设的轴"盖掉。
     *
     * ★ 端到端那条（`Text::make()->style(...)` → 渲染盒的样式）在 `TextTest` 里，
     *   因为"基线取谁"由 `TextStyleResolution` 决定。
     */
    public function testFontAxesOverrideTheBase(): void
    {
        $style = TextStyleSpec::blank()
            ->withWeight(FontWeight::Light)
            ->withSlant(FontSlant::Italic)
            ->withWidth(FontWidth::Condensed)
            ->withFeatures(['tnum' => true])
            ->withVariations(['wght' => 650.0])
            ->applyTo(self::base());

        check('weight() 盖过基线字重', $style->weight === FontWeight::Light);
        check('slant() 盖过基线倾斜', $style->slant === FontSlant::Italic);
        check('width() 落到 TextStyle::width', $style->width === FontWidth::Condensed);
        check('features() 落到 TextStyle::features', $style->features === ['tnum' => true]);
        check('variations() 落到 TextStyle::variations', $style->variations === ['wght' => 650.0]);
        check(
            'bold 与 weight 同给时 weight 赢',
            TextStyleSpec::blank()->withBold(true)->withWeight(FontWeight::Light)->applyTo(self::base())->weight === FontWeight::Light
        );

        $this->flushChecks();
    }

    public function testBaseLayoutAxesSurvive(): void
    {
        $out = TextStyleSpec::blank()->applyTo(TextStyle::of(30.0)->withMaxLines(3)->withEllipsize(true));

        check('基线自带 maxLines ⇒ 不被盖成 0', $out->maxLines === 3, (string) $out->maxLines);
        check('基线自带 ellipsize ⇒ 不被盖成 false', $out->ellipsize === true);

        $this->flushChecks();
    }
}
