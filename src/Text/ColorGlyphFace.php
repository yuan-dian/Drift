<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 彩色字形面：自带颜色的字形（COLR/CPAL、CBDT/CBLC、sbix）。
 *
 * ★ Skia 后端不需要它：引擎按 `fontKey + glyphId` 直接画彩色字形；软光栅没有
 *   引擎，经 `colorGlyphLayers()` 取 COLR v0 图层自己填色。
 * ★ `colorFormat()` 用于回退链挑选（彩色字体进全局 fallback）与软光栅诊断。
 *
 * @api extension
 */
interface ColorGlyphFace extends FontFace
{
    /** 彩色字形格式：`colr` / `cbdt` / `sbix`；无彩色表 ⇒ `null` */
    public function colorFormat(): ?string;

    /**
     * COLR v0 图层（软光栅用）：每层一个调色板色 + em 空间 TrueType 轮廓。
     *
     * 轮廓保留二次曲线点 `[x, y, onCurve]`（TrueType 原生表示，首尾与隐含中点
     * 规则归光栅器）；坐标 y 向上、原点在笔位基线、单位 1em；`argb = -1` 表示
     * 用文字前景色（COLR 的 `0xFFFF` 调色板下标）。
     * 无 COLR / 非彩色基字形 / 该格式不是 COLR ⇒ `null`。
     *
     * @return list<array{argb: int, contours: list<list<array{float, float, bool}>>}>|null
     */
    public function colorGlyphLayers(int $glyphId): ?array;
}
