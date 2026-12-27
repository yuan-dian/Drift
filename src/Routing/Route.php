<?php
declare(strict_types=1);

namespace Drift\Routing;

/**
 * 路由身份：值对象（类型 + 参数）。
 *
 * ★ 页面缓存 / 保活 / 存档恢复都以 `key()` 为准：必须含参数且全局唯一，
 *   同一路由不同参数 = 不同页面实例。
 * ★ `toArray()` / `fromArray()` 是窗口存档与冷启动恢复的口径：`toArray()`
 *   必须带 `'kind' => static::kind()`，`Router::fromArray()` 按 `kind` 找解码器。
 *
 * @api
 */
interface Route
{
    /**
     * 存档类型标签（同类型路由共用一个值，如 `'user'`）。
     *
     * @api
     */
    public static function kind(): string;

    /**
     * 缓存 / 保活 / 存档恢复身份（必须含参数）。
     *
     * @api
     */
    public function key(): string;

    /**
     * @api
     * @return array<string, mixed>
     */
    public function toArray(): array;

    /**
     * @api
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static;
}
