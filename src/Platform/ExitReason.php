<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 平台发起的退出原因：应用在 `Application::onExitRequested()` 里据此分支。
 *
 * ★ 只描述"谁发起"，不承诺一定成功：应用仍可拒绝（返回 `false`）。
 *
 * @api
 */
enum ExitReason: string
{
    /** 应用被系统要求退出（macOS `applicationShouldTerminate` / 菜单 Quit） */
    case ApplicationQuit = 'application-quit';

    /** 系统会话结束（Windows `WM_QUERYENDSESSION` / `WM_ENDSESSION`：注销、关机） */
    case SessionEnd = 'session-end';

    /** POSIX 终止信号（Linux `SIGTERM` / `SIGINT`） */
    case Signal = 'signal';
}
