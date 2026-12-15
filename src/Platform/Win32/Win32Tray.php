<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Platform\Tray;

use function drift_win_tray_install;
use function drift_win_tray_remove;
use function drift_win_tray_set_menu;

/**
 * Win32 托盘图标：`Shell_NotifyIconW`。壳里一枚进程级图标（隐藏顶层 helper 窗收回调），
 * 激活事件经 `Win32Platform::translate()` 变成 `TrayActivatedEvent`。
 *
 * @internal 应用只认 `Drift\Platform\Tray`
 */
final class Win32Tray implements Tray
{
    public function install(string $tooltip, string $icon = 'app'): bool
    {
        return drift_win_tray_install($tooltip, $icon);
    }

    public function remove(): void
    {
        drift_win_tray_remove();
    }

    public function setMenu(array $items): bool
    {
        return drift_win_tray_set_menu($items);
    }
}
