<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Geometry\TextDirection;

/**
 * 文本整形端口：按字体面把一段 UTF-8 字节区间整形成字形序列。
 *
 * ★ 文本系统决定字体面与回退分段（`DeterministicShaper`），端口只做同一面内的
 *   GSUB/GPOS（kerning、ligature、mark 定位）—— 后端只按 `fontKey + glyphId` 画。
 * ★ 返回空数组 = 无法整形（无桥 / 字体打不开）⇒ 调用方退回逐码点确定性度量。
 *
 * @api extension
 */
interface TextShapingPort
{
    /**
     * @param string $fontKey `FontFace::fontKey()`（`ttf:<路径>`）
     * @param string $text 完整文本（UTF-8）
     * @param int $start 字节起始偏移
     * @param int $length 字节长度
     * @param TextDirection $direction run 方向（HarfBuzz RTL 输出视觉顺序，调用方按需反转）
     * @return list<ShapedGlyph> 度量为字体单位
     */
    public function shape(
        string $fontKey,
        string $text,
        int $start,
        int $length,
        TextDirection $direction,
    ): array;
}
