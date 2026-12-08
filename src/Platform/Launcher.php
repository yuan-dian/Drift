<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 把地址交给系统默认处理器（Qt `QDesktopServices` / Electron `shell.openExternal`）。
 *
 * 薄端口：协议校验不在这里，在应用门面 `Widget\Environment::openUrl()`。
 * 没有能力 ⇒ `Platform::launcher()` 返回 null，调用方须处理。
 *
 * @api platform
 */
interface Launcher
{
    /**
     * 交给系统。
     *
     * @return bool `true` = 请求已交给系统；`false` = 连派发都没做到。
     *   ★ **系统最终是否打开不在返回值里**：Win32 的 `ShellExecuteW` 当场给拒绝码，
     *     X11 的 `xdg-open` 是同步脚本 —— 等它退出等于等浏览器关闭（会冻住消息泵），
     *     那边只能后台派发。调用方据此提示"已打开"，别当成"一定打开成功"。
     */
    public function openUrl(string $url): bool;
}
