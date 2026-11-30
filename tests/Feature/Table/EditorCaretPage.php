<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\App\Application;
use Drift\Widget\Table\Table;
use Drift\Widget\Table\TableColumn;
use Drift\Widget\Table\TableColumnWidth;
use Drift\Widget\TextField;
use Drift\Widget\Widget;

/**
 * 编辑格定位夹具：**第一列就摆一个真输入框**（`cell()` + `TextField`），第二列可编辑。
 *
 * ★ 存在的唯一理由：`caretRect()` 曾经靠"表内第一个 `RenderTextField`"找编辑盒。
 *   应用完全可以在别的列放输入框，那时"第一个"是别人的盒 ⇒ IME 候选窗贴错格，
 *   画面错位、不报错、只有真机看图才发现。本夹具让第一列必先被 DFS 命中。
 *
 * @internal 测试夹具
 */
final class EditorCaretPage extends Application
{
    public function buildRoot(): Widget
    {
        return Table::make(
            [
                TableColumn::make('probe', '探针')
                    ->width(TableColumnWidth::fixed(100.0))
                    ->cell(static fn(mixed $row): Widget => TextField::make()),
                TableColumn::make('name', '姓名')
                    ->field('name')
                    ->width(TableColumnWidth::fixed(200.0))
                    ->editable(),
            ],
            [['id' => 1, 'name' => '甲']],
        )->keyOf(static fn(array $row): int => (int) $row['id'])
            ->rowHeight(Fixtures::ROW_H)
            ->headerHeight(Fixtures::HEADER_H)
            ->onCellEdit(static function (int $rowKey, string $column, string $value): void {
                // 判据只看几何，不落库
            });
    }
}
