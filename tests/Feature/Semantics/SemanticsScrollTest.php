<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Semantics;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\SemanticsRole;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\ScrollController;
use Drift\Widget\ScrollView;
use Drift\Widget\Semantics\SemanticsBuilder;
use Drift\Widget\SizedBox;
use Drift\Widget\Table\Table;
use Drift\Widget\Table\TableColumn;
use Drift\Widget\Table\TableColumnWidth;
use Drift\Widget\TextArea;
use Drift\Widget\Widget;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * 滚动容器的语义数据面 + 动作（UIA `IScrollProvider`）。
 *
 * 数据面：`scrollAxes/scrollOffset{H,V}/scrollMax{H,V}/scrollViewport*` 由
 *   `SemanticsBuilder` 从 State 的 `ScrollMetrics` 现读 —— 这组钉住"溢出 / 装得下 /
 *   非滚动容器"三档，以及滚动后重建能拿到新偏移。
 * 动作：`setSemanticsScroll` 把两轴百分比各自换算成偏移落到 `ScrollMetrics::scrollTo()`。
 */
final class SemanticsScrollTest extends SmokeTestCase
{
    private function lay(Widget $root): Element
    {
        $el = $root->createElement();
        $el->mount(null, smokeContext());
        $el->settle();
        $el->effectiveBox()?->layout(BoxConstraints::tight(new Size(320.0, 240.0)));

        return $el;
    }

    /** @return array{axes:int,h:float,hmax:float,v:float,vmax:float,vw:float,vh:float}|null */
    private function scrollNodeOf(Element $el): ?array
    {
        $tree = SemanticsBuilder::build([$el]);
        $i = $tree->findByRole(SemanticsRole::Scroll->value);
        if ($i < 0) {
            return null;
        }

        return $this->read($tree->node($i));
    }

    /** @return array{axes:int,h:float,hmax:float,v:float,vmax:float,vw:float,vh:float}|null */
    private function anyScrollNodeOf(Element $el): ?array
    {
        $tree = SemanticsBuilder::build([$el]);
        for ($i = 0; $i < $tree->count(); ++$i) {
            $n = $tree->node($i);
            if ($n->scrollAxes === 0) {
                continue;
            }

            return $this->read($n);
        }

        return null;
    }

    /** @return array{axes:int,h:float,hmax:float,v:float,vmax:float,vw:float,vh:float} */
    private function read(\Drift\Input\SemanticsNode $n): array
    {
        return [
            'axes' => $n->scrollAxes,
            'h' => $n->scrollOffsetH,
            'hmax' => $n->scrollMaxH,
            'v' => $n->scrollOffsetV,
            'vmax' => $n->scrollMaxV,
            'vw' => $n->scrollViewportW,
            'vh' => $n->scrollViewportH,
        ];
    }

    private function tallContent(int $rows): Column
    {
        $children = [];
        for ($i = 0; $i < $rows; $i++) {
            $children[] = SizedBox::make()->width(320.0)->height(60.0);
        }

        return Column::make()->children($children);
    }

    // ① 内容溢出 ⇒ 滚动容器，主轴垂直，有可滚空间
    public function testOverflowingScrollReportsMax(): void
    {
        $n = $this->scrollNodeOf($this->lay(ScrollView::make($this->tallContent(10))));
        check(
            '滚动语义 · 内容溢出 ⇒ axes=2 / vmax>0 / 视口高=240',
            $n !== null && $n['axes'] === 2 && $n['vmax'] > 0.0 && abs($n['vh'] - 240.0) < 1.0,
            json_encode($n),
        );
        $this->flushChecks();
    }

    // ② 内容装得下 ⇒ 仍是滚动容器（axis=2），但 max=0（Scrollable=false 那档）
    public function testFittingContentKeepsAxisWithoutMax(): void
    {
        $n = $this->scrollNodeOf($this->lay(ScrollView::make($this->tallContent(2))));
        check(
            '滚动语义 · 装得下 ⇒ axes=2 / vmax=0（有概念但不可滚）',
            $n !== null && $n['axes'] === 2 && $n['vmax'] === 0.0,
            json_encode($n),
        );
        $this->flushChecks();
    }

