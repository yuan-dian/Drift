<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

/**
 * `Table` 的**上报包**：8 个受控能力回调收在一个只读对象里。
 *
 * ## 为什么是可空闭包，而不是接口
 *
 * 契约（`TableContract`）必须区分「**没接**上报」与「接了但先不处理」：
 * 前者是声明错误（声明期响亮失败），后者是合法状态（用户知道自己要什么，暂时不做）。
 * 接口方法永远存在，区分不了这两种；`null` 就是"没接"，这是契约成立的前提。
 *
 * ## 为什么单独成类
 *
 * `TableSpec` 是声明快照 = 数据（列 / 行 / 尺寸 / 排序 / 列宽）+ 行为（本包）。
 * 8 个闭包平铺在快照上会让快照长得像"半个控制器"；收成一个字段后：
 * 快照构造参数从 22 降到 15，契约与状态机都只从 `$spec->handlers` 一个入口读。
 *
 * ## 为什么不是"一个通用 onEvent 回调"
 *
 * 各回调的载荷形状不同（TSV 串 / 矩形块 / 行身份 / 下一态），合成一个
 * `fn(string $type, mixed $payload)` 会丢掉签名，调用侧还得按字符串分发。
 *
 * @internal 应用只认 `Table`
 */
final readonly class TableHandlers
{
    public function __construct(
        public ?\Closure $onSelectionChange = null,
        public ?\Closure $onCopy = null,
        public ?\Closure $onCut = null,
        public ?\Closure $onPaste = null,
        public ?\Closure $onRowTap = null,
        public ?\Closure $onSortChange = null,
        public ?\Closure $onColumnResize = null,
        public ?\Closure $onCellEdit = null,
    ) {
    }
}
