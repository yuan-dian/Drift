<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Overlay;

use Drift\Dev\Smoke\App\OverlayLabApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 焦点走出轻弹层 ⇒ 关掉它（`dismissLightPopupOutsideFocus()`）。
 *
 * ★ 这条补的是**键盘与指针对同一块区域给出不同答案**：菜单拦着层外指针（用户点
 *   不到下面的控件），而它 `trapsFocus: false` ⇒ Tab 序仍含全部根 ⇒ `Shift+Tab`
 *   能从菜单里退到那些点都点不到的控件上。
 * ★ 判据必须落在**层关没关** + **焦点在谁身上**：只判"焦点变了"的话，把关闭逻辑
 *   删掉也照样绿（焦点本来就会走）。
 * ★ 三条缺一不可：主判据（走出去 ⇒ 关）、反向（留在里面 ⇒ 不关）、锚点（停在触发
 *   按钮上 ⇒ 不关）。少第二条，实现写成"永远关"也能过；少第三条，写成"只认弹层树"
 *   也能过 —— 而那会让 `Select` 的触发按钮一按 Tab 就把面板关掉。
 */
final class PopupFocusOutTest extends SmokeTestCase
{
    private const W = 320.0;

    private const H = 240.0;

    private float $clock = 16.0;

    private static function constraints(): BoxConstraints
    {
        return BoxConstraints::tight(new Size(self::W, self::H));
    }

    /** 菜单里两项都带 `Key`：不带的话兄弟节点会在重建时互换身份，焦点断言会漂。 */
    private static function panel(): Widget
    {
        return Column::make()->spacing(4.0)->children([
            Button::make('甲')->key('menu.a')->command('menu.a'),
            Button::make('乙')->key('menu.b')->command('menu.b'),
        ]);
    }

    private function open(?Element $anchor = null): OverlayLabApplication
    {
        $app = new OverlayLabApplication();
        $app->attach(new SurfaceProbe(), self::constraints());
        $app->frame($this->clock, self::constraints());

        $app->openPanel(self::panel(), $anchor);
        $this->clock += 16.0;
        $app->frame($this->clock, self::constraints());

        return $app;
    }

    /** 菜单树里第一个站（`Select` 打开时焦点就落在它上面） */
    private static function firstInMenu(OverlayLabApplication $app, ?Element $menu): ?Element
    {
        return $menu === null ? null : $app->focus()?->firstFocusable($menu);
    }

    private function press(OverlayLabApplication $app, KeyChord $chord): void
    {
        $app->focus()?->dispatchKey(KeyEvent::down($chord));
        $this->clock += 16.0;
        $app->frame($this->clock, self::constraints());
    }

    /** 焦点走出菜单 ⇒ 关层，且**不**把焦点抢回触发按钮 */
    public function testFocusLeavingPopupClosesIt(): void
    {
        $app = $this->open();
        $menu = $app->overlays()->top()?->element;
        $first = self::firstInMenu($app, $menu);
        check('焦点出弹层 · 菜单树已建（前置）', $menu !== null && $first !== null);
        if ($first === null) {
            $this->flushChecks();

            return;
        }

        $app->focusForTest($first);
        $this->clock += 16.0;
        $app->frame($this->clock, self::constraints());
        check(
            '焦点出弹层 · 焦点在菜单首项上时菜单还开着（前置）',
            $app->overlays()->count() === 1,
            'count=' . $app->overlays()->count(),
        );

        $this->press($app, KeyChord::shift('Tab'));
        check(
            '焦点出弹层 · Shift+Tab 从菜单首项退出 ⇒ 菜单关掉（不再留一个"焦点在背后"的浮层）',
            $app->overlays()->count() === 0,
            'count=' . $app->overlays()->count(),
        );
        check(
            '焦点出弹层 · 关掉时**不**把焦点抢回触发按钮（用户刚换到的那个留着）',
            $app->focusedForTest() !== null && $app->focusedForTest() !== $first,
            'focused=' . ($app->focusedForTest() === null ? 'null' : 'set'),
        );
    }

    /** 反向：焦点在菜单里挪 ⇒ 不许关 */
    public function testFocusMovingInsidePopupKeepsItOpen(): void
    {
        $app = $this->open();
        $first = self::firstInMenu($app, $app->overlays()->top()?->element);
        check('焦点出弹层 · 菜单首项在链上（前置）', $first !== null);
        if ($first === null) {
            $this->flushChecks();

            return;
        }

        $app->focusForTest($first);
        $this->clock += 16.0;
        $app->frame($this->clock, self::constraints());

        $this->press($app, KeyChord::tab());
        check(
            '焦点出弹层 · 菜单里 Tab 到下一项 ⇒ 菜单不关（"永远关"的实现会红在这里）',
            $app->overlays()->count() === 1 && $app->focusedForTest() !== $first,
            'count=' . $app->overlays()->count(),
        );
    }

    /**
     * 焦点停在**锚点**（触发按钮）上 ⇒ 不关。
     *
     * ★ 下拉的触发按钮与面板是两棵树、一个焦点单元：只认弹层树会把"焦点还在按钮上"
     *   当成走开，一按 Tab 面板就没了。
     * ★ 面板内容**不可聚焦**才复现得了这个形态：`showMenu()` 打开即聚焦首项（菜单
     *   模型），而 `Select` 的下拉面板里没有焦点站，高亮留在触发框里 —— 那才是
     *   "焦点在锚点上、面板开着"的真实场景。
     */
    public function testFocusOnAnchorKeepsPopupOpen(): void
    {
        $app = new OverlayLabApplication();
        $app->attach(new SurfaceProbe(), self::constraints());
        $app->frame($this->clock, self::constraints());

        $order = $app->focusOrderForTest();
        $anchor = $order === [] ? null : $order[0];
        check('焦点出弹层 · 主树上有可聚焦的锚点按钮（前置）', $anchor !== null);
        if ($anchor === null) {
            $this->flushChecks();

            return;
        }

        $app->focusForTest($anchor);
        $app->openPanel(Text::make('面板'), $anchor);
        $this->clock += 16.0;
        $app->frame($this->clock, self::constraints());
        check(
            '焦点出弹层 · 带锚点的面板已开且焦点留在锚点上（前置）',
            $app->overlays()->count() === 1 && $app->focusedForTest() === $anchor,
            'count=' . $app->overlays()->count(),
        );

        $this->clock += 16.0;
        $app->frame($this->clock, self::constraints());
        check(
            '焦点出弹层 · 焦点停在锚点上 ⇒ 面板不关（单元 = 弹层树 ∪ 锚点子树）',
            $app->overlays()->count() === 1,
            'count=' . $app->overlays()->count(),
        );
    }
}
