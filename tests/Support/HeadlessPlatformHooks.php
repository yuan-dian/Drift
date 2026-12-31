<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Support;

use Drift\Platform\ExitReason;
use Drift\Platform\PlatformHooks;

/**
 * 无头第二实现的钩子空端口：不装 fatal box、不接 resize pump，
 * 保持 `HeadlessPlatform` 与接钩子之前的测试行为逐字相同。
 */
final class HeadlessPlatformHooks implements PlatformHooks
{
    /** @var null|\Closure(ExitReason):bool */
    private ?\Closure $exitHandler = null;

    private ?ExitReason $pendingExit = null;

    /** 调过几次释放（`WindowSet` 收尾接线核对用） */
    public int $released = 0;

    public function install(): void
    {
    }

    public function setResizePump(?\Closure $pump): void
    {
    }

    public function setExitHandler(?\Closure $handler): void
    {
        $this->exitHandler = $handler;
    }

    public function consumeExitReason(): ?ExitReason
    {
        $reason = $this->pendingExit;
        $this->pendingExit = null;

        return $reason;
    }

    /** 测试夹具：模拟 Win32 的同步退出询问；未装回调时放行 */
    public function requestExit(ExitReason $reason): bool
    {
        return $this->exitHandler === null ? true : (bool) ($this->exitHandler)($reason);
    }

    /** 测试夹具：模拟事件式平台的待处理退出请求 */
    public function queueExit(ExitReason $reason): void
    {
        $this->pendingExit = $reason;
    }

    public function hasExitHandler(): bool
    {
        return $this->exitHandler !== null;
    }

    public function release(): void
    {
        $this->exitHandler = null;
        $this->pendingExit = null;
        $this->released++;
    }
}
