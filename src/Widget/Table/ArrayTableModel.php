<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

use Drift\Errors;

/**
 * 数组 / 对象行 + 字段名的默认数据源。
 *
 * `Table::make($columns, $rows)->keyField('id')` 走它；不需要自己写模型。
 * 数组行按 `$row[$keyField]` 取身份，对象行按 `$row->{$keyField}` 取（公开属性）。
 *
 * @api
 */
final class ArrayTableModel implements TableModel
{
    /** @param list<mixed> $rows */
    public function __construct(
        private readonly array $rows,
        private readonly string $keyField,
    ) {
    }

    public function rowCount(): int
    {
        return \count($this->rows);
    }

    public function rowKey(int $index): string|int
    {
        $row = $this->rows[$index] ?? null;
        $key = null;

        if (\is_array($row)) {
            $key = $row[$this->keyField] ?? null;
        } elseif (\is_object($row)) {
            $key = $row->{$this->keyField} ?? null;
        }

        if (\is_int($key) || \is_string($key)) {
            return $key;
        }

        Errors::report(
            sprintf(
                'Table 第 %d 行取不到身份字段 "%s"（行类型 %s）。'
                . "\n" . '修法：确认 keyField() 指向存在且为 string|int 的字段，或传入自定义 TableModel。',
                $index,
                $this->keyField,
                \get_debug_type($row),
            )
        );

        return '';
    }

    public function rowAt(int $index): mixed
    {
        return $this->rows[$index] ?? null;
    }
}
