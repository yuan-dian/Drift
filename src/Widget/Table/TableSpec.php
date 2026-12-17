<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

use Drift\Core\Readable;
use Drift\Widget\ScrollController;

/**
 * `Table` 声明的**已校验只读快照**（按 `Table` 实例缓存，缓存在 `TableState::spec()`）。
 *
 * 为什么要有这一层：
 * - 声明面（`Table`）只负责收集，状态机 / 契约 / 渲染此前各自调 20 余个只读
 *   getter 去问同一件事；能力位（可排 / 可调宽 / 可编辑 / 可选中）更是在每帧
 *   `build()` 里重扫列数组。
 * - 校验（`TableContract`）挂在 `build()` 里 ⇒ 每次滚动 / 悬停 / 移光标都重跑；
 *   而声明在 Widget 生命周期内不变。快照把校验变成**声明变化时才跑**。
 *
 * ★ 主题度量不在这里解析：`rowHeightPx` / `headerHeightPx` 保留可空，由带
 *   `BuildContext` 的 build 期回落主题 —— 同一份声明要能在不同主题子树下复用。
 * ★ 缓存键是 `Table` 实例身份（Widget 封存后不可变，应用重建页面会造新实例）。
 *   缓存本身住在 `TableState`；这里每次调用都新建一份快照。
 * ★ 快照只装**数据**（列 / 数据源 / 尺寸 / 排序 / 列宽 / 选择配置）。事件回调留在
 *   `Table` 的 `TableHandlers` 上（声明对象本来就持有它们），状态机从 widget 读 ——
 *   快照里因此没有任何闭包字段，行身份由 `TableModel` 回答（不再持 `keyOf`）。
 *
 * @internal 应用只认 `Table`
 */
final readonly class TableSpec
{
    /** @var list<int> 可排序列的序号（升序）—— 表头键盘导航 / 画箭头用 */
    public array $sortableColumns;

    /** 任一列可编辑吗（行要不要挂交互的判据之一） */
    public bool $hasEditableColumn;

    /** @var array<string, int> 列 key ⇒ 列下标（排序目标对账 / O(1) 列查找） */
    public array $columnKeys;

    /** @var list<string> 列 key 序列（与列声明同序；选择语义按需用它） */
    public array $columnKeyList;

    /**
     * @param list<TableColumn> $columns
     * @param array<string, float> $columnWidths 列 key ⇒ 用户拖出的宽度
     * @param bool $hasIdentity 声明了行身份吗（`keyField()` 或 `model()`）—— 契约用它报错
     * @param bool $hasRowTap 声明了行点击回调吗（闭包留在 `Table`，这里只留一个事实位）
     */
    public function __construct(
        public array $columns,
        public TableModel $model,
        public bool $hasIdentity,
        public ?float $rowHeightPx,
        public ?float $headerHeightPx,
        public float $cacheExtentPx,
        public float $columnSpacingPx,
        public bool $striped,
        public ?Readable $selectionSource,
        public TableSelectionMode $selectionMode,
        public TableSelectionBehavior $selectionBehavior,
        public TableSort $sort,
        public array $columnWidths,
        public bool $hasRowTap,
        public ?ScrollController $controller,
    ) {
        $sortable = [];
        $editable = false;
        $keys = [];
        $keyList = [];

        foreach ($columns as $index => $column) {
            $key = $column->keyName();
            $keys[$key] = $index;
            $keyList[] = $key;

            if ($column->isSortable()) {
                $sortable[] = $index;
            }

            if ($column->isEditable()) {
                $editable = true;
            }
        }

        $this->sortableColumns = $sortable;
        $this->hasEditableColumn = $editable;
        $this->columnKeys = $keys;
        $this->columnKeyList = $keyList;
    }

    /**
     * 取快照并**校验一次**。契约不满足 ⇒ `Errors::report()`（退出码 3）。
     *
     * ★ 校验顺序与原实现一致：结构问题先报（`cell()` 列声明 editable），
     *   再报"声明了能力却没接上报"。
     */
    public static function of(Table $view): self
    {
        $spec = $view->toSpec();
        TableContract::assert($spec, $view->handlers());

        return $spec;
    }

    /**
     * 当前选中集（`null` = 未启用选择）。
     * 在 build 期调它 ⇒ `get()` 登记读点（通道形态靠这个只重建表格子树）。
     */
    public function selectionSet(): ?TableSelection
    {
        if ($this->selectionSource === null) {
            return null;
        }

        $value = $this->selectionSource->get();

        return $value instanceof TableSelection ? $value : null;
    }

    public function rowCount(): int
    {
        return $this->model->rowCount();
    }

    /** 行需要挂交互吗（可选中 / 有 tap / 有可编辑列；都没有 ⇒ 纯展示表） */
    public function interactive(): bool
    {
        return $this->selectionSource !== null
            || $this->hasRowTap
            || $this->hasEditableColumn;
    }
}
