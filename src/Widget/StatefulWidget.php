<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Layout\RenderBox;

/**
 * 有纯 UI 态的控件。
 *
 * ★ 判据：值必须跨 build 活、且只影响这棵子树（悬停项、展开态、编辑草稿）。
 *   业务数据、跨页共享、虚拟化列表的滚动位置归 Store，不放这里。
 *
 * @api
 */
abstract class StatefulWidget extends Widget
{
    /**
     * 造 State。
     *
     * ★ **挂载时只调一次**。更新时 Element 复用同一个 State（否则 position 一换
     *   全丢了）—— 要"状态跟着新描述走"是 `State::didUpdateWidget()` 的事。
     */
    abstract public function createState(): State;

    /**
     * 直接从 State 产渲染盒（可选）。
     *
     * 返回 `null`（默认）⇒ 走 `build()`：本控件是"组合"，盒由子层的 `RenderBoxWidget` 提供。
     * 返回盒 ⇒ 本控件是"叶子"：无子节点，`State::build()` 永不被调用。
     *
     * ★ 只在"有态 + 有盒 + **无子**"时用（`Spinner`）；有子的（`TextField` 的 label、
     *   `ScrollView` 的内容）套上去会静默丢掉子层，继续走 `build()`。
     * ★ 修饰照样生效：`StatefulElement::syncBox()` 走同一条 `setMods()`。
     * ★ 构造顺序：`mount()` 里 `createState()` 先于本方法 ⇒ `$state` 已可用。
     *
     * @api
     */
    public function createRenderObjectFromState(BuildContext $context, State $state): ?RenderBox
    {
        return null;
    }
}
