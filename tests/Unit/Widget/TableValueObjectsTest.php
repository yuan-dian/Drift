<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Widget\Table\ArrayTableModel;
use Drift\Widget\Table\Table;
use Drift\Widget\Table\TableClipboard;
use Drift\Widget\Table\TableColumn;
use Drift\Widget\Table\TableColumnDrag;
use Drift\Widget\Table\TableCursor;
use Drift\Widget\Table\TableEditSession;
use Drift\Widget\Table\TableRowDrag;
use Drift\Widget\Table\TableSelection;
use Drift\Widget\Table\TableSelectionBehavior;
use PHPUnit\Framework\TestCase;

/**
 * A268 拆出的交互值对象 / 纯函数 / 数据源模型：边界状态机直测。
 *
 * 行为级测试只证"整表点下去结果对"；这里钉住值对象自己的不变式与不踩的坑
 * （阈值、夹取、hover 离开顺序、key 身份比较、TSV 归一）。
 */
final class TableValueObjectsTest extends TestCase
{
    public function testCursorPlaceClampsAndKeepsHeaderInvariant(): void
    {
        $cursor = new TableCursor();
        $cursor->place(5, 9, null, 3, 2);

        self::assertSame(2, $cursor->row());
        self::assertSame(1, $cursor->col());
        self::assertNull($cursor->headerCol());
        self::assertSame(['row' => 2, 'col' => 1], $cursor->position());

        // 表头：headerCol 非 null ⇒ col 一起钉住
        $cursor->place(1, 0, 9, 3, 2);
        self::assertSame(1, $cursor->headerCol());
        self::assertSame(1, $cursor->col());
        self::assertSame(1, $cursor->row());

        // 列删光 ⇒ 表头状态失效（但列下标仍夹到 0）
        $cursor->place(1, 0, 1, 3, 0);
        self::assertNull($cursor->headerCol());
        self::assertSame(0, $cursor->col());

        self::assertSame(0, TableCursor::clamp(5, 0));
        self::assertSame(0, TableCursor::clamp(-3, 4));
    }

    public function testRowDragSlopAndRanges(): void
    {
        $drag = new TableRowDrag();
        self::assertFalse($drag->active());
        self::assertNull($drag->rowSpan());
        self::assertNull($drag->cellRange());

        $drag->begin(2, 1, 0.0, 100.0);
        self::assertTrue($drag->active());
        // 阈值内 ⇒ 仍是点击，不进入拖动
        self::assertFalse($drag->extend(3, 1, 0.0, 103.0));
        self::assertFalse($drag->dragging());

        self::assertTrue($drag->extend(3, 1, 0.0, 110.0));
        self::assertTrue($drag->dragging());
        self::assertFalse($drag->extend(3, 1, 0.0, 111.0)); // 同一格不重复标脏

        self::assertTrue($drag->extend(1, 2, 0.0, 50.0));
        self::assertSame([1, 2], $drag->rowSpan());
        self::assertSame(
            ['rowLow' => 1, 'rowHigh' => 2, 'colLow' => 1, 'colHigh' => 2],
            $drag->cellRange(),
        );

        // 同行内横拖（y 不动）也必须起拖：格级选择的主手势
        $flat = new TableRowDrag();
        $flat->begin(0, 0, 10.0, 50.0);
        self::assertTrue($flat->extend(0, 3, 60.0, 50.0));
        self::assertSame(
            ['rowLow' => 0, 'rowHigh' => 0, 'colLow' => 0, 'colHigh' => 3],
            $flat->cellRange(),
        );

        [$anchor, $to] = $drag->end();
        self::assertSame(['row' => 2, 'col' => 1], $anchor);
        self::assertSame(['row' => 1, 'col' => 2], $to);
        self::assertFalse($drag->active());
        self::assertSame([null, null], $drag->end());

        // 纯点击（没拖过）⇒ 交出锚点与 null，没有要报的区间
        $drag->begin(0, 0, 0.0, 10.0);
        self::assertSame([['row' => 0, 'col' => 0], null], $drag->end());

        // cancel 清干净
        $drag->begin(1, 0, 0.0, 0.0);
        $drag->extend(2, 0, 0.0, 9.0);
        $drag->cancel();
        self::assertFalse($drag->active());
        self::assertNull($drag->rowSpan());
    }

