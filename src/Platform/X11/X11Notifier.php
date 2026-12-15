<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

use Drift\Platform\Notifier;

/**
 * X11 系统通知：独立进程跑 `notify-send`（libnotify / org.freedesktop.Notifications）。
 *
 * ★ 与 `X11Tray`（yad）分开：二者是不同的外部助手，可用性互不依赖。
 * ★ 参数走 argv + `escapeshellarg`，标题 / 正文是用户文案，不能拼进 shell 表达式。
 * ★ **不等助手退出**：`notify-send` 走 D-Bus，卡住时会冻住消息泵（同 X11Launcher
 *   不等 `xdg-open` 的理由）。`available()` 已挡住"工具不在"，返回值只表示已派发。
 *
 * @internal 应用只认 `Drift\Platform\Notifier`
 */
final class X11Notifier implements Notifier
{
    /** 探测结论进程内不变（PATH 不换）；与 X11Launcher 同款缓存 */
    private static ?bool $available = null;

    /**
     * 拼好的 argv（不含程序路径）——纯函数，单测直接断言。
     *
     * @return list<string>
     */
    public static function args(string $title, string $body, string $icon = 'info'): array
    {
        // `--` 终止选项解析：标题 / 正文以 `-` 开头时不能被 notify-send 当成选项
        return ['--icon=' . X11Tray::iconName($icon), '--expire-time=5000', '--', $title, $body];
    }

    public static function available(): bool
    {
        return self::$available ??= self::helper() !== null;
    }

    public function notify(string $title, string $body, string $icon = 'info'): bool
    {
        if (!self::available()) {
            return false;
        }

        // `&` 让助手脱离，`proc_close()` 只等立即退出的 sh；拿不到 D-Bus 的拒绝，
        // 与 `Launcher::openUrl()` 同口径：true = 已交给系统。
        $argv = \array_merge([self::helper()], self::args($title, $body, $icon));
        $command = \implode(' ', \array_map('escapeshellarg', $argv)) . ' >/dev/null 2>&1 &';
        $process = \proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!\is_resource($process)) {
            return false;
        }
        \proc_close($process);

        return true;
    }

    private static function helper(): ?string
    {
        return Tool::find('notify-send', 'DRIFT_X11_NOTIFY_BIN');
    }
}
