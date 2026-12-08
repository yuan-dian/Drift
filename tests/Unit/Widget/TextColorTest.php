<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Layout\RenderRichText;
use Drift\Layout\RenderText;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\State\Cell;
use Drift\Text\TextRole;
use Drift\Text\TextStyle;
use Drift\Theme\ThemeData;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\LiveText;
use Drift\Widget\ReactiveText;
use Drift\Widget\RichText;
use Drift\Widget\Span;
use Drift\Widget\Text;
use Drift\Widget\Widget;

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

        // 优先级：tone（随主题）先落，color（硬色）最后落 ⇒ 同给时 color 赢
        check(
            'Text · tone() 与 color() 同给 ⇒ color() 赢',
            self::argbOf(Text::make('x')->tone(ColorToken::Accent)->color($hard)->createRenderObject($light)) === $hard->toArgb(),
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

    public function testReactiveAndLiveTextForwardEveryOverride(): void
    {
        $ctx = smokeContext();
        $hard = Color::fromHex('#123456');
        $styled = TextStyle::of(30.0)->withArgb(0xFF00FF00);
        $accent = ThemeData::light()->color(ColorToken::Accent)->toArgb();

        // ReactiveText 走 State::build() 抄给内部 Text，与 trait 是两条路，必须各自对账
        $rt = static fn(): array => [
            self::argbAfterMount(ReactiveText::of(Cell::of('x'))->body()->tone(ColorToken::Accent), $ctx),
            self::argbAfterMount(ReactiveText::of(Cell::of('x'))->body()->color($hard), $ctx),
            self::argbAfterMount(ReactiveText::of(Cell::of('x'))->body()->style($styled), $ctx),
        ];
        $reactive = $rt();
        check(
            'ReactiveText · tone/color/style 都转发到内部 Text（State 抄写路径）',
            $reactive === [$accent, $hard->toArgb(), 0xFF00FF00],
            \implode('/', \array_map(static fn(int $v): string => \sprintf('%08X', $v), $reactive)),
        );

        $lt = static fn(): array => [
            self::argbAfterMount(LiveText::of(Cell::of('x'))->body()->tone(ColorToken::Accent), $ctx),
            self::argbAfterMount(LiveText::of(Cell::of('x'))->body()->color($hard), $ctx),
            self::argbAfterMount(LiveText::of(Cell::of('x'))->body()->style($styled), $ctx),
        ];
        $live = $lt();
        check(
            'LiveText · tone/color/style 都落到 RenderText（trait 派生路径）',
            $live === [$accent, $hard->toArgb(), 0xFF00FF00],
            \implode('/', \array_map(static fn(int $v): string => \sprintf('%08X', $v), $live)),
        );

        $this->flushChecks();
    }

    /**
     * 镜像完备：`ReactiveText` 的声明整份转交给它产出的 `Text`。
     *
     * ★ 判据只看结果（内层样式 vs 手配同轴的 `Text`）：转交是"传指针"还是"逐轴复写"
     *   是内部选择，但**加一根轴却没转过去**必须变红 —— 逐轴 replay 那种写法正是
     *   今天最容易漂的一处。
     * ★ 这一组刻意让每条轴都显式给值：漏转 width/行数/字号/字重都会逐字段不等。
     *   **角色不在这里判** —— 它只影响字号与颜色，而这两样都被显式轴盖住了，放在
     *   这里等于让它不可观测（见下一条）。
     */
    public function testReactiveTextCarriesTheWholeDeclaration(): void
    {
        $ctx = smokeContext();

        $reactive = ReactiveText::of(Cell::of('x'))
            ->title()->size(21.0)->bold()->maxLines(2)->ellipsize()->tone(ColorToken::Accent);

        $mirrored = self::styleAfterMount($reactive, $ctx);
        $manual = Text::make('x')
            ->title()->size(21.0)->bold()->maxLines(2)->ellipsize()->tone(ColorToken::Accent)
            ->createRenderObject($ctx);

        check(
            'ReactiveText · 内层样式与手配同轴的 Text 逐字段相同（声明没有丢掉任何一轴）',
            $mirrored !== null && $manual instanceof RenderText && $mirrored->equals($manual->style()),
            $mirrored === null ? '没找到渲染盒' : $mirrored->cacheKey(),
        );

        $this->flushChecks();
    }

    /**
     * 角色也要转交 —— 必须在**不带 `size()` / `tone()`** 的声明上判。
     *
     * ★ 角色在主题里只落成字号与颜色；给了显式字号与 `tone` 之后，`title()` 与
     *   `body()` 解析出逐字段相同的样式（`equals()` 为真）⇒ 拿那种声明判"角色转了
     *   没有"永远是绿的，转交时把 `role` 丢了也不会红。
     */
    public function testReactiveTextCarriesTheRole(): void
    {
        $ctx = smokeContext();
        $title = $ctx->theme()->textStyle(TextRole::Title);
        $body = $ctx->theme()->textStyle(TextRole::Body);

        $mirrored = self::styleAfterMount(ReactiveText::of(Cell::of('x'))->title(), $ctx);

        check(
            'ReactiveText · 角色转交（标题字号到得了内层 Text）',
            $mirrored !== null
                && $mirrored->size === $title->size
                && $mirrored->argb === $title->argb
                && $title->size !== $body->size,
            $mirrored === null ? '没找到渲染盒' : \sprintf('%.1f / %08X', $mirrored->size, $mirrored->argb),
        );

        $this->flushChecks();
    }

    private static function argbOf(mixed $box): int
    {
        return $box instanceof RenderText ? $box->style()->argb : -2;
    }

    private static function argbAfterMount(Widget $widget, BuildContext $ctx): int
    {
        $style = self::styleAfterMount($widget, $ctx);

        return $style === null ? -2 : $style->argb;
    }

    private static function styleAfterMount(Widget $widget, BuildContext $ctx): ?TextStyle
    {
        $element = $widget->createElement();
        $element->mount(null, $ctx);
        $element->settle();

        $box = self::findTextElement($element);

        return $box === null ? null : $box->style();
    }

    /** 树里第一个 `RenderText` 的盒（`ReactiveText` 的内层文本在子树里，不在根上） */
    private static function findTextElement(Element $element): ?RenderText
    {
        $box = $element->effectiveBox();
        if ($box instanceof RenderText) {
            return $box;
        }

        for ($i = 0; $i < $element->childCount(); $i++) {
            $child = $element->childAt($i);
            if ($child === null) {
                continue;
            }

            $found = self::findTextElement($child);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
