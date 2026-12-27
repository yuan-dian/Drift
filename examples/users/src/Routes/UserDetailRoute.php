<?php
declare(strict_types=1);

namespace App\Users\Routes;

use Drift\Routing\Route;

/**
 * 用户详情路由：身份 = 用户标识，参数随导航栈一起存档 / 恢复。
 *
 * 与 `NamedRoute` 同实现 `Route` 契约，但 `key()` 含参数 ⇒
 * `PageHostState` 为不同用户缓存不同页面实例；`RouteTable::route()` 的工厂
 * 直接收到本值对象，类型安全、零反射、tree shaking 静态可达。
 */
final readonly class UserDetailRoute implements Route
{
    public function __construct(public int $userId)
    {
    }

    public static function kind(): string
    {
        return 'user';
    }

    public function key(): string
    {
        return 'user:' . $this->userId;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['kind' => self::kind(), 'userId' => $this->userId];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self((int) ($data['userId'] ?? 0));
    }
}
