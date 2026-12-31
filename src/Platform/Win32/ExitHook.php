<?php
declare(strict_types=1);

// 本文件刻意不带 namespace（与 ResizeHook.php 同一条 AOT 符号约定）：
// Win32 壳在 WM_QUERYENDSESSION 里按名字直接调用具名入口，命名空间会给符号加前缀。
// 没有闭包 / 函数指针跨边界：壳调编译期已知的函数，待问内容由 ExitHookState 持有。

use Drift\Platform\ExitHookState;

/**
 * 系统会话结束的同步退出询问（Win32 壳 `WM_QUERYENDSESSION` 调）。
 *
 * 返回 `true` = 允许关机/注销（PHP 侧已询问应用并完成必要落盘）；
 * 返回 `false` = 应用拒绝退出，`Windows` 会拦下本次会话结束。
 *
 * `$reason` 由壳的原因码翻译（见 `ExitHookState::query()`）。
 */
function drift_exit_hook_query(int $reason): bool
{
    return ExitHookState::query($reason);
}
