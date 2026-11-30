<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

/**
 * `TableState` 的选区面：Shift+方向键 / Ctrl+A / Ctrl+C / Ctrl+V（格级矩形）。
 *
 * 三条入口（点击 / 拖动 / 键盘）都过 `TableGridPicker`，这里只递行序列并交出结果 ——
 * 选择集本身住 `TableSelection`（应用持有），本 trait 只碰**锚点**这一个状态。
 *
 * ★ 宿主契约（都在 `TableState` 上，本 trait 不自己声明）：
 *   - 字段 `$anchor`（点击语义的锚点，存 key）、`$focusedRow` / `$focusedCol`（光标格下标）；
 *   - `view()`（取 `Table` 的配置面：选择集 / 模式 / 行为 / 行列表 / 列列表 / 回调）。
 *   全是同一个类展开后的私有访问 —— 单宿主 trait 不设 abstract 钩子，
 *   那只会把同一份签名抄两遍。
 */
trait TableStateSelection
{
    /** `Shift+方向键`：从锚点扩到目标格并上报。首次进来先把锚点落成**移动之前**的光标格 */
    private function extendSelectionByKeyboard(int $row, int $col): void
    {
        $view = $this->view();
        $selection = $view->selectionSet();
        if ($selection === null) {
            return;
        }

        if ($this->anchor === null) {
            $this->anchor = $this->anchorAt($this->focusedRow, $this->focusedCol);
            if ($this->anchor === null) {
                return;
            }
        }

        $picked = TableGridPicker::pick(
            $selection,
            $this->rowKeysSnapshot(),
            $this->colKeysSnapshot(),
            $row,
            $col,
            $view->selectionModeValue(),
            $view->selectionBehaviorValue(),
            $this->anchor,
            false,
            true,
        );

        // Shift 不挪锚点（picker 返回的就是旧锚点；这里写回是为了"首次落锚"那条）
        $this->anchor = $picked[1];

        $view->selectionChangeHandler()?->__invoke($picked[0]);
    }

    /** `Ctrl+A`：整表全选。结果与当前都是空 ⇒ 不通知（空表连按十次不该产生十次 `setState`） */
    private function selectAll(): void
    {
        $view = $this->view();
        $selection = $view->selectionSet();
        if ($selection === null) {
            return;
        }

        $next = TableGridPicker::selectAll(
            $this->rowKeysSnapshot(),
            $this->colKeysSnapshot(),
            $view->selectionBehaviorValue(),
        );

        if ($next->isEmpty() && $selection->isEmpty()) {
            return;
        }

        // 全选之后没有"起点"：下一次 Shift+点 应该重新落锚，而不是从某个角落扩
        $this->anchor = null;

        $view->selectionChangeHandler()?->__invoke($next);
    }

    /**
     * `Ctrl+C`：把选区拼成 TSV 交给应用。返回 `true` = 吃掉了这个键。
     *
     * 没声明 `onCopy()` 或选区为空 ⇒ `false`（键放行给应用；"没反应"正是用户预期）。
     */
    private function copySelection(): bool
    {
        $view = $this->view();
        $copy = $view->copyHandler();
        if ($copy === null) {
            return false;
        }

        $selection = $view->selectionSet();
        if ($selection === null || $selection->isEmpty()) {
            return false;
        }

        $copy($this->selectionAsTsv($selection));

        return true;
    }

    /**
     * `Ctrl+X`：与 C 同源（同一份选区 → TSV），但另交一份待清格身份。
     * 控件不写剪贴板也不写数据，应用拿 TSV + `rowKey => list<colKey>` 自己清。
     * 没声明 `onCut()` 或选区为空 ⇒ `false`（键放行）。
     */
    private function cutSelection(): bool
    {
        $view = $this->view();
        $cut = $view->cutHandler();
        if ($cut === null) {
            return false;
        }

        $selection = $view->selectionSet();
        if ($selection === null || $selection->isEmpty()) {
            return false;
        }

        $cut($this->selectionAsTsv($selection), $this->selectedCellKeys($selection));

        return true;
    }

    /**
     * 选区覆盖的格，按行分组（`rowKey => list<colKey>`）—— `onCut` 的第二参。
     * 判据与 `selectionAsTsv()` 同源（都走 `covers()`），只是各遍历一次。
     *
     * @return array<string|int, list<string>>
     */
    private function selectedCellKeys(TableSelection $selection): array
    {
        $view = $this->view();
        $columns = $view->columnList();
        $keyOf = $view->keyMapper();
        if ($keyOf === null || $columns === []) {
            return [];
        }

        $colKeys = [];
        foreach ($columns as $column) {
            $colKeys[] = $column->keyName();
        }

        $cells = [];
        foreach ($view->rowList() as $row) {
            $rowKey = $keyOf($row);
            if (!$selection->has($rowKey)) {
                continue;
            }

            $hit = [];
            foreach ($colKeys as $colKey) {
                if ($selection->covers($rowKey, $colKey)) {
                    $hit[] = $colKey;
                }
            }
            if ($hit !== []) {
                $cells[$rowKey] = $hit;
            }
        }

        return $cells;
    }

