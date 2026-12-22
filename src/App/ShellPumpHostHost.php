<?php
declare(strict_types=1);

namespace Drift\App;

/**
 * `PumpHostHost` 的窄适配器：异步泵只拿到线程断言与两个时间基准。
 * @internal 片间接口，不是应用契约
 */
final class ShellPumpHostHost implements PumpHostHost
{
    public function __construct(private readonly AppShell $shell)
    {
    }

    public function assertUiThread(string $where): void
    {
        $this->shell->assertUiThread($where);
    }

    public function lastTimestampMs(): float
    {
        return $this->shell->lastTimestampMs();
    }

    public function lastInputMs(): float
    {
        return $this->shell->lastInputMs();
    }

    public function frameBudgetMs(): float
    {
        return $this->shell->frameBudgetMs();
    }
}
