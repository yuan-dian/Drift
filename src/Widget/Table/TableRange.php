<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

/**
 * 一块**选区**：行 key 列表 + 可选的列 key 列表（`null` = 整行）。
 *
 * ```php
 * new TableRange(['u1', 'u2', 'u3']);                     // 整行（Rows 行为）
 * new TableRange(['u1', 'u2'], ['name', 'age']);          // 2×2 的格矩形（Cells 行为）
 * ```
 *
 * ## 为什么行 / 列都存**key**，而不是下标
 *
 * 排序 / 过滤之后行下标会整体漂移，而"选中的是哪几条数据"不该跟着漂。
 * 列同理：可重排、可按 `visible` 隐藏，`TableColumn` 的 `colKey` 才是稳定身份。
 *
 * ## 为什么行是**摊平的 key 列表**而不是"起止两个 key"
 *
 * 起止两点要靠**当前行序**才能展开成"中间有哪些行"，而 `TableSelection` 是
 * 交给应用的值对象（应用手里未必有当时的行序，而且行序可能已经变了）。
 * 摊平之后：`keys()` 不需要任何外部信息，`===` 比较也是纯值比较。
 * 代价是内存（与整行选区同量级）。
 *
 * @api
 */
final readonly class TableRange
{
    /**
     * 归一化行 key 集（O(1) 命中；`rows` 仍是原始顺序的 list，两份一致）。
     *
     * @var array<string, true>
     */
    private array $rowSet;

    /**
     * 归一化列 key 集（`null` = 整行）。
     *
     * @var array<string, true>|null
     */
    private ?array $colSet;

    /**
     * @param list<string|int> $rows 行 key（摊平，顺序 = 选区建立时的行序）
     * @param ?list<string> $cols 列 key；`null` = **整行**（所有列，含将来新增的列）
     */
    public function __construct(
        public array $rows,
        public ?array $cols = null,
    ) {
        $rowSet = [];
        foreach ($rows as $key) {
            $rowSet[self::norm($key)] = true;
        }

        $this->rowSet = $rowSet;

        if ($cols === null) {
            $this->colSet = null;
        } else {
            $colSet = [];
            foreach ($cols as $key) {
                $colSet[self::norm($key)] = true;
            }

            $this->colSet = $colSet;
        }
    }

    /** 整行选区（Rows 行为的唯一形态） */
    public function isWholeRow(): bool
    {
        return $this->cols === null;
    }

    public function rowCount(): int
    {
        return \count($this->rows);
    }

    public function isEmpty(): bool
    {
        return $this->rows === [] || $this->cols === [];
    }

    /**
     * 这一行在不在选区里。
     *
     * ★ 构造时已归一化成哈希集 —— 命中是 O(1)。选区可能覆盖上万行（全选 / 长距离
     *   Shift），渲染期每格都要查，线性扫会把每帧成本抬成可见格 × 选中行数。
     */
    public function coversRow(string|int $rowKey): bool
    {
        return isset($this->rowSet[self::norm($rowKey)]);
    }

    /** 这一**格**在不在选区里（整行选区恒看行；列选区还要列 key 命中） */
    public function covers(string|int $rowKey, string $colKey): bool
    {
        if (!isset($this->rowSet[self::norm($rowKey)])) {
            return false;
        }

        if ($this->colSet === null) {
            return true;
        }

        return isset($this->colSet[self::norm($colKey)]);
    }

    /**
     * 值比较 —— `TableSelection::equals()` 逐块用它，所以它是**门控的一部分**，
     * 不是"只给测试用"的便利方法。
     */
    public function equals(self $other): bool
    {
        return $this->rows === $other->rows && $this->cols === $other->cols;
    }

    /** 与 `TableSelection::norm()` 同口径：PHP 数组键会把 int 与数字串合并，必须带类型前缀 */
    private static function norm(string|int $key): string
    {
        return \is_int($key) ? 'i:' . $key : 's:' . $key;
    }
}
