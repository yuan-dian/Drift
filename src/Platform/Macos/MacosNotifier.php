<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Platform\Notifier;

use function drift_macos_notify;

/**
 * macOS 系统通知端口（`UNUserNotificationCenter`）。
 *
 * ★ 裸可执行文件没有 bundle id，系统不会投递 ⇒ 桥返回 `false`，不崩。
 *
 * @internal 应用只认 `Drift\Platform\Notifier`
 */
final class MacosNotifier implements Notifier
{
    public function notify(string $title, string $body, string $icon = 'info'): bool
    {
        return drift_macos_notify($title, $body, $icon);
    }
}
