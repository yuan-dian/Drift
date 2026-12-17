<?php
declare(strict_types=1);

namespace Drift\Widget\Semantics;

use Drift\Input\SemanticsNode;
use Drift\Input\SemanticsRole;

/**
 * 一个控件的**语义声明**（无障碍 / 自动化看到的那些字段）。
 *
 * 从 `Widget` 身上整块搬出来：这 12 个字段只有一个消费者（`SemanticsBuilder`），
 * 却让每个 `Text` / `Row` 都背上 12 个槽。搬出来之后没声明语义的控件一个槽都不付。
 *
 * ★ 字段公开是刻意的：读侧要 12 个值，配 12 个访问器等于把搬走的样板搬回来。
 * 写侧只在 `WidgetSemantics` 里，且**每次先 `clone` 再改**（与 `Modifier` 同一条纪律）
 * —— 所以 `clone $widget` 之后两个控件不会共用同一份声明。
 *
 * @internal 与 `Widget` 同生共死
 */
final class SemanticsSpec
{
    /** `null` = 还没声明角色（此时本对象不进语义树，见 `WidgetSemantics::semanticsSpec()`） */
    public ?SemanticsRole $role = null;

    public string $name = '';

    public string $value = '';

    public bool $enabled = true;

    /** 取值下界（只对 `range` 族角色有意义：`Slider` / `Progress`） */
    public float $rangeMin = 0.0;

    public float $rangeMax = 0.0;

    /**
     * 选中 / 展开是三态 `int`（0 无此概念 / 1 否 / 2 是），不是 `?bool`。
     * ★ 这条值要跨"数组 → C++ Variant"边界，`null` 的处置归 AOT 编译器管、仓内没法取证。
     */
    public int $select = 0;

    public int $expand = 0;

    /** 层级（1-based）；0 = 未声明 */
    public int $level = 0;

    public string $hint = '';

    public string $automationId = '';

    public string $acceleratorKey = '';

    /**
     * 把声明写进一个语义节点 —— **字段映射的唯一落点**。
     *
     * 从前这 12 行抄在 `SemanticsBuilder::descend()` 里，加字段时漏抄不会报错，
     * 只是读屏少念一项；收到这里之后"加字段"必然经过它。
     *
     * `enabled` 取**与**：声明是静态事实（"这个角色天生不可用"），`$suppressed`
     * 是运行期状态（`disabled()` 子树级）。任一为假都要报不可用，否则"禁用了但
     * 读屏说可用"，客户端会在 Invoke 前放行。
     *
     * @internal 只有 `SemanticsBuilder` 调（它只把 `role` 非空的实例递进来）
     */
    public function fill(SemanticsNode $node, bool $suppressed): void
    {
        // `role` 的 null 分支是防御：`SemanticsBuilder` 只递非空实例，手搭节点时仍可能为 null。
        $node->role = $this->role === null ? '' : $this->role->value;
        $node->name = $this->name;
        $node->value = $this->value;
        $node->rangeMin = $this->rangeMin;
        $node->rangeMax = $this->rangeMax;
        $node->enabled = $this->enabled && !$suppressed;
        $node->selectState = $this->select;
        $node->expandState = $this->expand;
        $node->level = $this->level;
        $node->hint = $this->hint;
        $node->automationId = $this->automationId;
        $node->acceleratorKey = $this->acceleratorKey;
    }
}
