<?php
declare(strict_types=1);

namespace Drift\Routing;

/**
 * 无参数页名路由：顶级导航与简单页面切换的默认身份。
 *
 * @api
 */
final readonly class NamedRoute implements Route
{
    public function __construct(public string $id)
    {
    }

    /**
     * @api
     */
    public static function kind(): string
    {
        return 'named';
    }

    /**
     * @api
     */
    public function key(): string
    {
        return 'named:' . $this->id;
    }

    /**
     * @api
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['kind' => self::kind(), 'id' => $this->id];
    }

    /**
     * @api
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new self((string) ($data['id'] ?? ''));
    }
}