    /**
     * 选区 ⇒ TSV（行 `\n`、格 `\t`）。
     *
     * ★ 范围是选区的**包围盒**：从最左被选中的列起到最右，不补到表首也不补到表尾。
     *   补齐（从第 0 列起）会让"只选 `name` 列"输出的第 1 格是空串，而粘贴按
     *   `onPaste` 的列偏移落到光标列 ⇒ 复制再粘一次就把 `name` 写成空串了。
     *   整行选区（Rows）天然覆盖所有列，输出与补齐时逐字相同。
     * ★ 一行里一个选中格都没有 ⇒ 这一行不出（列被删掉、选区只剩它时会有这种行）。
     */
    private function selectionAsTsv(TableSelection $selection): string
    {
        $view = $this->view();
        $columns = $view->columnList();
        $keyOf = $view->keyMapper();
        if ($keyOf === null || $columns === []) {
            return '';
        }

        $colKeys = [];
        foreach ($columns as $column) {
            $colKeys[] = $column->keyName();
        }

        $rows = [];
        $from = null;
        $to = null;
        foreach ($view->rowList() as $index => $row) {
            $rowKey = $keyOf($row);
            if (!$selection->has($rowKey)) {
                continue;
            }

            $line = [];
            $any = false;
            foreach ($columns as $j => $column) {
                if (!$selection->covers($rowKey, $colKeys[$j])) {
                    $line[$j] = '';
                    continue;
                }

                $line[$j] = $column->copyTextOf($row, $index);
                $any = true;
                $from = $from === null ? $j : \min($from, $j);
                $to = $to === null ? $j : \max($to, $j);
            }

            if ($any) {
                $rows[] = $line;
            }
        }

        if ($from === null || $to === null) {
            return '';
        }

        $width = $to - $from + 1;
        $lines = [];
        foreach ($rows as $line) {
            $lines[] = \implode("\t", \array_slice($line, $from, $width));
        }

        return \implode("\n", $lines);
    }

    /**
     * 当前行序的 key 序列（`null` = 该行没有身份，不压缩）。不缓存：行序会随排序 /
     * 过滤变，缓存就要在每处变更点失效，那是"两个字段互相矛盾"的温床。
     *
     * @return list<string|int|null>
     */
    private function rowKeysSnapshot(): array
    {
        $keyOf = $this->view()->keyMapper();
        if ($keyOf === null) {
            return [];
        }

        $keys = [];
        foreach ($this->view()->rowList() as $row) {
            $keys[] = $keyOf($row);
        }

        return $keys;
    }

    /** @return list<string> */
    private function colKeysSnapshot(): array
    {
        $keys = [];
        foreach ($this->view()->columnList() as $column) {
            $keys[] = $column->keyName();
        }

        return $keys;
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
    private function pasteAnchor(): ?array
    {
        if ($this->headerCol !== null) {
            return null;
        }

        $rowKey = $this->rowKeysSnapshot()[$this->focusedRow] ?? null;
        $colKey = $this->colKeysSnapshot()[$this->focusedCol] ?? null;
        if ($rowKey === null || $colKey === null) {
            return null;
        }

        return ['row' => $rowKey, 'col' => $colKey];
    }

    /**
     * 某一格的扩选锚点（行 key + 列 key；整行行为下 `col` 恒 `null`）。
     *
     * 只服务 `Shift+方向键` / Shift+点 —— 粘贴另有落点（`pasteAnchor()`），别互相借。
     *
     * @return array{row: string|int, col: ?string}|null
     */
    private function anchorAt(int $row, int $col): ?array
    {
        $rowKey = $this->rowKeysSnapshot()[$row] ?? null;
        if ($rowKey === null) {
            return null;
        }

        if ($this->view()->selectionBehaviorValue() === TableSelectionBehavior::Rows) {
            return ['row' => $rowKey, 'col' => null];
        }

        $colKey = $this->colKeysSnapshot()[$col] ?? null;
        if ($colKey === null) {
            return null;
        }

        return ['row' => $rowKey, 'col' => $colKey];
    }

    /**
     * `Ctrl+V`：剪贴板 TSV 拆成矩形，从**光标格**起交给应用（A102）。
     *
     * 没声明 `onPaste()` / 剪贴板是空串 / 光标在表头 / 行没有身份 ⇒ `false`（键放行）。
     * 不裁剪也不校验块的大小 —— 越界与列映射是应用侧知识。
     */
    public function pasteText(string $text): bool
    {
        $view = $this->view();
        $handler = $view->pasteHandler();
        if ($handler === null || $text === '') {
            return false;
        }

        $anchor = $this->pasteAnchor();
        if ($anchor === null) {
            return false;
        }

        $handler(self::parseTsv($text), $anchor['row'], $anchor['col']);

        return true;
    }

    /**
     * TSV ⇒ 矩形（行 `\n`、格 `\t`）。`\r\n` 归一成 `\n`，末尾换行不产生空行。
     *
     * @return list<list<string>>
     */
    private static function parseTsv(string $text): array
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
