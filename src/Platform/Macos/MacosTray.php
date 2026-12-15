<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Platform\Tray;

use function drift_macos_tray_install;
use function drift_macos_tray_remove;
use function drift_macos_tray_set_menu;

/**
 * macOS 托盘图标：`NSStatusItem`，右键菜单走系统 `NSMenu`。
 *
 * ★ 进程级图标，不绑业务窗口：关掉所有窗口后仍在。菜单项是标量数据（含框架
 *   分配的 `id`），选中后由桥回灌 `tray-menu` 事件（带该 `id`），与 Win32 同一协议。
 *
 * @internal 应用只认 `Drift\Platform\Tray`
 */
final class MacosTray implements Tray
{
    public function install(string $tooltip, string $icon = 'app'): bool
    {
        return drift_macos_tray_install($tooltip, $icon);
    }

    public function remove(): void
    {
        drift_macos_tray_remove();
    }

    public function setMenu(array $items): bool
    {
        return drift_macos_tray_set_menu($items);
    }
}
