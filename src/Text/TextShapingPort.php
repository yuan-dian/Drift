<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 文本整形端口：按字体面把一段 UTF-8 字节区间整形成字形序列。
 *
 * ★ 文本系统决定字体面、回退与脚本分段（`DeterministicShaper`），端口只做同一面内的
 *   GSUB/GPOS（kerning、ligature、mark 定位、特性开关）—— 后端只按 `fontKey + glyphId` 画。
 * ★ 返回空数组 = 无法整形（无桥 / 字体打不开）⇒ 调用方退回逐码点确定性度量。
 *
 * @api extension
 */
interface TextShapingPort
{
    /**
     * @return list<ShapedGlyph> 度量为字体单位
     */
    public function shape(ShapeRequest $request): array;
}