    public function testColumnDragHoverAndResize(): void
    {
        $drag = new TableColumnDrag();

        self::assertTrue($drag->noteHover('a', true));
        self::assertFalse($drag->noteHover('a', true));
        // 别的列的"离开"不该清掉当前悬停列（快速划过时顺序不保证）
        self::assertFalse($drag->noteHover('b', false));
        self::assertSame('a', $drag->hoverKey());
        self::assertTrue($drag->highlighted('a'));

        self::assertTrue($drag->noteHover('a', false));
        self::assertFalse($drag->highlighted('a'));
        self::assertFalse($drag->noteHover('a', false));

        // 纯点一下手柄（没拖动）⇒ 结束时不产生上报
        $drag->beginResize('a', 100.0, 80.0);
        self::assertTrue($drag->resizing());
        self::assertTrue($drag->highlighted('a'));
        self::assertNull($drag->endResize());
        self::assertFalse($drag->resizing());
        self::assertFalse($drag->highlighted('a'));
        self::assertNull($drag->endResize());

        // 拖动过 ⇒ 结束时交最后宽度
        $drag->beginResize('a', 100.0, 80.0);
        $drag->noteWidth(96.0);
        self::assertTrue($drag->moved());
        self::assertSame(96.0, $drag->endResize());
        self::assertFalse($drag->moved());
    }

    public function testEditSessionStartPendingMatchesAndClear(): void
    {
        $session = new TableEditSession();
        self::assertFalse($session->isEditing());
        self::assertNull($session->pending());
        self::assertFalse($session->matches(7, 'name'));

        $session->start(['row' => 7, 'col' => 'name'], 'hello', null);
        self::assertTrue($session->isEditing());
        self::assertSame('hello', $session->draft()?->text());
        self::assertTrue($session->matches(7, 'name'));
        self::assertFalse($session->matches('7', 'name')); // 类型严格：int 7 ≠ string '7'
        self::assertFalse($session->matches(7, 'age'));

        $pending = $session->pending();
        self::assertSame(['row' => 7, 'col' => 'name'], $pending[0]);
        self::assertSame('hello', $pending[1]);
        self::assertFalse($pending[2]);

        $draft = $session->draft();
        self::assertNotNull($draft);
        $draft->moveCaretToEnd();
        $draft->insert('!');
        $pending = $session->pending();
        self::assertSame('hello!', $pending[1]);
        self::assertTrue($pending[2]);

        $session->setTextDragging(true);
        self::assertTrue($session->textDragging());
        $session->clear();
        self::assertFalse($session->isEditing());
        self::assertFalse($session->textDragging());
        self::assertNull($session->pending());

        // 带插入符起步 ⇒ 插入符落在指定偏移
        $session->start(['row' => 1, 'col' => 'a'], 'hello', 2);
        self::assertSame(2, $session->draft()?->caretOffset());
    }

