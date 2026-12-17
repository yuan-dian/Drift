<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Semantics;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\SemanticsNode;
use Drift\Input\SemanticsRole;
use Drift\Input\SemanticsTree;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\Menu\Menu;
use Drift\Widget\Menu\MenuBar;
use Drift\Widget\Menu\MenuItem;
use Drift\Widget\Semantics\SemanticsBuilder;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 菜单族的语义角色（A236）：`menubar` / `menu` / `menuitem` / `separator`。
 *
 * ★ 从前整族借 `button`：读屏念"文件，按钮"，用户会以为点一下直接执行，而它
 *   其实只是展开。菜单项念成按钮更糟 —— 一列菜单被念成"一堆按钮"。
 * ★ 菜单项本身在浮层面板里（第二棵渲染树）。这里只搭主树 ⇒ 验的是 Widget 层
 *   声明；浮层进树之后的读法见 `SemanticsOverlayTest`（A237）。
 */
final class SemanticsMenuRolesTest extends SmokeTestCase
{
    private function lay(Widget $root): Element
    {
        $el = $root->createElement();
        $el->mount(null, smokeContext());
        $el->settle();
        $el->effectiveBox()?->layout(BoxConstraints::tight(new Size(320.0, 240.0)));
        $el->settle();

        return $el;
    }

    private function pick(SemanticsTree $tree, string $name): ?SemanticsNode
    {
        for ($i = 0; $i < $tree->count(); $i++) {
            $n = $tree->node($i);
            if ($n->name === $name) {
                return $n;
            }
        }

        return null;
    }

    public function testMenuBarAndTitlesCarryMenuRoles(): void
    {
        $bar = MenuBar::make()->menus([
            Menu::make('文件')->items([MenuItem::make('刷新')]),
            Menu::make('编辑')->items([MenuItem::make('撤销')]),
        ]);

        $tree = SemanticsBuilder::build([$this->lay(Column::make()->children([$bar, Text::make('x')]))]);

        $file = $this->pick($tree, '文件');
        $edit = $this->pick($tree, '编辑');

        check(
            '语义角色 · 菜单标题是 menu 不是 button',
            $file !== null && $file->role === SemanticsRole::Menu->value
                && $edit !== null && $edit->role === SemanticsRole::Menu->value,
            'file=' . ($file?->role ?? 'missing') . ' edit=' . ($edit?->role ?? 'missing'),
        );

        // 菜单栏自己没有名字，靠角色定位（客户端按 MenuBar 找整条栏）
        $bars = 0;
        for ($i = 0; $i < $tree->count(); $i++) {
            if ($tree->node($i)->role === SemanticsRole::MenuBar->value) {
                $bars++;
            }
        }
        check('语义角色 · 菜单栏贡献一个 menubar 节点', $bars === 1, 'bars=' . $bars);

        $this->flushChecks();
    }

    /**
     * 菜单项与分隔线的**声明**（角色是 Widget 的字段，声明错了在树上也一定错）。
     * ★ 为什么不在这里验"树上有节点"：这个夹具只搭主树、没有浮层。浮层进树那条
     *   判据在 `SemanticsOverlayTest`。
     */
    public function testMenuItemDeclarations(): void
    {
        $item = MenuItem::make('刷新');
        $sep = MenuItem::separator();

        check(
            '语义角色 · 菜单项声明 menuitem、name 取标签',
            $item->semanticsSpec()?->role === SemanticsRole::MenuItem
                && $item->semanticsSpec()?->name === '刷新',
            'role=' . ($item->semanticsSpec()?->role->value ?? 'null'),
        );

        // 分隔线从前是个"无名按钮"：读屏会念一个没有名字的可点控件
        check(
            '语义角色 · 分隔线是 separator、没有名字',
            $sep->semanticsSpec()?->role === SemanticsRole::Separator
                && $sep->semanticsSpec()?->name === '',
            'role=' . ($sep->semanticsSpec()?->role->value ?? 'null'),
        );

        $this->flushChecks();
    }

    /**
     * 换角色最容易踩的坑：`uia.cc` 的 `InvokePattern` 按 **ControlType** 分派，
     * 角色一改就掉出条件 ⇒ "鼠标点得动、读屏点不动"。
     * 这里不验 C++（`cppbridge` 判据验映射存在），验的是"角色真的换了"这一半：
     * 菜单项与菜单标题都**不是** button，也就是都走了非 Button 分支。
     */
    public function testRolesLeaveTheButtonBranch(): void
    {
        $menu = Menu::make('文件');
        $item = MenuItem::make('刷新');

        check(
            '语义角色 · 菜单族不再落在 button 分支',
            $menu->semanticsSpec()?->role !== SemanticsRole::Button
                && $item->semanticsSpec()?->role !== SemanticsRole::Button,
            'menu=' . ($menu->semanticsSpec()?->role->value ?? 'null')
                . ' item=' . ($item->semanticsSpec()?->role->value ?? 'null'),
        );

        $this->flushChecks();
    }
}
