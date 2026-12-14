<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Semantics;

use Drift\Dev\Smoke\App\ComboBoxApplication;
use Drift\Dev\Smoke\App\SelectApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\KeyEvent;
use Drift\Input\PointerEvent;
use Drift\Input\SemanticsNode;
use Drift\Input\SemanticsRole;
use Drift\Input\SemanticsTree;
use Drift\Layout\RenderBox;

/**
 * 组合框语义（A236 失效条件②）：`Select` / `ComboBox` 的触发框是 combobox 节点，
 * 不是按钮 / 编辑框；开合是 State 在 build() 期声明的运行期事实。
 *
 * ★ 判据反同源：开合由**真实激活链**改变（invoke 合成指针手势），状态从新建的
 *   语义树里读 —— 不从 `$dismiss` 私有字段推"应该是什么"。
 * ★ Pattern 的对称性也要钉：声明了 expandState 就会挂 ExpandCollapsePattern，
 *   所以 Expand 必须真能开面板；没有 `SemanticsExpandable` 的控件走"展开即激活"。
 */
final class SemanticsComboBoxTest extends SmokeTestCase
{
    private const float W = 600.0;

    private const float H = 400.0;

    private function constraints(): BoxConstraints
    {
        return BoxConstraints::loose(new Size(self::W, self::H));
    }

    private function boot(SelectApplication|ComboBoxApplication $app): void
    {
        $app->attach(new SurfaceProbe(), $this->constraints());
        $app->root()?->effectiveBox()?->layout($this->constraints());
        $app->frame(1000.0, $this->constraints());
    }

    private function find(SemanticsTree $tree, string $name): ?SemanticsNode
    {
        for ($i = 0; $i < $tree->count(); $i++) {
            $node = $tree->node($i);
            if ($node->role === SemanticsRole::ComboBox->value && $node->name === $name) {
                return $node;
            }
        }

        return null;
    }

    public function testSelectTriggerIsAComboboxWithCollapsedState(): void
    {
        $app = new SelectApplication();
        $this->boot($app);
        $node = $this->find($app->semanticsTree(), '上海市');

        check(
            '组合框语义 · Select 触发框报 combobox（不是 button），name/value 取当前选项',
            $node !== null && $node->value === '上海市' && $node->w > 0 && $node->h > 0,
            'node=' . ($node === null ? 'null' : $node->role . '/' . $node->name . '/' . $node->value
                . ' rect=' . $node->w . 'x' . $node->h),
        );
        check(
            '组合框语义 · 面板关着 ⇒ expandState = 1（可展开，但现在是关的）',
            $node !== null && $node->expandState === 1,
            'expand=' . ($node?->expandState ?? -1),
        );

        $this->flushChecks();
    }

    public function testExpandAndCollapseFollowTheRealPanel(): void
    {
        $app = new SelectApplication();
        $this->boot($app);
        $tree = $app->semanticsTree();
        $node = $this->find($tree, '上海市');
        $id = $node?->id ?? 0;

        check('组合框语义 · 前置：拿到触发框 id 且当前关着', $id > 0 && $node->expandState === 1, 'id=' . $id);

        $ok = $app->invokeSemanticsNode($id);
        $app->frame(1100.0, $this->constraints());
        $opened = $this->find($app->semanticsTree(), '上海市');

        check(
            '组合框语义 · 激活触发框 ⇒ 面板开、expandState = 2',
            $ok && $app->overlayCount() === 1 && $opened !== null && $opened->expandState === 2,
            'ok=' . \var_export($ok, true) . ' overlays=' . $app->overlayCount()
                . ' expand=' . ($opened?->expandState ?? -1),
        );

        // 再激活一次收面板：状态必须跟着回落，否则读屏一直说"已展开"。
        $app->invokeSemanticsNode($id);
        $app->frame(1200.0, $this->constraints());
        $closed = $this->find($app->semanticsTree(), '上海市');

        check(
            '组合框语义 · 收面板 ⇒ expandState 回到 1（开合与真实面板同源）',
            $app->overlayCount() === 0 && $closed !== null && $closed->expandState === 1,
            'overlays=' . $app->overlayCount() . ' expand=' . ($closed?->expandState ?? -1),
        );

        $this->flushChecks();
    }

