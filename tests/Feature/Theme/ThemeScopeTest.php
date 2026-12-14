<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Theme;

use Drift\Dev\Smoke\Theme\ThemeSpy;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Layout\RenderFlex;
use Drift\Theme\ThemeData;
use Drift\Theme\ThemeScope;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\Text;

/**
 * ThemeScope：面覆盖（§2446 / §3171）。
 *
 * ## "覆盖不外溢"与"最内层赢"是两条独立判据
 *
 * 前者防"设一次主题全树变色"（scope 泄漏成全局），后者防"外层盖住内层"
 * （引入特异性权重那一套）。只有一半的话，另一条挂了看不出来。
 *
 * ## 切主题的两种兑现时机必须分开验
 *
 * - **有状态**节点：只标脏、等帧末 —— 事件中途重建会让同一回调里读到两代树。
 * - **无状态**节点：**立即**重建 —— 它的盒是按 ctx 算的，不重算就是"换表不换色"。
 *
 * 后者还分叶子（自己就是盒）与容器（盒里还要装子盒）两种，**不重复**：
 * 容器验的是 §13.2 的顺序（先换盒、再挂子）—— 反了会让新盒为空，整棵子树静默消失。
 */
final class ThemeScopeTest extends SmokeTestCase
{
    public function testScopeOverridesAndDoesNotLeak(): void
    {
        $context = smokeContext();

        // ① 子树看到的是覆盖后的主题，外层不受影响
        $lightRoot = ThemeScope::make(ThemeData::light(), new ThemeSpy())->createElement();
        $lightRoot->mount(null, $context);
        $lightSpy = $lightRoot->childAt(0)?->state();
        check('ThemeScope · 外层是浅色 ⇒ 子层看到浅色', $lightSpy !== null && !$lightSpy->sawDark);

        $darkRoot = ThemeScope::make(ThemeData::dark(), new ThemeSpy())->createElement();
        $darkRoot->mount(null, $context);
        $darkSpy = $darkRoot->childAt(0)?->state();
        check('ThemeScope · 子树看到覆盖后的暗色', $darkSpy !== null && $darkSpy->sawDark);
        check('ThemeScope · 覆盖不外溢（外层 ctx 仍是浅色）', !$context->theme()->isDark());

        $this->flushChecks();
    }

    /** ② 嵌套 ⇒ 最内层赢，没有特异性权重（§2446 原话"谁生效查父链"） */
    public function testInnermostScopeWins(): void
    {
        $context = smokeContext();

        $nested = ThemeScope::make(
            ThemeData::light(),
            ThemeScope::make(ThemeData::dark(), new ThemeSpy()),
        )->createElement();
        $nested->mount(null, $context);
        $nestedSpy = $nested->childAt(0)?->childAt(0)?->state();
        check('ThemeScope · 嵌套 ⇒ 最内层赢（不算特异性权重）', $nestedSpy !== null && $nestedSpy->sawDark);

        $this->flushChecks();
    }

    /** ③ 切换主题 ⇒ 有状态子层**只标脏**，帧末才兑现 */
    public function testStatefulChildDefersToFrameEnd(): void
    {
        $context = smokeContext();

        $scopedChild = new ThemeSpy(); // Widget 不可变 ⇒ 复用一个实例（换主题不换控件）
        $switchRoot = ThemeScope::make(ThemeData::light(), $scopedChild)->createElement();
        $switchRoot->mount(null, $context);
        $switchSpy = $switchRoot->childAt(0)?->state();
        check('ThemeScope · 切换前是浅色', $switchSpy !== null && !$switchSpy->sawDark);
        $switchRoot->update(ThemeScope::make(ThemeData::dark(), $scopedChild));
        check(
            'ThemeScope · 切主题 ⇒ 有状态子层先只标脏（§5.2 裁决 3，不在事件中途重建）',
            $switchSpy !== null && $switchSpy->needsBuild() && $switchSpy->builds === 1
        );
        $switchRoot->settle(); // 帧末：与 Frame.run 走同一条 settle()
        check(
            'ThemeScope · 帧末兑现 ⇒ 子层看到暗色，且 State 没换（切主题不丢状态）',
            $switchSpy !== null && $switchSpy->sawDark && $switchSpy->builds === 2
                && $switchRoot->childAt(0)?->state() === $switchSpy
        );

        $this->flushChecks();
    }

    /**
     * ④ 无状态控件**立即**兑现：它的盒是按 ctx 算的，不重算就是"换表不换色"。
     *
     * ★ ④ 与 ④b **不重复**：这里测叶子（自己就是盒），④b 测容器（盒里还要装子盒）。
     */
    public function testStatelessWidgetRebuildsImmediately(): void
    {
        $context = smokeContext();

        $scopedButton = Button::make('确定');
        $buttonScope = ThemeScope::make(ThemeData::light(), $scopedButton)->createElement();
        $buttonScope->mount(null, $context);
        $lightBox = $buttonScope->childAt(0)?->renderObject();
        check('ThemeScope · scope 内按钮先取到浅色表', $lightBox?->boxStyle()->background !== null);
        $buttonScope->update(ThemeScope::make(ThemeData::dark(), $scopedButton));
        $darkBox = $buttonScope->childAt(0)?->renderObject();
        check(
            'ThemeScope · 切主题 ⇒ 无状态控件的盒立即重算（不是下一帧）',
            $darkBox !== null && $darkBox !== $lightBox
                && $darkBox->boxStyle()->background !== $lightBox->boxStyle()->background
        );

        // ④b **容器**也要立即换盒**且子盒已挂上**（§13.2：先换盒、再挂子）。
        //    顺序反了（先 rebuild 后 syncBox）会让新盒为空 ⇒ 容器整棵子树静默消失。
        $scopedColumn = Column::make()->children([Text::make('a'), Text::make('b')]);
        $columnScope = ThemeScope::make(ThemeData::light(), $scopedColumn)->createElement();
        $columnScope->mount(null, $context);
        $columnScope->update(ThemeScope::make(ThemeData::dark(), $scopedColumn));
        $columnBox = $columnScope->childAt(0)?->renderObject();
        check(
            'ThemeScope · 切主题 ⇒ 容器的盒立即重算**且子盒已挂上**（§13.2 顺序）',
            $columnBox instanceof RenderFlex && count($columnBox->children()) === 2,
            sprintf(
                'box=%s children=%s',
                $columnBox === null ? 'null' : $columnBox::class,
                $columnBox instanceof RenderFlex ? (string) count($columnBox->children()) : 'n/a',
            ),
        );

        $this->flushChecks();
    }

