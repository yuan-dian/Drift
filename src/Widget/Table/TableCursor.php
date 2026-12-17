<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

/**
 * 表格光标（交互值对象）：`(row, col)` 下标 + 表头列下标。
 *
 * 光标答"眼睛在哪"，存**下标**不存 key（行序随排序 / 过滤变，光标要留在原位）；
 * 选择集才是身份，住 `TableSelection`。
 *
 * 不变式：`headerCol !== null ⇒ col === headerCol`；三字段只经 `place()` 写，
 * 每次写都一起夹到现存行列（列删光后焦点框不能消失而光标仍算在表头）。
 * 本对象不标脏、不认识 State —— 标脏由宿主决定：`settleGeometry()` 的 build 期
 * 夹取直接写字段，键盘 / 指针移动才 `setState()`。
 *
 * @internal 应用只认 `Table`
 */
final class TableCursor
{
    private int $row = 0;

    private int $col = 0;

    /**
     * 光标停表头时的列下标（`null` = 在数据行）。
     *
     * 不编码成 `row = -1`：该字段被十几处按行下标消费，哨兵值会静默算错；
     * 两字段互斥，非 null 即在表头。进表头不动 `$row`，出表头回同一行。
     */
    private ?int $headerCol = null;

    public function row(): int
    {
        return $this->row;
    }

    public function col(): int
    {
        return $this->col;
    }

    public function headerCol(): ?int
    {
        return $this->headerCol;
    }

    /** @return array{row: int, col: int} 光标格下标（即使表空也返回夹取后的下标） */
    public function position(): array
    {
        return ['row' => $this->row, 'col' => $this->col];
    }

    /**
     * 光标三元组 `(row, col, headerCol)` 的唯一写者。
     *
     * 夹到现存行列；`headerCol` 非 null 且还有列 ⇒ 进表头（列一起钉住），
     * 否则回行区。
     */
    public function place(int $row, int $col, ?int $headerCol, int $rows, int $cols): void
    {
        $this->row = self::clamp($row, $rows);
        $this->col = self::clamp($headerCol ?? $col, $cols);
        $this->headerCol = ($headerCol === null || $cols === 0) ? null : $this->col;
    }

    /** 夹到 `[0, count - 1]`；空表 ⇒ 0（与字段初值一致） */
    public static function clamp(int $value, int $count): int
    {
        return $count === 0 ? 0 : \max(0, \min($value, $count - 1));
    }
}