    public function testClipboardTsvAndAnchors(): void
    {
        self::assertSame([], TableClipboard::parseTsv(''));
        self::assertSame([['only']], TableClipboard::parseTsv('only'));
        self::assertSame([['a', 'b'], ['c', 'd']], TableClipboard::parseTsv("a\tb\r\nc\td\n"));

        $columns = [
            TableColumn::make('id', 'ID')->field('id'),
            TableColumn::make('name', 'Name')->field('name'),
            TableColumn::make('city', 'City')->field('city'),
        ];
        $rows = [
            ['id' => 1, 'name' => 'Ann', 'city' => 'SZ'],
            ['id' => 2, 'name' => 'Bob', 'city' => 'SH'],
        ];
        $rowsSpec = Table::make($columns, $rows)->keyField('id')->toSpec();
        $cellsSpec = Table::make($columns, $rows)->keyField('id')
            ->selectionBehavior(TableSelectionBehavior::Cells)
            ->toSpec();

        // 整行行为：整行选区 ⇒ 全列 TSV
        self::assertSame(
            "1\tAnn\tSZ\n2\tBob\tSH",
            TableClipboard::selectionAsTsv($rowsSpec, TableSelection::of([1, 2])),
        );
        // 格级行为：矩形按最左到最右列出 TSV
        self::assertSame(
            "Ann\tSZ\nBob\tSH",
            TableClipboard::selectionAsTsv($cellsSpec, TableSelection::ofCells([1, 2], ['name', 'city'])),
        );
        self::assertSame(
            "SZ\nSH",
            TableClipboard::selectionAsTsv($cellsSpec, TableSelection::ofCells([1, 2], ['city'])),
        );
        self::assertSame(
            [1 => ['name', 'city']],
            TableClipboard::selectedCellKeys($cellsSpec, TableSelection::ofCells([1], ['name', 'city'])),
        );

        // 锚点：Rows 行为下 col 恒 null；Cells 行为带列 key；越界 ► null
        self::assertSame(['row' => 2, 'col' => null], TableClipboard::anchorAt($rowsSpec, 1, 2));
        self::assertSame(['row' => 2, 'col' => 'city'], TableClipboard::anchorAt($cellsSpec, 1, 2));
        self::assertNull(TableClipboard::anchorAt($rowsSpec, 9, 0));
        self::assertNull(TableClipboard::anchorAt($cellsSpec, 1, 9));

        // 粘贴落点：表头 / 越界 ⇒ null；否则光标格
        self::assertNull(TableClipboard::pasteAnchor($rowsSpec, 1, 2, 0));
        self::assertNull(TableClipboard::pasteAnchor($rowsSpec, 9, 2, null));
        self::assertSame(['row' => 2, 'col' => 'city'], TableClipboard::pasteAnchor($rowsSpec, 1, 2, null));
    }

    public function testArrayTableModelSupportsArrayAndObjectRows(): void
    {
        $model = new ArrayTableModel([
            ['id' => 1, 'name' => 'a'],
            ['id' => 'x', 'name' => 'b'],
        ], 'id');

        self::assertSame(2, $model->rowCount());
        self::assertSame(1, $model->rowKey(0));
        self::assertSame('x', $model->rowKey(1));
        self::assertSame(['id' => 1, 'name' => 'a'], $model->rowAt(0));
        self::assertNull($model->rowAt(9));

        $obj = (object)['id' => 5, 'name' => 'c'];
        $model = new ArrayTableModel([$obj], 'id');
        self::assertSame(5, $model->rowKey(0));
        self::assertSame($obj, $model->rowAt(0));
    }

    public function testSpecPrecomputesColumnFactsAndSelectionQueriesStayTypeStrict(): void
    {
        $columns = [
            TableColumn::make('a', 'A')->field('a')->sortable()->editable(),
            TableColumn::make('b', 'B')->field('b')->resizable(),
        ];
        $spec = Table::make($columns, [['a' => 1, 'b' => 2]])->keyField('id')->toSpec();

        self::assertSame([0], $spec->sortableColumns);
        self::assertTrue($spec->hasEditableColumn);
        self::assertSame(['a' => 0, 'b' => 1], $spec->columnKeys);
        self::assertSame(['a', 'b'], $spec->columnKeyList);
        self::assertTrue($spec->interactive());

        $display = Table::make(
            [TableColumn::make('a', 'A')->field('a')],
            [['a' => 1]],
        )->keyField('id')->toSpec();
        self::assertFalse($display->interactive());
        self::assertSame([], $display->sortableColumns);

        // 选区命中：int / string key 严格分开；格子带列端点
        $selection = TableSelection::of([7, '7']);
        self::assertTrue($selection->has(7));
        self::assertTrue($selection->has('7'));
        self::assertFalse($selection->has(8));

        $cells = TableSelection::ofCells([1, '1'], ['name']);
        self::assertTrue($cells->covers(1, 'name'));
        self::assertTrue($cells->covers('1', 'name'));
        self::assertFalse($cells->covers(1, 'age'));
        self::assertFalse($cells->covers(2, 'name'));
    }
}
