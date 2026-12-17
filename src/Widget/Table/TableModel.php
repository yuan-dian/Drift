<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

/**
 * 表格的**数据源**：行数 / 行身份 / 原始行。
 *
 * 对标 Qt 的 `QAbstractItemModel`、Swing 的 `TableModel`、GTK 的 `GListModel`、
 * Flutter 的 `DataTableSource`：数据是"可复用、可假造、会演化（树形表 / 懒加载）"的
 * 东西，归模型对象；事件是一次性反应，留在 `Table` 的闭包上。
 *
 * ★ 最简单的实现是 `ArrayTableModel`（数组行 + 字段名）—— 传数组行时框架自动用它，
 *   不需要自己写模型。
 * ★ 行身份（`rowKey()`）是选择集 / 列宽覆盖 / Shift 锚点的唯一身份：同一行在
 *   重排、过滤、换页后必须返回同一个 key，否则选中会指向另一行。
 *
 * @api
 */
interface TableModel
{
    public function rowCount(): int;

    /** 第 `$index` 行的身份（字符串或整数） */
    public function rowKey(int $index): string|int;

    /** 第 `$index` 行的原始数据（`field()` 列与 `cell()` 闭包收到的就是它） */
    public function rowAt(int $index): mixed;
}
