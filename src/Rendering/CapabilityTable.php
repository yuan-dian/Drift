<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 一个后端 profile 的能力表：op 名 → 档位。
 *
 * ★ 不可变值对象，按 profile 取一次；缓存键用 `fingerprint()`。
 * ★ 未登记的 op 视为 `Unsupported`，调用方先查 `supports()` 再决定降级。
 *
 * @api
 */
final class CapabilityTable
{
    private readonly string $fingerprint;

    /** @param array<string, CapabilityLevel> $levels */
    public function __construct(
        private readonly string $profile,
        private readonly array $levels,
    ) {
        $parts = [$profile];
        foreach ($levels as $op => $level) {
            $parts[] = $op . '=' . $level->value;
        }
        $this->fingerprint = \implode('|', $parts);
    }

    public function profile(): string
    {
        return $this->profile;
    }

    public function level(string $op): CapabilityLevel
    {
        return $this->levels[$op] ?? CapabilityLevel::Unsupported;
    }

    public function supports(string $op): bool
    {
        return $this->level($op) !== CapabilityLevel::Unsupported;
    }

    public function isExact(string $op): bool
    {
        return $this->level($op) === CapabilityLevel::Exact;
    }

    /** @return array<string, CapabilityLevel> */
    public function levels(): array
    {
        return $this->levels;
    }

    /** 能力表指纹：层缓存等跨帧比较的键 */
    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    public function equals(self $other): bool
    {
        return $this->fingerprint === $other->fingerprint;
    }
}