    // ③ 非滚动控件 ⇒ axes=0（不给 IScrollProvider）
    public function testNonScrollWidgetHasNoAxis(): void
    {
        $n = $this->scrollNodeOf($this->lay(Button::make('保存')));
        check('滚动语义 · 非滚动控件 ⇒ axes=0', $n === null, 'sawScrollNode=' . ($n === null ? 'no' : 'yes'));
        $this->flushChecks();
    }

    // ④ 滚动后重建 ⇒ offset 反映新位置（构建期现读，不吃旧缓存）
    public function testOffsetReflectsAfterScroll(): void
    {
        $ctrl = ScrollController::make();
        $el = $this->lay(ScrollView::make($this->tallContent(10))->controller($ctrl));
        $before = $this->scrollNodeOf($el);
        $ctrl->jumpTo(120.0);
        $after = $this->scrollNodeOf($el);

        check(
            '滚动语义 · 滚动后重建 ⇒ offset 跟随（120）',
            $before !== null && $after !== null
                && $before['v'] === 0.0 && abs($after['v'] - 120.0) < 1.0,
            json_encode(['before' => $before, 'after' => $after]),
        );
        $this->flushChecks();
    }

    // ⑤ 动作：纵向 50% ⇒ 偏移落到 max/2；横向请求落到纵向容器 ⇒ 拒绝
    public function testApplicationAppliesScrollPercent(): void
    {
        $ctrl = ScrollController::make();
        $app = new class extends \Drift\App\Application {
            private Widget $testRoot;

            public function setRoot(Widget $widget): void
            {
                $this->testRoot = $widget;
            }

            public function buildRoot(): Widget
            {
                return $this->testRoot;
            }
        };
        $app->setRoot(ScrollView::make($this->tallContent(10))->controller($ctrl));
        $tight = BoxConstraints::tight(new Size(320.0, 240.0));
        $probe = new \Drift\Dev\Smoke\Frame\SurfaceProbe();
        $probe->resize(320, 240, 1.0);
        $app->attach($probe, $tight);

        $seen = [];
        $app->setSemanticsSink(static function (array $nodes) use (&$seen): void {
            $seen = $nodes;
        });
        $app->frame(0.0, $tight);

        // ★ 从**载荷**里取 id（不是数组下标）：下标会随增删漂移，平台回的也是 id。
        $id = 0;
        foreach ($seen as $n) {
            if (($n['role'] ?? '') === SemanticsRole::Scroll->value) {
                $id = (int) ($n['id'] ?? 0);
            }
        }
        check('滚动语义 · 前置：语义树里有 scroll 节点', $id > 0, 'id=' . $id);
        if ($id <= 0) {
            $this->flushChecks();

            return;
        }

        $max = $ctrl->maxOffset();
        check(
            '滚动语义 · setSemanticsScroll(纵 50%) ⇒ offset=max/2',
            $app->setSemanticsScroll($id, -1.0, 50.0) === true
                && $max > 0.0 && abs($ctrl->offset() - $max / 2.0) < 1.0,
            'offset=' . $ctrl->offset() . ' max=' . $max,
        );
        check(
            '滚动语义 · 横向请求落到纵向容器 ⇒ false（不假装成功）',
            $app->setSemanticsScroll($id, 50.0, -1.0) === false,
        );

        $this->flushChecks();
    }

    /**
     * ★ 表格 / 多行框也报滚动（A155）：`scrollAxes != 0` 才是 `IScrollProvider` 的开关，
     *   与角色无关。这两个容器一直持有绝对偏移，却只实现了 `Scrollable` ⇒ 读屏把它们
     *   当"不可滚的普通容器"，拖不动、也不报进度。
     */
    public function testTableReportsScrollDataPlane(): void
    {
        $rows = [];
        for ($i = 1; $i <= 100; ++$i) {
            $rows[] = ['id' => $i, 'name' => '用户 ' . $i];
        }

        $table = Table::make([
            TableColumn::make('id', 'ID')->field('id')->width(TableColumnWidth::fixed(300.0)),
            TableColumn::make('name', '姓名')->field('name')->width(TableColumnWidth::fixed(300.0)),
        ], $rows)
            ->keyOf(static fn(array $row): int => (int) $row['id'])
            ->rowHeight(40.0)
            ->headerHeight(32.0);

        $n = $this->anyScrollNodeOf($this->lay($table));
        check(
            '滚动语义 · 表格 ⇒ axes=3（双轴）/ vmax=3792 / hmax>0（宽表横向也能滚）/ 视口高=行区 208',
            $n !== null && $n['axes'] === 3
                && abs($n['vmax'] - 3792.0) < 1.0 && $n['hmax'] > 0.0
                && abs($n['vh'] - 208.0) < 1.0,
            json_encode($n),
        );
        $this->flushChecks();
    }

