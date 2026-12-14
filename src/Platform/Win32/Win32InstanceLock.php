<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Platform\InstanceLock;

use function drift_win_instance_acquire;
use function drift_win_instance_activate;
use function drift_win_instance_release;

/**
 * 单实例锁的 Win32 实现：命名 mutex 互斥，枚举窗口前置。
 *
 * ★ 壳里按 id 缓存句柄，`acquire` 幂等 —— 同一 id 拿两次不会把自己判成"已有实例"。
 * ★ 第二实例**不持有** mutex：`release()` 关句柄，否则主实例死后 mutex 还活着
 *   （句柄计数没归零），下一份启动会误判"已有实例"。
 */
final class Win32InstanceLock implements InstanceLock
{
    private readonly bool $primary;

    private bool $released = false;

    public function __construct(private readonly string $id)
    {
        $this->primary = drift_win_instance_acquire($id);
    }

    public function isPrimary(): bool
    {
        return $this->primary;
    }

    public function activateExisting(): bool
    {
        return drift_win_instance_activate($this->id);
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        drift_win_instance_release($this->id);
    }
}
