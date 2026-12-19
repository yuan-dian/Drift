<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Text\GlyphBitmap;

/**
 * 设备字形掩码缓存条目：覆盖率与颜色无关，绘制时按当前颜色混合。
 *
 * 构造时把覆盖率摊成非零墨点表，命中路径只遍历墨点、不再逐像素读空位。
 *
 * @internal
 */
final class GlyphMask implements DeviceResource
{
    /** @var list<array{int, int, int}> 相对位图左上角的 `[x, y, coverage]`（仅非零） */
    public readonly array $ink;

    private readonly int $bytes;

    public function __construct(public readonly GlyphBitmap $bitmap)
    {
        $coverage = $bitmap->coverage;
        $width = $bitmap->width;
        $height = $bitmap->height;
        $ink = [];
        $i = 0;
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++, $i++) {
                $byte = $coverage[$i] ?? '';
                if ($byte !== '' && $byte !== "\x00") {
                    $ink[] = [$x, $y, \ord($byte)];
                }
            }
        }
        $this->ink = $ink;
        $this->bytes = \strlen($coverage) + 32 + \count($ink) * 24;
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    public function release(): void
    {
    }
}
