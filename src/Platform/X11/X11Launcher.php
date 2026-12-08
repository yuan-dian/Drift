<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

use Drift\Errors;
use Drift\Platform\Launcher;

/**
 * 独立进程跑 `xdg-open`：桌面工具包自带事件循环，进程隔离不会卡宿主消息泵。
 *
 * ★ **不等它退出**：`xdg-open` 是同步脚本，多数实现末行前台跑浏览器 —— 等它退出
 *   等于等浏览器关闭，消息泵会冻住几分钟（Qt 用 `startDetached`、Electron 用异步
 *   `openExternal`，同一个理由）。这里后台派发，`proc_close` 只等那个 `sh`。
 * ★ 因此**拿不到系统拒绝**：返回值只表示"已交给系统"，`available()` 已先挡住
 *   "工具不在"这一种失败。
 *
 * @internal 应用只认 `Drift\Platform\Launcher`
 */
final class X11Launcher implements Launcher
{
    /** 探测结论在进程内不变（PATH 不换）；"没有"也要缓存，否则每次问都重扫 */
    private static ?bool $available = null;

    public static function available(): bool
    {
        return self::$available ??= Tool::find('xdg-open') !== null;
    }

    public function openUrl(string $url): bool
    {
        // URL 是外部数据，进 shell 必须转义；`&` 让 xdg-open 脱离，`sh` 立即退出。
        $command = 'xdg-open ' . \escapeshellarg($url) . ' >/dev/null 2>&1 &';
        $process = \proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!\is_resource($process)) {
            Errors::report('无法启动 xdg-open：' . $url, Errors::DIAGNOSTIC);

            return false;
        }

        \proc_close($process);

        return true;
    }
}
