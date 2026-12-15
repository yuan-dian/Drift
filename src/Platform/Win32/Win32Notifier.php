<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Platform\Notifier;

use function drift_win_notify;

/**
 * Win32 系统通知：`Shell_NotifyIconW` 的 `NIF_INFO` 气泡（Win10+ 显示为 Toast）。
 * 气泡挂在托盘图标上，壳在未装图标时自动补一个默认图标。
 *
 * @internal 应用只认 `Drift\Platform\Notifier`
 */
final class Win32Notifier implements Notifier
{
    public function notify(string $title, string $body, string $icon = 'info'): bool
    {
        return drift_win_notify($title, $body, $icon);
    }
}