    /**
     * Pattern 对称性：`ExpandCollapsePattern` 是按 `expandState != 0` 挂上去的，
     * 所以 `Expand()` 必须真能开 —— 没有 `SemanticsExpandable` 的控件把"展开"
     * 翻译成"激活"（面板只有这一个入口）。
     */
    public function testExpandPatternOpensThePanel(): void
    {
        $app = new SelectApplication();
        $this->boot($app);
        $id = $this->find($app->semanticsTree(), '上海市')?->id ?? 0;

        $ok = $app->setSemanticsExpanded($id, true);
        $app->frame(1100.0, $this->constraints());
        $node = $this->find($app->semanticsTree(), '上海市');

        check(
            '组合框语义 · Expand 调得动：没有自己的展开模型 ⇒ 展开即激活',
            $id > 0 && $ok && $app->overlayCount() === 1 && $node !== null && $node->expandState === 2,
            'id=' . $id . ' ok=' . \var_export($ok, true) . ' overlays=' . $app->overlayCount()
                . ' expand=' . ($node?->expandState ?? -1),
        );

        // 已经展开再 Expand 必须幂等：再点一次会把面板关掉。
        $again = $app->setSemanticsExpanded($id, true);
        $app->frame(1200.0, $this->constraints());
        check(
            '组合框语义 · 已展开再 Expand 幂等（不会把面板点关）',
            $again && $app->overlayCount() === 1,
            'ok=' . \var_export($again, true) . ' overlays=' . $app->overlayCount(),
        );

        $this->flushChecks();
    }

    public function testComboBoxTriggerIsAComboboxWithTextValue(): void
    {
        $app = new ComboBoxApplication();
        $this->boot($app);
        $node = $this->find($app->semanticsTree(), '请选择城市');

        check(
            '组合框语义 · ComboBox 的可编辑框报 combobox（不是 textfield），name 取占位文案',
            $node !== null && $node->w > 0,
            'node=' . ($node === null ? 'null' : $node->role . '/' . $node->name . '/' . $node->value),
        );
        check(
            '组合框语义 · 未选中时值 = 字段文字（空串），展开态 = 关',
            $node !== null && $node->value === '' && $node->expandState === 1,
            'value=' . ($node?->value ?? 'null') . ' expand=' . ($node?->expandState ?? -1),
        );

        $this->flushChecks();
    }

    /**
     * 声明了 `ValuePattern` 就要报得出当前文字。语义 value 写在 TextField 的
     * Widget 声明上，只有 `ComboBoxState` 重建才会更新 —— 编辑器自己标脏只
     * 刷新画出来的盒，读屏会停在打字前那一版（变异自证：去掉 markDirty 即红）。
     */
    public function testTypedTextUpdatesTheSemanticValue(): void
    {
        $app = new ComboBoxApplication();
        $this->boot($app);

        $box = $app->field()?->effectiveBox();
        if ($box === null) {
            check('组合框语义 · 前置：输入框有几何', false, 'box=null');
            $this->flushChecks();

            return;
        }
        [$x, $y] = RenderBox::absoluteOrigin($box);
        $size = $box->size();
        $app->dispatchInput(PointerEvent::down($x + $size->width / 2.0, $y + $size->height / 2.0));
        $app->frame(1050.0, $this->constraints());
        $app->dispatchInput(KeyEvent::character('北'));
        $app->frame(1100.0, $this->constraints());

        $node = $this->find($app->semanticsTree(), '请选择城市');
        check(
            '组合框语义 · 打字后语义 value 跟着变（ValuePattern.get_Value 不是陈旧快照）',
            $node !== null && $node->value === '北' && $app->fieldState()?->text() === '北',
            'value=' . ($node?->value ?? 'null') . ' field=' . \var_export($app->fieldState()?->text(), true),
        );

        $this->flushChecks();
    }

    /**
     * 换 ControlType 不能把 `ValuePattern` 弄丢：`Select` 是只读选择框，写口按
     * "选项值或显示名"匹配走受控回调 —— 声称可写就必须真写得到。
     */
    public function testSetValueSelectsTheMatchingOption(): void
    {
        $app = new SelectApplication();
        $this->boot($app);
        $id = $this->find($app->semanticsTree(), '上海市')?->id ?? 0;

        $ok = $app->setSemanticsValue($id, '北京市');
        $app->frame(1100.0, $this->constraints());

        check(
            '组合框语义 · SetValue 按显示名选中一项，走受控回调',
            $id > 0 && $ok && $app->changed === ['110000'],
            'id=' . $id . ' ok=' . \var_export($ok, true) . ' changed=' . \implode(',', $app->changed),
        );

        // 反例：匹配不上 ⇒ false，不静默选第一项。
        $miss = $app->setSemanticsValue($id, '不存在的城市');
        check(
            '组合框语义 · SetValue 反例：匹配不上 ⇒ false（不夹到第一项）',
            !$miss && $app->changed === ['110000'],
            'ok=' . \var_export($miss, true) . ' changed=' . \implode(',', $app->changed),
        );

        $this->flushChecks();
    }
}
