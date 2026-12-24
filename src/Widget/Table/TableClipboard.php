<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

/**
 * 表格剪贴板纯函数：选区 ⇒ TSV / 待清格 / 行序列 / 落点，以及 TSV ⇒ 矩形。
 *
 * 控件不写剪贴板也不写数据：这里只把"选了什么、从哪开始"算清楚交出去（A102）。
 * 无状态、无副作用，可单测；状态机只负责递 `TableSpec` 与 `TableSelection`。
 *
 * @internal 应用只认 `Table`
 */
final class TableClipboard
{
    /**
     * 选区 ⇒ TSV（行 `\n`、格 `\t`）。
     *
     * ★ 范围是选区的**包围盒**：从最左被选中的列起到最右，不补到表首也不补到表尾。
     *   补齐（从第 0 列起）会让"只选 `name` 列"输出的第 1 格是空串，而粘贴按
     *   `onPaste` 的列偏移落到光标列 ⇒ 复制再粘一次就把 `name` 写成空串了。
     */
    public static function selectionAsTsv(TableSpec $spec, TableSelection $selection): string
    {
        $rows = self::coveredCells($spec, $selection);
        if ($rows === []) {
            return '';
        }

        $first = $rows[0][2];
        $from = $first[0];
        $to = $first[\count($first) - 1];
        foreach ($rows as [, , $cols]) {
            $from = \min($from, $cols[0]);
            $to = \max($to, $cols[\count($cols) - 1]);
        }

        $columns = $spec->columns;
        $model = $spec->model;
        $lines = [];
        foreach ($rows as [$index, , $cols]) {
            $row = $model->rowAt($index);
            $text = [];
            foreach ($cols as $j) {
                $text[$j] = $columns[$j]->copyTextOf($row, $index);
            }

            $cells = [];
            for ($j = $from; $j <= $to; $j++) {
                $cells[] = $text[$j] ?? '';
            }
            $lines[] = \implode("\t", $cells);
        }

        return \implode("\n", $lines);
    }

    /**
     * TSV ⇒ HTML 片段（`<table>`）—— 与 `selectionAsTsv()` 配对的剪贴板多格式输出。
     *
     * ★ 只能从 TSV 反推网格：TSV 协议里没有列头/列类型，所以全是 `<td>`（不猜 `<th>`）。
     *   要 `<th>` 由应用按自己的列定义拼；这里给"贴进 Excel / Word / 浏览器"能识成表的通用形态。
     * ★ 换行归一（`\r\n` / 孤立 `\r` ⇒ `\n`），末尾最多剥一个 `\n`：Excel 复制出的 TSV
     *   以 `\r\n` 结尾，不剥会多出一个空 `<tr>` 幽灵行。
     */
    public static function tsvToHtml(string $tsv): string
    {
        if ($tsv === '') {
            return '';
        }
        $normalized = \str_replace("\r", "\n", \str_replace("\r\n", "\n", $tsv));
        if (\substr($normalized, -1) === "\n") {
            $normalized = \substr($normalized, 0, -1);
        }
        if ($normalized === '') {
            return '';
        }
        $rows = [];
        foreach (\explode("\n", $normalized) as $line) {
            $cells = [];
            foreach (\explode("\t", $line) as $cell) {
                $cells[] = '<td>' . self::escapeHtml($cell) . '</td>';
            }
            $rows[] = '<tr>' . \implode('', $cells) . '</tr>';
        }

        return '<table>' . \implode('', $rows) . '</table>';
    }

    private static function escapeHtml(string $text): string
    {
        return \str_replace(
            ['&', '<', '>', '"'],
            ['&amp;', '&lt;', '&gt;', '&quot;'],
            $text,
        );
    }

