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
 * 最小"页面 + 可粘贴表格"。
 *
 * ★ `selectionBehavior(Cells)`：整行行为下锚点的 `col` 恒 `null`，测不出"落在哪一格"。
 * ★ `$withPaste = false` 那一支是**对照组**：不声明 `onPaste()` 时必须原样放行 `Ctrl+V`，
 *   否则"控件偷偷吞键"这种坏实现也能让第一条绿。
 */
final class PastePage extends Page
{
    public PasteSink $sink;

    public function __construct(private readonly bool $withPaste = true)
    {
    }

    public function initState(): void
    {
        $this->sink = new PasteSink();
    }

    public function build(BuildContext $ctx): Widget
    {
        $table = Table::make(self::columns(), Fixtures::rows(50))
            ->keyOf(static fn(array $row): int => $row['id'])
            ->rowHeight(Fixtures::ROW_H)
            ->headerHeight(Fixtures::HEADER_H)
            ->selection(TableSelection::none())
            ->selectionBehavior(TableSelectionBehavior::Cells)
            ->onSelectionChange(static function (TableSelection $next): void {
                // 受控表要求"声明了 selection() 就得有它"（挂载期响亮失败）。
                // 本页只测粘贴，选中集不落地。
            })
            ->onCellEdit(static function (int $rowKey, string $column, string $value): void {
                // 同上：`editable()` 也要求应用接住提交，否则挂载期响亮失败。
            });

        if ($this->withPaste) {
            $table->onPaste($this->sink->receive(...));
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
