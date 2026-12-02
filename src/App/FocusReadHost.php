<?php
declare(strict_types=1);

namespace Drift\App;

/**
 * 只要**读**焦点链的那一小撮片（`ScrollInputRouter` / `TextEditingBridge` 共用）。
 *
 * ★ 拆出来的理由不是"接口该小一点"，而是**接口宽度就是能力授予**：`ScrollInputRouter`
 *   从不碰剪贴板，却握着 `TextEditingHost` 就说明它拿得到。片多一个用不上的口子，
 *   迟早有人顺手用 —— 那时"滚动"与"剪贴板"就再也分不开了。
 * ★ 为什么不直接传 `FocusManager`：焦点是 `attach()` 时才建的，注入时机不确定；
 *   getter 让片永远读当前值（同 `TextEditingHost` 的裁决）。
 *
 * @internal 装配接口，不是应用契约
 */
interface FocusReadHost
{
    /** 焦点链（`null` = 还没 attach；§9.1 的焦点是渲染态，全局只能有一份） */
    public function focus(): ?FocusManager;
}
