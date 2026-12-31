<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Support;

use Drift\App\EventLoop;
use Drift\App\FramePhase;
use Drift\App\SingleInstance;
use Drift\Core\Pipeline;
use Drift\Debug\Trace;
use Drift\Diagnostics;
use Drift\Errors;
use Drift\Layout\LayoutSelfCheck;
use Drift\Layout\LayoutTolerance;
use Drift\Logging\Log;
use Drift\Platform\ExitHookState;

/**
 * 进程级静态状态的**唯一清场入口**（每个用例开头由 `SmokeTestCase::setUp()` 调）。
 *
 * ★ 为什么集中一处：这些静态状态跨用例共享，漏清一个就会让下一个用例看到上一个的
 *   残留（`Errors` 环噪音串红、`Diagnostics` 去重键把"第一次报"变成"第二次不报"、
 *   `EventLoop` 退出请求让 `run()` 一帧不跑、`FramePhase::$on` 让后面的用例往仓库写报告）。
 *   以前是各用例自己 `reset()` 一部分 —— 新加一个静态状态就要改 N 个文件，总会漏。
 * ★ 只清**进程级运行状态**：显式注入的落点（`Errors::logPath()`、`FramePhase::$report`、
 *   `LayoutSelfCheck::$report`）不动 —— 那是 bootstrap 配的，清了就写回仓库。
 * ★ 新增进程级静态状态时：在这里加一行，并在 `ProcessStateResetTest` 补一条
 *   "弄脏 → 清场 → 干净"的判据。
 */
final class ProcessState
{
    public static function reset(): void
    {
        Errors::reset();
        Errors::setDebug(true);
        Diagnostics::reset();
        Pipeline::resetDetached();
        Trace::uninstall();
        Log::reset();
        EventLoop::reset();
        ExitHookState::reset();
        SingleInstance::release();
        HeadlessInstanceLock::reset();
        FramePhase::reset();
        LayoutSelfCheck::reset();
        LayoutSelfCheck::$on = false;
        LayoutTolerance::reset();
    }
}
