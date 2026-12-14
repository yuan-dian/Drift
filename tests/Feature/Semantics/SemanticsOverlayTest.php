<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Semantics;

use Drift\Dev\Smoke\App\OverlayLabApplication;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\SemanticsNode;
use Drift\Input\SemanticsRole;
use Drift\Input\SemanticsTree;
use Drift\Testing\RecordingSurface;
use Drift\Widget\Button;
use Drift\Widget\Element;
use Drift\Widget\Menu\Menu;
use Drift\Widget\Menu\MenuItem;

/**
 * 浮层进语义树（A236 失效条件①）：语义树收的是**森林**。
 *
 * ★ 从前浮层是第二棵渲染树、Element 树上够不着主树 ⇒ 菜单项声明了 `menuitem`
 *   却读不到（A236 只完成了一半：角色对了，树上没有）。现在 `build()` 收多个根，
 *   各根 `parent = -1`：它们本来就并排挂在窗口下，伪造虚拟根只会让 UIA 多一个
 *   无控件对应的节点。
 * ★ 三条判据各钉一件事：**在不在树里**、**命中谁在上面**、**出场中还读不读得到**。
 *   第四条是端到端的：读屏按 id `Invoke` 一次，命令必须真的跑。
 */
final class SemanticsOverlayTest extends SmokeTestCase
{
    private const float W = 320.0;

    private const float H = 240.0;

