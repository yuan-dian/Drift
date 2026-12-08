<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Errors;
use Drift\Platform\Launcher;

use function drift_win_open_url;

/**
 * `ShellExecuteW("open", url)`：协议注册归系统，不自己起浏览器。
 * 非模态，不进 modal blockedMs —— 扣掉那几毫秒会把真卡顿洗绿。
 *
 * @internal 应用只认 `Drift\Platform\Launcher`
 */
final class Win32Launcher implements Launcher
{
    public function openUrl(string $url): bool
    {
        if (!drift_win_open_url($url)) {
            // 系统没注册处理器是外部条件，不是缺陷；RECOVERABLE 在 debug 会中止进程。
            Errors::report('系统拒绝打开地址：' . $url, Errors::DIAGNOSTIC);

            return false;
        }

        return true;
    }
}
