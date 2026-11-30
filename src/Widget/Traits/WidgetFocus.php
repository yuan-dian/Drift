<?php
declare(strict_types=1);

namespace Drift\Widget\Traits;

use Drift\Input\CursorShape;
use Drift\Input\FocusNode;

/**
 * `Widget` 的**焦点面**：光标形状、Tab 序、自动聚焦、可聚焦性。
 *
 * ★ 这些是**声明**不是状态 —— "现在谁聚焦"住在 `Drift\App\FocusManager`；
 *   Widget 挂载后封存（`seal()`），把可变焦点塞进来会立刻撞纪律。
 * ★ `focusNode()` 的 `FocusNode` 是**不可变值对象**（`withOrder()` / `skipped()` /
 *   `withAutoFocus()` 都返回新实例），与 `Modifier` 同一套"换新不就地改"。
 * ★ 这里**没有**"声明独占某个键"的入口：键归谁由路由顺序回答
 *   （焦点链先、加速键后），见 `App\InputRouter::dispatch()`。
 *
 * @internal 与 `Widget` 同生共死
 */
trait WidgetFocus
{
    /**
     * 显式指定本控件在同一父容器内的 Tab 序。
     *
     * 不声明 ⇒ 文档序（深度优先）。同一容器内混用有/无 `focusOrder` 时相对顺序有歧义；
     * 该 lint 守卫尚未落地，当前行为是有序的排在无序的前面、同侧按文档序。
     *
     * @api
     */
    public function focusOrder(int $order): static
    {
        $this->mutate();
        $this->focus = ($this->focus ?? FocusNode::make())->withOrder($order);

        return $this;
    }

    /**
     * 整棵子树不进 Tab 序（典型：`AppBar` 的工具按钮组）。必须显式，不做"智能跳过"。
     *
     * ★ 只影响 Tab 序，不影响指针激活 —— 跳过 Tab 的按钮仍点得动；要"点不动"用 `disabled()`。
     * ★ 复合控件别整块跳过：`skipFocus()` 挡不住方向键，把日期格全跳过后方向键够得着、
     *   Tab 却进不来。正确做法是 roving tabindex —— 只让活动格不跳，其余照跳；
     *   且占站 ⇔ 真按得动（没回调的格子不该占入口）。
     *
     * @api
     */
    public function skipFocus(): static
    {
        $this->mutate();
        $this->focus = ($this->focus ?? FocusNode::make())->skipped();

        return $this;
    }

    /**
     * 焦点**空着**时自动落到本控件（进页面 / 弹出模态之后就能直接打字）。
     *
     * 只认 Tab 序里**第一个**声明者，且只在没人聚焦时接管 —— 与 Flutter 的
     * `autofocus` 同语义。`skipFocus()` / `disabled()` 的子树不进 Tab 序，不参与。
     *
     * @api
     */
    public function autoFocus(): static
    {
        $this->mutate();
        $this->focus = ($this->focus ?? FocusNode::make())->withAutoFocus();

        return $this;
    }

    /**
     * 声明本控件（及未覆写的后代）的鼠标指针形状。
     *
     * 是声明不是状态：命中链取最深者，解析住在 `FocusManager`（与焦点链同源）。
     * 不给自绘光标的口子 —— 那要把渲染路径拉进输入态，不划算。
     *
     * @api
     */
    public function cursor(CursorShape $shape): static
    {
        $this->mutate();
        $this->cursor = $shape;

        return $this;
    }

    /** @internal 焦点链读它（`null` = 本控件没声明任何焦点属性） */
    public function focusNode(): ?FocusNode
    {
        return $this->focus;
    }

    /** @internal 造盒时读它（`null` = 未声明 ⇒ 交给命中链上更近的祖先） */
    public function cursorShape(): ?CursorShape
    {
        return $this->cursor;
    }

    /**
     * 输入控件在**构造器里**声明"我能收焦点"（§9.1）。
     *
     * 默认 false：`Text` / `Column` 这类不该进 Tab 序。声明过的控件才可能被
     * `FocusManager` 收进焦点链。
     *
     * @internal
     */
    final protected function markFocusable(): void
    {
        $this->focusable = true;
    }

    /** @internal */
    final public function isFocusable(): bool
    {
        return $this->focusable;
    }
}
