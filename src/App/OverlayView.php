<?php
declare(strict_types=1);

namespace Drift\App;

/**
 * 浮层栈的**只读视图**（测试 / devtools / 查询面）。
 *
 * ★ 开、关、改序都不在这里：`showMenu()` / `showModal()` / `closeMenu()` 等
 *   应用入口会顺带做挂载、错误边界、焦点回锚与 owner 清扫；直接改栈会绕过它们。
 *
 * @api 只读查询
 */
interface OverlayView
{
    /** 最上层**还活着**的条目（出场中的不算，见 A235） */
    public function top(): ?OverlayEntry;

    /** 栈里实际有几层 —— **含出场中的**（它还要被画完） */
    public function count(): int;

    public function at(int $index): ?OverlayEntry;

    /** @return list<OverlayEntry> */
    public function all(): array;
}
