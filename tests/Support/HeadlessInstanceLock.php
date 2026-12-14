<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Support;

use Drift\Platform\InstanceLock;

/**
 * 内存版单实例锁：同一 id 第二次构造即非主（模拟"第二个进程"）。
 *
 * ★ 只验 `SingleInstance::claim()` 的分支，不验跨进程互斥 —— 那是壳的事，
 *   由真机探针（起两份 exe）管。
 * ★ 占用表是**静态**的：`HeadlessPlatform::instanceLock()` 每次 new 一个新对象
 *   （模拟另一个进程），状态必须跨对象存活。用例之间用 `reset()` 清。
 */
final class HeadlessInstanceLock implements InstanceLock
{
    /** @var array<string, true> 进程内已占用的 id */
    private static array $taken = [];

    private readonly bool $primary;

    private bool $released = false;

    public function __construct(private readonly string $id)
    {
        $this->primary = !isset(self::$taken[$id]);
        if ($this->primary) {
            self::$taken[$id] = true;
        }
    }

    public function isPrimary(): bool
    {
        return $this->primary;
    }

    /** 没有窗口可唤：真实平台会返回 true/false，这里只能"叫不出来"。 */
    public function activateExisting(): bool
    {
        return false;
    }

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        if ($this->primary) {
            unset(self::$taken[$this->id]);
        }
    }

    /** 清静态占用表（每个用例前调） */
    public static function reset(): void
    {
        self::$taken = [];
    }
}
