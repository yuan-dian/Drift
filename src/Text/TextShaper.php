<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Geometry\TextDirection;

/**
 * 塑形：run（文本 + 样式 + 家族）→ glyph 序列（§8.1 第三层）。
 *
 * ★ **逻辑单位塑形**：advance 是逻辑单位（未乘 dpr、不取整），布局因此与 DPR
 *   无关；设备像素量化只在栅格化那一处发生（跨屏换 DPI 不重排）。
 * ★ 一段文本会被切成**多个 run**（拉丁 → CJK → emoji 的回退链），每 run 一个
 *   face。调用方拿到的是 run 列表，不是一个"整体字形数组"。
 *
 * @api extension
 */
interface TextShaper
{
    /**
     * @param BidiResult|null $bidi 已解析的 UAX #9 结果（富文本跨 span 连续时由排版层给）；
     *        `null` = 实现自行按 `$style->direction` 解析
     * @return list<GlyphRun>
     */
    public function shape(
        string $text,
        TextStyle $style,
        FontCollection $collection,
        ?BidiResult $bidi = null,
    ): array;
}
