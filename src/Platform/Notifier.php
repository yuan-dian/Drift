<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 系统通知（壳服务）：OS 级一次性提醒（Win32 托盘气泡 / X11 `notify-send`）。
 *
 * ★ 与 `Tray` 分开：托盘图标是长期驻留状态（装 / 卸），通知是一次性消息；
 *   X11 上两者分别是 `yad` 与 `notify-send`，可用性互不依赖。Win32 的
 *   `Shell_NotifyIcon` 气泡挂在托盘图标上，实现负责在未装图标时补一个默认图标。
 * ★ `$icon` 与 `Tray::install()` 同一组内置名（`app` / `info` / `warn` / `error`）。
 * ★ `true` = 已交给系统（不是"用户看到了"）；`false` = 没交出去。
 *
 * @api platform
 */
interface Notifier
{
    /**
     * 弹一条系统通知。
     *
     * @param string $icon 内置图标名（`app` / `info` / `warn` / `error`）
     */
    public function notify(string $title, string $body, string $icon = 'info'): bool;
}