    private BoxConstraints $tight;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tight = BoxConstraints::tight(new Size(self::W, self::H));
    }

    private function boot(): OverlayLabApplication
    {
        $surface = new RecordingSurface();
        $surface->resize((int) self::W, (int) self::H, 1.0);
        $app = new OverlayLabApplication();
        $app->attach($surface, $this->tight);
        $app->frame(0.0, $this->tight);

        return $app;
    }

    /**
     * 打开一个**真**菜单面板（`Menu::panel()` 造的，菜单项是真的 `MenuItem`）。
     *
     * 锚点取 `OverlayLabApplication` 的"锚点"按钮：它下面紧跟着"背景"按钮，
     * 菜单 `BELOW` 落位必然与那个按钮重叠 —— 命中判据要的正是这种重叠。
     */
    private function openMenu(OverlayLabApplication $app, ?callable $onRefresh = null): void
    {
        $anchor = \findElement(
            $app->root(),
            static fn(Element $e): bool => $e->widget() instanceof Button
                && $e->widget()->commandName() === 'lab.anchor',
        );

        $refresh = MenuItem::make('刷新');
        if ($onRefresh !== null) {
            $refresh->onPressed($onRefresh);
        }

        $app->showMenu(
            Menu::make('文件')->items([$refresh, MenuItem::separator(), MenuItem::make('退出')])->panel(),
            $anchor,
        );
        // 两帧：首帧只对齐相位基准（delta=0），第二帧才推进不透明度 ——
        // 「出场中的浮层」那条要靠 opacity > 0 才走得进淡出分支。
        $app->frame(16.0, $this->tight);
        $app->frame(32.0, $this->tight);
    }

    private function indexOf(SemanticsTree $tree, string $role, string $name): int
    {
        for ($i = 0; $i < $tree->count(); $i++) {
            $n = $tree->node($i);
            if ($n->role === $role && $n->name === $name) {
                return $i;
            }
        }

        return -1;
    }

    /**
     * 菜单项挂在**浮层自己的根**下（forest 的第二棵树），不挂在主树里。
     *
     * ★ 判据是"一路往上走 parent 停在 -1"：面板的 `ScrollView` 声明了 `scroll` 角色，
     *   所以菜单项上面还有一层 —— 但只要那层的 `parent` 是 -1，整棵浮层子树就与主树
     *   并排，而不是被塞进主树的某个节点下。
     * ★ 下标顺序也在判据里：主树的按钮必须排在浮层根之前 —— 那是"主树在前、浮层
     *   按栈序在后"的绘制顺序，`hitTest()` 全靠它。
     */
    public function testMenuItemsEnterTheTreeAsASecondRoot(): void
    {
        $app = $this->boot();
        $this->openMenu($app);
        $tree = $app->semanticsTree();

        $refresh = $this->indexOf($tree, SemanticsRole::MenuItem->value, '刷新');
        $anchor = $this->indexOf($tree, SemanticsRole::Button->value, '锚点');
        $node = $tree->node($refresh);

        check(
            '语义森林 · 菜单项在树里（role=menuitem、有名字、有几何）',
            $refresh >= 0 && $node->w > 0 && $node->h > 0,
            'idx=' . $refresh . ' rect=' . $node->w . 'x' . $node->h . ' tree=' . $tree->text(),
        );

        // 上溯到森林的根（父索引 -1）；成环上界与 C++ 侧同一条纪律
        $root = $refresh;
        for ($i = 0; $i <= $tree->count() && $tree->node($root)->parent >= 0; $i++) {
            $root = $tree->node($root)->parent;
        }

        check(
            '语义森林 · 浮层子树的根 parent = -1，且排在主树之后（不伪造虚拟根）',
            $tree->node($root)->parent === -1 && $anchor >= 0 && $root > $anchor,
            'root=' . $root . ' parent=' . $tree->node($root)->parent
                . ' anchor=' . $anchor . ' refresh=' . $refresh,
        );

        $this->flushChecks();
    }

    /**
     * 重叠处取**后画的**那个（菜单项），不是主树里的按钮。
     *
     * ★ 这条钉的是"下标即绘制顺序"：主树在前、浮层在后 ⇒ 后加的那个赢。
     *   （"按深度"那条另由 `testHitTestIgnoresDepth()` 用对抗深度钉 —— 本夹具里
     *   菜单项的深度恰好比背景按钮大，单靠它证不出深度判据是错的。）
     * ★ 先断言两者真的重叠：不重叠的话这条判据在"菜单挪到别处"时会静默变绿。
     */
    public function testHitTestPrefersTheTopmostOverlay(): void
    {
        $app = $this->boot();
        $this->openMenu($app);
        $tree = $app->semanticsTree();

        $refresh = $this->indexOf($tree, SemanticsRole::MenuItem->value, '刷新');
        $bg = $this->indexOf($tree, SemanticsRole::Button->value, '背景');
        $a = $tree->node($refresh);
        $b = $tree->node($bg);

        $x0 = max($a->x, $b->x);
        $y0 = max($a->y, $b->y);
        $x1 = min($a->x + $a->w, $b->x + $b->w);
        $y1 = min($a->y + $a->h, $b->y + $b->h);

        check(
            '语义命中 · 前置：菜单项与背景按钮确实重叠',
            $refresh >= 0 && $bg >= 0 && $x0 < $x1 && $y0 < $y1,
            'refresh=' . $refresh . ' bg=' . $bg . ' 交集=' . ($x1 - $x0) . 'x' . ($y1 - $y0),
        );

        $hit = $tree->hitTest(intdiv($x0 + $x1, 2), intdiv($y0 + $y1, 2));
        check(
            '语义命中 · 重叠处取后画的（菜单项），不按深度',
            $hit === $refresh,
            'hit=' . $hit . ' refresh=' . $refresh . ' bg=' . $bg,
        );

        $this->flushChecks();
    }

    /**
     * 出场中的浮层**不进**语义树（A235：逻辑关闭 ≠ 视觉退场）。
     *
     * ★ 收进去的后果不是"多念一句"：`invoke()` 在节点中心合成点击，而浮层命中
     *   跳过 `closing` 的层 ⇒ 读屏念着"刷新"、点下去打到它下面那个按钮。
     */
    public function testClosingOverlayLeavesTheTree(): void
    {
        $app = $this->boot();
        $app->overlayFade(100.0);
        $this->openMenu($app);

        $before = $this->indexOf($app->semanticsTree(), SemanticsRole::MenuItem->value, '刷新');
        $app->closeMenu();
        $tree = $app->semanticsTree();
        $after = $this->indexOf($tree, SemanticsRole::MenuItem->value, '刷新');

        check(
            '语义森林 · 出场中的浮层不进树（视觉还在，语义已消失）',
            $before >= 0 && $after < 0 && $app->overlays()->count() === 1,
            'before=' . $before . ' after=' . $after . ' count=' . $app->overlays()->count(),
        );

        $this->flushChecks();
    }

    /**
     * 命中判据**与深度无关**：深度更浅但后画的那个仍然赢。
     *
     * ★ 为什么必须单独钉：真机上主树的控件通常嵌在更深的语义祖先下（页面 → 列表 →
     *   行 → 按钮 = d≥3），而浮层根从 d=0 重新起算 ⇒ 菜单项只有 d=1。按深度取最深
     *   就是"读屏的鼠标追踪指到菜单下面那个按钮上"，而现象与"菜单不能读"完全不同。
     * ★ 用合成的两节点树而不是真夹具：这条要的是**对抗深度**，而真夹具的深度关系
     *   由控件组合决定，随时会变（菜单面板多一层就换了）。
     */
    public function testHitTestIgnoresDepth(): void
    {
        $tree = new SemanticsTree();

        $deep = new SemanticsNode();
        $deep->role = SemanticsRole::Button->value;
        $deep->name = '深层按钮';
        $deep->x = 0;
        $deep->y = 0;
        $deep->w = 100;
        $deep->h = 40;
        $deep->depth = 3;
        $deepIdx = $tree->add($deep);

        $shallow = new SemanticsNode();
        $shallow->role = SemanticsRole::MenuItem->value;
        $shallow->name = '刷新';
        $shallow->x = 0;
        $shallow->y = 0;
        $shallow->w = 100;
        $shallow->h = 40;
        $shallow->depth = 1;
        $shallowIdx = $tree->add($shallow);

        $hit = $tree->hitTest(50, 20);
        check(
            '语义命中 · 深度更浅但后画 ⇒ 仍取它（深度跨根不可比）',
            $shallow->depth < $deep->depth && $hit === $shallowIdx,
            'hit=' . $hit . ' deep=' . $deepIdx . ' shallow=' . $shallowIdx,
        );

        $this->flushChecks();
    }

    /**
     * 端到端：读屏按节点 id `Invoke` ⇒ 菜单项的动作真的跑。
     *
     * ★ 这条同时钉住 `target()` 的反查口径：按 **id** 走 Element 树。从前按坐标
     *   命中主树，浮层里的节点会解析成它下面那个控件 —— 动作就打到别人身上了。
     */
    public function testInvokeOnMenuItemFiresItsAction(): void
    {
        $app = $this->boot();
        $fired = 0;
        $this->openMenu($app, static function () use (&$fired): void {
            ++$fired;
        });

        $tree = $app->semanticsTree();
        $refresh = $this->indexOf($tree, SemanticsRole::MenuItem->value, '刷新');
        $id = $tree->node($refresh)->id;

        $ok = $app->invokeSemanticsNode($id);
        check(
            '语义森林 · 按 id Invoke 菜单项 ⇒ 命令真的跑一次',
            $refresh >= 0 && $id > 0 && $ok && $fired === 1,
            'idx=' . $refresh . ' id=' . $id . ' ok=' . var_export($ok, true) . ' fired=' . $fired,
        );

        $this->flushChecks();
    }
}
