<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Geometry\TextDirection;

/**
 * UAX #9 解析结果（单段落）。
 *
 * `levels` 与 `offsets` 按**逻辑顺序**的码位一一对应；被 X9 删除的格式字符
 * （RLE/LRE/RLO/LRO/PDF/BN）级别为 `-1`，不参与 `visualOrder`。
 *
 * @api
 */
final readonly class BidiResult
{
    /**
     * @param int $paragraphLevel 解析后的段落级别（0 = LTR，1 = RTL）
     * @param list<int> $levels 每码位的最终嵌入级别（X9 删除字符为 -1）
     * @param list<int> $offsets 每码位的字节偏移（与 `levels` 等长）
     * @param list<int> $visualOrder 视觉顺序的码位下标（左 → 右；跳过 X9 删除字符）
     */
    public function __construct(
        public int $paragraphLevel,
        public array $levels,
        public array $offsets,
        public array $visualOrder,
    ) {
    }

    public function isRtl(): bool
    {
        return ($this->paragraphLevel & 1) === 1;
    }
}