    /** ⑤ 端到端：同一按钮在两份表下取到不同底色（§15.7 纪律 3 只解析一次） */
    public function testSameButtonResolvesDifferentColors(): void
    {
        $context = smokeContext();

        $darkButton = Button::make('确定')->createRenderObject(
            (new \Drift\Widget\BuildContext(320.0, 240.0, ThemeData::dark(), $context->metrics()))
        );
        $lightButton = Button::make('确定')->createRenderObject(
            (new \Drift\Widget\BuildContext(320.0, 240.0, ThemeData::light(), $context->metrics()))
        );
        check(
            'ThemeScope · 同一按钮在两份表下取到不同底色（§15.7 纪律 3 只解析一次）',
            $darkButton->boxStyle()->background !== $lightButton->boxStyle()->background
        );

        // ⑤ ThemeScope 是结构节点：W5 起也有 `background()`（修饰是字段），但不产 BoxStyle
        check(
            'ThemeScope · 结构节点也有 background()，但不产 BoxStyle',
            method_exists(ThemeScope::class, 'background') && !method_exists(ThemeScope::class, 'box')
        );

        $this->flushChecks();
    }

    /**
     * ⑥ `derive()`：从**父主题**派生，注册过的扩展与自定义 token 全部带过来。
     *
     * ★ 这条守的是一个 footgun：`make()` 要整份主题，于是"只想改一个 token"的调用方
     *   会现造 `ThemeData::light()` —— 而注册过的 `ButtonTheme` 就在这棵子树里丢了，
     *   不报错、只是按钮突然变回默认长相。派生把它变成一行。
     * ★ 变异：把 `derive()` 内部改成 `ThemeData::light()` ⇒ 这条红（注册值丢了）。
     */
    public function testDeriveKeepsParentExtensions(): void
    {
        $context = smokeContext();
        $registered = new \Drift\Theme\ButtonTheme(primary: \Drift\Rendering\BoxStyle::none());
        $parent = ThemeData::light()->withExtension($registered);

        $derived = ThemeScope::derive(
            static fn (ThemeData $t): ThemeData => $t->withColor(\Drift\Rendering\ColorToken::Accent, \Drift\Rendering\Color::fromRgb(1, 2, 3)),
            new ThemeSpy(),
        )->createElement();
        $derived->mount(null, $context->withTheme($parent));

        $seen = $derived->childAt(0)?->state();
        $childTheme = $derived->childAt(0)?->context()->theme();
        check(
            'ThemeScope · derive() 派生出的是父主题的副本（改的 token 生效）',
            $childTheme->color(\Drift\Rendering\ColorToken::Accent)->equals(\Drift\Rendering\Color::fromRgb(1, 2, 3)),
            'accent=' . $childTheme->color(\Drift\Rendering\ColorToken::Accent)->toArgb(),
        );
        check(
            'ThemeScope · derive() 不丢父主题注册过的扩展（ButtonTheme 仍在）',
            $childTheme->buttonTheme() === $registered,
        );
        check('ThemeScope · derive() 的子层确实看到了派生的表', $seen !== null && !$seen->sawDark);

        $this->flushChecks();
    }

    /**
     * ⑦ `derive()` 读的是**当前** ctx 的父主题，不是构造时那份。
     *
     * ★ 同一份 `ThemeScope` 实例挂到亮/暗两棵子树下，必须派生出两个不同结果 ——
     *   否则"派生"退化成"构造时快照"，而这在两层 scope 嵌套时**看不出来**（都暗）。
     */
    public function testDeriveReadsCurrentParentTheme(): void
    {
        $context = smokeContext();
        $derive = static fn (ThemeData $t): ThemeData => $t->withColor(
            \Drift\Rendering\ColorToken::Accent,
            $t->isDark() ? \Drift\Rendering\Color::fromRgb(9, 9, 9) : \Drift\Rendering\Color::fromRgb(1, 1, 1),
        );

        $light = ThemeScope::derive($derive, new ThemeSpy())->createElement();
        $light->mount(null, $context->withTheme(ThemeData::light()));
        $dark = ThemeScope::derive($derive, new ThemeSpy())->createElement();
        $dark->mount(null, $context->withTheme(ThemeData::dark()));

        $lightAccent = $light->childAt(0)?->context()->theme()->color(\Drift\Rendering\ColorToken::Accent);
        $darkAccent = $dark->childAt(0)?->context()->theme()->color(\Drift\Rendering\ColorToken::Accent);

        check(
            'ThemeScope · derive() 读当前父主题（同一份声明在亮/暗下派生出不同结果）',
            $lightAccent !== null && $darkAccent !== null && !$lightAccent->equals($darkAccent),
            sprintf('light=%d dark=%d', $lightAccent?->toArgb() ?? 0, $darkAccent?->toArgb() ?? 0),
        );

        $this->flushChecks();
    }
}
