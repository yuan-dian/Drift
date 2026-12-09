<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Errors;
use Drift\Platform\Launcher;

use function drift_macos_open_url;

/**
 * 把 URL 交给 `NSWorkspace`：系统按 URL scheme 选默认程序，不经过 shell。
 *
 * ★ **不用 `open` 子进程**（X11 那条路）：macOS 的 `NSWorkspace openURL:` 当场
 *   返回成功与否，既不需要 `escapeshellarg`，也不需要"派发完就撒手"的折中。
 * ★ 因此这里**拿得到系统拒绝**（没有处理程序时返回 NO），比 X11 的
 *   `xdg-open` 后台派发更准确 —— 拒绝用 `DIAGNOSTIC` 上报，不是 `RECOVERABLE`。
 *
 * @internal 应用只认 `Drift\Platform\Launcher`
 */
final class MacosLauncher implements Launcher
{
    /** `NSWorkspace` 恒存在；AOT 产物里桥函数也在，故可用性只看桥函数 */
    public static function available(): bool
    {
        return \function_exists('drift_macos_open_url');
    }

    public function openUrl(string $url): bool
    {
        if (!drift_macos_open_url($url)) {
            Errors::report('系统拒绝打开 URL：' . $url, Errors::DIAGNOSTIC);

            return false;
        }

        return true;
    }
}
