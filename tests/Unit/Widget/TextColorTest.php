<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Layout\RenderRichText;
use Drift\Layout\RenderText;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Text\TextRole;
use Drift\Text\TextStyle;
use Drift\Theme\ThemeData;
use Drift\Widget\BuildContext;
use Drift\Widget\RichText;
use Drift\Widget\Span;
use Drift\Widget\Text;

/**
 * 颜色属于样式（R1）：主题角色、`tone()`、`color()`、显式 `style()` 全部落到
 * `TextStyle::argb` 一处，`Text` 不再有第二条换色路径。
 *
 * 判据三条：
 *   ① 角色色只有一份映射 —— `textStyle()` 与 `textColor()` 必须同源；
 *   ② `tone()` 跟随主题、`color()` 不跟随（硬色就是硬色）；
 *   ③ 同角色解析出**同一个实例** —— `RenderText` 的身份短路靠它，值相等不够。
 *
 * ★ 判据在声明层：`createRenderObject()` 是纯函数（主题 + 度量都在 context 里），
 *   不需要帧驱动。
 */
final class TextColorTest extends SmokeTestCase
{
    public function testRoleColorHasSingleSource(): void
    {
        $theme = ThemeData::light();
        $wrong = [];

        foreach (TextRole::cases() as $role) {
            $viaStyle = $theme->textStyle($role)->argb;
            $viaColor = $theme->textColor($role)->toArgb();
            if ($viaStyle !== $viaColor) {
                $wrong[] = \sprintf('%s（style=%08X / color=%08X）', $role->name, $viaStyle, $viaColor);
            }
        }

        check(
            'Text · 角色色只有一份映射（textStyle 与 textColor 同源，不会各说一套）',
            $wrong === [],
            \implode('；', $wrong),
        );

        $this->flushChecks();
    }

    public function testSameRoleResolvesToSameInstance(): void
    {
        $ctx = smokeContext();
        $body = $ctx->theme()->textStyle(TextRole::Body);

        check(
            'ThemeData · 同角色两次解析是同一个实例（否则每帧都造样式，身份短路失效）',
            $ctx->theme()->textStyle(TextRole::Body) === $body,
        );

        $textBox = Text::make('x')->body()->createRenderObject($ctx);
        $richBox = RichText::make([Span::make('x')])->body()->createRenderObject($ctx);

        check(
            'Text / RichText · 同角色解析出同一个实例（值相等不够：身份短路靠这个）',
            $textBox instanceof RenderText
                && $richBox instanceof RenderRichText
                && $textBox->style() === $body
                && $richBox->style() === $body,
        );

        $this->flushChecks();
    }

    public function testToneFollowsThemeButColorDoesNot(): void
    {
        $light = smokeContext();
        $dark = new BuildContext(320.0, 240.0, ThemeData::dark(), $light->metrics());

        $toneLight = self::argbOf(Text::make('x')->body()->tone(ColorToken::Accent)->createRenderObject($light));
        $toneDark = self::argbOf(Text::make('x')->body()->tone(ColorToken::Accent)->createRenderObject($dark));
        check(
            'Text · tone() 跟随主题（明暗两套色真的不同）',
            $toneLight !== $toneDark,
            \sprintf('%08X vs %08X', $toneLight, $toneDark),
        );

        $hard = Color::fromHex('#123456');
        $hardLight = self::argbOf(Text::make('x')->body()->color($hard)->createRenderObject($light));
        $hardDark = self::argbOf(Text::make('x')->body()->color($hard)->createRenderObject($dark));
        check(
            'Text · color() 不跟随主题（品牌色换肤后仍是那个色）',
            $hardLight === $hard->toArgb() && $hardDark === $hard->toArgb(),
            \sprintf('%08X / %08X', $hardLight, $hardDark),
        );

        check(
            'Text · tone() 落到主题表里的那个色（不是另算一遍）',
            $toneLight === ThemeData::light()->color(ColorToken::Accent)->toArgb(),
        );

        $this->flushChecks();
    }

    public function testExplicitStyleWithoutColorInheritsRoleColor(): void
    {
        $ctx = smokeContext();

        // 换字号不该把字变黑：显式样式没带色时继承角色色
        $styled = Text::make('x')->body()->style(TextStyle::of(40.0))->createRenderObject($ctx);
        check(
            'Text · style() 只换字号 ⇒ 颜色仍是角色的（不是黑）',
            self::argbOf($styled) === $ctx->theme()->textColor(TextRole::Body)->toArgb()
                && $styled instanceof RenderText && $styled->style()->size === 40.0,
        );

        // 样式自己带了色 ⇒ 尊重它，不覆盖
        $tinted = TextStyle::of(40.0)->withArgb(0xFF00FF00);
        $box = Text::make('x')->body()->style($tinted)->createRenderObject($ctx);
        check(
            'Text · style() 自带颜色 ⇒ 不被角色色覆盖',
            self::argbOf($box) === 0xFF00FF00,
        );

        $this->flushChecks();
    }

    private static function argbOf(mixed $box): int
    {
        return $box instanceof RenderText ? $box->style()->argb : -2;
    }
}
