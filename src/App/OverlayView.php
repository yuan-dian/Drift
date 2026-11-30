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
    public function top(): ?OverlayEntry;

    public function count(): int;

    public function at(int $index): ?OverlayEntry;

    /** @return list<OverlayEntry> */
    public function all(): array;
}