    /**
     * 选区覆盖的格，按行分组（`rowKey => list<colKey>`）—— `onCut` 的第二参。
     *
     * @return array<string|int, list<string>>
     */
    public static function selectedCellKeys(TableSpec $spec, TableSelection $selection): array
    {
        $cells = [];
        foreach (self::coveredCells($spec, $selection) as [, $rowKey, $cols]) {
            $keys = [];
            foreach ($cols as $j) {
                $keys[] = $spec->columnKeyList[$j];
            }
            $cells[$rowKey] = $keys;
        }

        return $cells;
    }

    /**
     * 选区覆盖到的格（按模型行序）：`[行下标, 行 key, 被覆盖的列下标列表]`。
     * 两个导出函数共用它 ⇒ 哪些格算"被选中"只有一处判据。
     *
     * @return list<array{0: int, 1: string|int, 2: list<int>}>
     */
    private static function coveredCells(TableSpec $spec, TableSelection $selection): array
    {
        if (!$spec->hasIdentity || $spec->columns === []) {
            return [];
        }

        $colKeys = $spec->columnKeyList;
        $model = $spec->model;
        $count = $model->rowCount();
        $rows = [];
        for ($index = 0; $index < $count; $index++) {
            $rowKey = $model->rowKey($index);
            if (!$selection->has($rowKey)) {
                continue;
            }

            $cols = [];
            foreach ($colKeys as $j => $colKey) {
                if ($selection->covers($rowKey, $colKey)) {
                    $cols[] = $j;
                }
            }

            if ($cols !== []) {
                $rows[] = [$index, $rowKey, $cols];
            }
        }

        return $rows;
    }

    /**
     * 某一格的扩选锚点（行 key + 列 key；整行行为下 `col` 恒 `null`）。
     *
     * 只服务 `Shift+方向键` / Shift+点 —— 粘贴另有落点（`pasteAnchor()`），别互相借。
     * 下标直接问模型 / 列表，不再摊平整份行序（大表点击 O(1)）。
     *
     * @return array{row: string|int, col: ?string}|null
     */
    public static function anchorAt(TableSpec $spec, int $row, int $col): ?array
    {
        if (!$spec->hasIdentity || $row < 0 || $row >= $spec->model->rowCount()) {
            return null;
        }

        $rowKey = $spec->model->rowKey($row);

        if ($spec->selectionBehavior === TableSelectionBehavior::Rows) {
            return ['row' => $rowKey, 'col' => null];
        }

        $column = $spec->columns[$col] ?? null;
        if ($column === null) {
            return null;
        }

        return ['row' => $rowKey, 'col' => $column->keyName()];
    }

    /**
     * 粘贴的落点：**光标格**（行 key + 列 key），不借扩选锚点。
     *
     * ★ 粘贴是"从眼前这一格开始"，与 Shift 扩选无关：锚点只在扩选时才有意义，
     *   借它会让纯键盘路径粘在旧格，且整行行为下锚点的列恒 `null`（列落点丢失）。
     * ★ 光标在表头 ⇒ `null`：表头不是数据格，没有合法落点就别吃这个键。
     *
     * @return array{row: string|int, col: ?string}|null
     */
    public static function pasteAnchor(TableSpec $spec, int $focusedRow, int $focusedCol, ?int $headerCol): ?array
    {
        if ($headerCol !== null || !$spec->hasIdentity
            || $focusedRow < 0 || $focusedRow >= $spec->model->rowCount()) {
            return null;
        }

        $column = $spec->columns[$focusedCol] ?? null;
        if ($column === null) {
            return null;
        }

        return ['row' => $spec->model->rowKey($focusedRow), 'col' => $column->keyName()];
    }

    /**
     * TSV ⇒ 矩形（行 `\n`、格 `\t`）。`\r\n` 归一成 `\n`，末尾换行不产生空行。
     *
     * @return list<list<string>>
     */
    public static function parseTsv(string $text): array
    {
        $normalized = \rtrim(\str_replace("\r\n", "\n", $text), "\n");
        if ($normalized === '') {
            return [];
        }

        $block = [];
        foreach (\explode("\n", $normalized) as $line) {
            $block[] = \explode("\t", $line);
        }

        return $block;
    }
}
