<?php
declare(strict_types=1);

namespace Drift\Widget\Traits;

use Drift\Input\SemanticsRole;
use Drift\Widget\Semantics\SemanticsSpec;

/**
 * `Widget` 的**语义面**：给无障碍（UIA）看的名字/角色/值/范围/状态。
 *
 * 字段全住在 {@see SemanticsSpec}（没声明语义的控件不为它付内存）。这里只有写侧
 * 与一个读侧 `semanticsSpec()`。
 *
 * ★ 只有一个"给全"的入口 `semantics()`：分开写会让"给了名字但没给角色"变成合法
 *   状态，而那种控件在 UIA 客户端里**不可见**，不报错、不写日志。
 *
 * @internal 与 `Widget` 同生共死
 */
trait WidgetSemantics
{
    /**
     * 声明"这个控件是什么"—— 角色 + 人读信息，供 `SemanticsBuilder` 建语义树。
     *
     * ```php
     * Button::make('保存', 'doc.save')   // 内部即 ->semantics(Button, '保存')
     * TextField::make()->label('邮箱')    // label 同时是可访问名
     * ```
     *
     * ★★ **这是字段赋值，不是虚方法覆写**（§9 P3）：tpc 有全程序去虚化缺陷，
     *   "基类给默认实现 + 子类覆写 `semantics()`" 会被**静默忽略**，症状是
     *   "所有节点角色为空"且编译期不报错。控件必须在自己的构造/设值处调它。
     * ★ 不声明 = 不进语义树（加性）：`Text` / `Row` / `Card` 这类结构与叶子一律不调。
     * ★ `null` 参数 = "不动这一项"（便于分次补设，如先角色后取值）。
     *
     * @api
     */
    public function semantics(
        SemanticsRole $role,
        ?string $name = null,
        ?string $value = null,
        ?bool $enabled = null
    ): static {
        $this->mutate();
        $spec = $this->semanticsForWrite();
        $spec->role = $role;
        if ($name !== null) {
            $spec->name = $name;
        }
        if ($value !== null) {
            $spec->value = $value;
        }
        if ($enabled !== null) {
            $spec->enabled = $enabled;
        }

        return $this;
    }

    /**
     * 声明取值区间（只对 `range` 族角色有意义：`Slider` / `Progress`）。
     *
     * ```php
     * $w->semantics(SemanticsRole::Slider, $label, '42', true)->semanticsRange(0, 100);
     * ```
     *
     * ★ `UIA IRangeValueProvider` 必须有 `Minimum`/`Maximum`；不给 ⇒ 两者都是 0。
     *
     * @api
     */
    public function semanticsRange(float $min, float $max): static
    {
        $this->mutate();
        $spec = $this->semanticsForWrite();
        $spec->rangeMin = $min <= $max ? $min : $max;
        $spec->rangeMax = $min <= $max ? $max : $min;

        return $this;
    }

    /**
     * 声明"这个控件现在是什么状态"（§65）—— 选中 / 展开 / 层级。
     *
     * ```php
     * $row->semanticsState(selected: true, expanded: false, level: 2);
     * ```
     *
     * ★★ `null` 与 `false` **不是一回事**：`null` = 没有该概念（UIA 不提供对应
     *   Pattern，客户端据此知道"不可展开/不可选"）；`false` = 有概念且现在是关的。
     *   混用会让每个按钮都声称自己能展开。
     *
     * @api
     */
    public function semanticsState(?bool $selected = null, ?bool $expanded = null, int $level = 0): static
    {
        $this->mutate();
        $spec = $this->semanticsForWrite();
        if ($selected !== null) {
            $spec->select = $selected ? 2 : 1;
        }
        if ($expanded !== null) {
            $spec->expand = $expanded ? 2 : 1;
        }
        if ($level > 0) {
            $spec->level = $level;
        }

        return $this;
    }

    /**
     * 声明静态描述：读屏提示 / 自动化 ID / 快捷键（`null` = 不动这一项）。
     *
     * @api
     */
    public function semanticsMeta(
        ?string $hint = null,
        ?string $automationId = null,
        ?string $acceleratorKey = null,
    ): static {
        $this->mutate();
        $spec = $this->semanticsForWrite();
        if ($hint !== null) {
            $spec->hint = $hint;
        }
        if ($automationId !== null) {
            $spec->automationId = $automationId;
        }
        if ($acceleratorKey !== null) {
            $spec->acceleratorKey = $acceleratorKey;
        }

        return $this;
    }

    /**
     * 语义声明的读侧。**`null` = 没声明角色**，也就是语义树里不该有这个节点 ——
     * 唯一门槛就是它，调用方不必再单独判一次角色。
     *
     * ★ 返回非 `null` 时 `role` 必非空；字段直读（12 个访问器等于把搬走的样板搬回来）。
     *
     * @internal `SemanticsBuilder` 读它
     */
    public function semanticsSpec(): ?SemanticsSpec
    {
        if ($this->sem === null || $this->sem->role === null) {
            return null;
        }

        return $this->sem;
    }

    /**
     * 写侧拿一份**可改的副本**：`clone` 而不是原地改 —— `Widget` 会被 `clone`
     * （包装器贴自己的东西时），共享一份声明就漏给另一处了。
     */
    private function semanticsForWrite(): SemanticsSpec
    {
        $copy = $this->sem === null ? new SemanticsSpec() : clone $this->sem;
        $this->sem = $copy;

        return $copy;
    }
}
