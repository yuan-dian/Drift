<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 一个可用的字体面（§8.1 第一层：`FontManager` 注册的实体）。
 *
 * ★ **度量归一化**：`glyphAdvance()` 一律返回 **em 的倍数**，`metrics()` 同理 ——
 *   于是"1 个单位 = 1 em"在任何字体上都成立，上层不必知道 `unitsPerEm`。
 *
 * @api extension
 */
interface FontFace
{
    public function familyName(): string;

    public function weight(): FontWeight;

    public function slant(): FontSlant;

    public function width(): FontWidth;

    /** 归一化度量（em 的倍数） */
    public function metrics(): FontMetrics;

    public function unitsPerEm(): int;

    public function hasGlyph(int $codepoint): bool;

    /**
     * 后端资源键：`ttf:<faceIndex>:<轴坐标>:<路径>` 指到具体字体面（后端按它打开
     * 同一份字体并施加集合下标 / 轴坐标）；内置位图面 / 兜底面返回 `bitmap:*` / `notdef`。
     */
    public function fontKey(): string;

    /** 码位 → 该面内的字形号；`0` = 此面没有该字形 */
    public function glyphId(int $codepoint): int;

    /** 步进宽度，**em 的倍数** */
    public function glyphAdvance(int $codepoint): float;

    /**
     * 按字形号光栅成覆盖位图（`$glyphId` 来自本面 `glyphId()` / 整形输出；
     * `0` 或缺位图 ⇒ null，不静默画方框）。后端只按字形号取字形，不再猜码位。
     */
    public function rasterizeGlyph(int $glyphId, float $pixelSize): ?GlyphBitmap;
}
