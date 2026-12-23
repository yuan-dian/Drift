<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

use Drift\Input\PointerEvent;

/**
 * `TableBuilder` 与 `TableState` 之间的窄口（渲染外置，A268）。
 *
 * 渲染只看快照（`TableSpec` + `TableGeometry`），只回发事件：
 * - 查询（`hoverKey()` / `dragRowSpan()` / `editingDraft()` …）拿本帧要画的交互态；
 * - 回发（`rowPointer()` / `headerPointer()` / `resizePointer()` …）把指针交回状态机。
 *
 * ★ 不把整个 `TableState` 递给 Builder：Builder 只认这张口，状态机内部字段
 *   怎么拆都影响不到渲染层。
 *
 * @internal 应用只认 `Table`
 */
interface TableHost
{
    public function hasFocus(): bool;

    /** @return array{row: int, col: int} 光标格下标（即使表空也返回夹取后的下标） */
    public function cursorPosition(): array;

    public function headerFocusedColumn(): ?int;

    /** 鼠标悬停的行 key（纯 UI 态；没人从外部读写它） */
    public function hoverKey(): string|int|null;

    /**
     * 拖动中的行区间（闭区间；`null` = 没在拖）—— 整行选择行为的底色用。
     *
     * @return array{0: int, 1: int}|null
     */
    public function dragRowSpan(): ?array;

    /**
     * 拖动中的格矩形（闭区间；`null` = 没在拖）—— 格级选择行为的底色用。
     *
     * @return array{rowLow: int, rowHigh: int, colLow: int, colHigh: int}|null
     */
    public function dragCellRange(): ?array;

    /** 这条列分割线该高亮吗（悬停或正在拖它） */
    public function dividerHighlighted(string $columnKey): bool;

    /**
     * 当前编辑中的格（渲染原地编辑器用；`null` = 没在编辑）。
     *
     * @return array{row: string|int, col: string, text: string, caret: int, selectionStart: int, selectionEnd: int}|null
     */
    public function editingDraft(): ?array;

    /** 行容器的指针事件（点击交 `noteRowTap()`，拖动框选在这里收） */
    public function rowPointer(mixed $row, int $index, PointerEvent $event): void;

    /** 行悬停进/出（`$index` = 该行的绝对行号，供 `RenderTable` 就地重绘底色） */
    public function rowHover(string|int $key, int $index, bool $entered): void;

    /** 表头格被按下（排序点击，指针与键盘共用） */
    public function headerPointer(TableColumn $column, int $columnIndex, bool $shift): void;

    /** 鼠标停到 / 离开某列的分割线 */
    public function dividerHover(string $key, bool $entered): void;

    /** 列宽手柄的指针事件（按下 / 拖动 / 抬起） */
    public function resizePointer(TableColumn $column, float $width, PointerEvent $event): void;
}