    public function testTextAreaReportsScrollDataPlane(): void
    {
        $lines = [];
        for ($i = 0; $i < 40; ++$i) {
            $lines[] = 'line ' . $i;
        }

        $n = $this->anyScrollNodeOf($this->lay(
            TextArea::make()->value(implode("\n", $lines))->lines(5),
        ));
        check(
            '滚动语义 · 多行框 ⇒ axes=2 / vmax>0（内容比 5 行长）',
            $n !== null && $n['axes'] === 2 && $n['vmax'] > 0.0,
            json_encode($n),
        );
        $this->flushChecks();
    }

    /**
     * 表格的**横向**动作：宽表横向也报可滚，`setSemanticsScroll(h, -1)` 落到 `offsetX`。
     * ★ 反例：单轴表达（旧形态）下横向请求被当成"不可滚"拒绝，读屏用户拖不动宽表。
     */
    public function testTableAppliesHorizontalScrollPercent(): void
    {
        $rows = [];
        for ($i = 1; $i <= 100; ++$i) {
            $rows[] = ['id' => $i, 'name' => '用户 ' . $i];
        }

        $table = Table::make([
            TableColumn::make('id', 'ID')->field('id')->width(TableColumnWidth::fixed(300.0)),
            TableColumn::make('name', '姓名')->field('name')->width(TableColumnWidth::fixed(300.0)),
        ], $rows)
            ->keyOf(static fn(array $row): int => (int) $row['id'])
            ->rowHeight(40.0)
            ->headerHeight(32.0);

        $app = new class extends \Drift\App\Application {
            private Widget $testRoot;

            public function setRoot(Widget $widget): void
            {
                $this->testRoot = $widget;
            }

            public function buildRoot(): Widget
            {
                return $this->testRoot;
            }
        };
        $app->setRoot($table);
        $tight = BoxConstraints::tight(new Size(320.0, 240.0));
        $probe = new \Drift\Dev\Smoke\Frame\SurfaceProbe();
        $probe->resize(320, 240, 1.0);
        $app->attach($probe, $tight);

        $seen = [];
        $app->setSemanticsSink(static function (array $nodes) use (&$seen): void {
            $seen = $nodes;
        });
        $app->frame(0.0, $tight);

        $id = 0;
        $hmax = 0.0;
        foreach ($seen as $n) {
            // 按 `scrollAxes != 0` 找，不按角色：表格的 role 是 DataGrid，不是 Scroll。
            if (((int) ($n['scrollAxes'] ?? 0)) === 0) {
                continue;
            }
            $id = (int) ($n['id'] ?? 0);
            $hmax = (float) ($n['scrollMaxH'] ?? 0.0);
        }

        check(
            '滚动语义 · 前置：表格的横向也有可滚空间（hmax>0）',
            $id > 0 && $hmax > 0.0,
            'id=' . $id . ' hmax=' . $hmax,
        );
        if ($id <= 0 || $hmax <= 0.0) {
            $this->flushChecks();

            return;
        }

        $el = $app->root();
        $state = $el === null ? null : \findElement(
            $el,
            static fn(Element $e): bool => $e instanceof \Drift\Widget\StatefulElement
                && $e->state() instanceof \Drift\Widget\Table\TableState,
        );
        $tableState = $state instanceof \Drift\Widget\StatefulElement ? $state->state() : null;

        check(
            '滚动语义 · 表格 setSemanticsScroll(横 50%) ⇒ offsetX=hmax/2',
            $app->setSemanticsScroll($id, 50.0, -1.0) === true
                && $tableState instanceof \Drift\Widget\Table\TableState
                && abs(($tableState->offsetOn(\Drift\Geometry\Axis::Horizontal) ?? -1.0) - $hmax / 2.0) < 1.0,
            'offsetX=' . ($tableState instanceof \Drift\Widget\Table\TableState
                ? (string) ($tableState->offsetOn(\Drift\Geometry\Axis::Horizontal) ?? -1.0) : -1.0) . ' hmax=' . $hmax,
        );

        $this->flushChecks();
    }
}
