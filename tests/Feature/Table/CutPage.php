<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\Widget\BuildContext;
use Drift\Widget\Page;
use Drift\Widget\Table\Table;
use Drift\Widget\Table\TableColumn;
use Drift\Widget\Table\TableColumnWidth;
use Drift\Widget\Table\TableSelection;
use Drift\Widget\Table\TableSelectionBehavior;
use Drift\Widget\Widget;

/**
 * 最小"页面 + 非编辑态有选区的表格"。
 *
 * ★ 选区直接给 `ofCells([0, 1], ['id', 'name'])`：剪切的输入是选区，不必绕键盘建选区
 *   （Shift 扩选链路由 `KeyboardTest` 覆盖）。两条判据仍从真实键盘事件取证。
 * ★ `$withCut = false` 是对照组：不声明 `onCut()` 时必须原样放行 `Ctrl+X`。
 */
final class CutPage extends Page
{
    public CutSink $sink;

    public function __construct(private readonly bool $withCut = true)
    {
    }

    public function initState(): void
    {
        $this->sink = new CutSink();
    }

    public function build(BuildContext $ctx): Widget
    {
        $table = Table::make(self::columns(), Fixtures::rows(50))
            ->keyOf(static fn(array $row): int => $row['id'])
            ->rowHeight(Fixtures::ROW_H)
            ->headerHeight(Fixtures::HEADER_H)
            ->selection(TableSelection::ofCells([0, 1], ['id', 'name']))
            ->selectionBehavior(TableSelectionBehavior::Cells)
            ->onSelectionChange(static function (TableSelection $next): void {
                // 受控表要求"声明了 selection() 就得有它"；本页不落地选中集。
            })
            ->onCellEdit(static function (int $rowKey, string $column, string $value): void {
                // 同上：`editable()` 要求应用接住提交。
            });

        if ($this->withCut) {
            $table->onCut($this->sink->receive(...));
        }

        return $table;
    }

    /** @return list<TableColumn> */
    private static function columns(): array
    {
        return [
            TableColumn::make('id', 'ID')->field('id')->width(TableColumnWidth::fixed(60.0)),
            TableColumn::make('name', '姓名')->field('name')->editable()->width(TableColumnWidth::flex(2.0)),
            TableColumn::make('city', '城市')->field('city')->width(TableColumnWidth::flex(1.0)),
        ];
    }
}
