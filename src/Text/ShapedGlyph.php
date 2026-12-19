<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 整形输出的一个字形：面内字形号 + 源文本字节偏移 + **字体单位**度量。
 *
 * ★ `cluster` 是相对整段文本的 UTF-8 字节偏移（与 Drift 的字节偏移同一把尺）；
 *   区间终点由相邻字形推导（`DeterministicShaper` 换算成 `Glyph::$clusterEnd`）。
 * ★ 度量不在这里除 `unitsPerEm` 或乘字号：缩放归文本系统，值对象只搬事实。
 *
 * @api
 */
final readonly class ShapedGlyph
{
    public function __construct(
        public int $glyphId,
        public int $cluster,
        public int $advance,
        public int $offsetX = 0,
        public int $offsetY = 0,
    ) {
    }
}
