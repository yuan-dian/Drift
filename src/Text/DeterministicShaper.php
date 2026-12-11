<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 塑形的确定性实现。
 *
 * ★ 按回退链换 face 把文本切成多 run（拉丁 → CJK），每 run 一个 face。
 * ★ 设备分辨率塑形：步进先乘 dpr 取整再除回来 ⇒ 字形原点落设备像素、无横向
 *   半像素累积误差；返回值仍是逻辑单位，量化只在表面那一处发生。
 *
 * @api
 */
final class DeterministicShaper implements TextShaper
{
    public function shape(string $text, TextStyle $style, FontCollection $collection, float $scale): array
    {
        $device = $scale > 0.0 ? $scale : 1.0;

        // 链只取决于样式，不取决于码位 ⇒ 一次 resolve 就够。
        // ★ 链首覆盖时直接用链首：`faceFor()` 的契约就是"链上第一个含该字形的 face"，
        //   链首既是最优先又覆盖 ⇒ 两者必然同解。只有链首不覆盖才走完整回退。
        //   （旧实现每字符都 `faceFor()`，等于每字符重做一次链解析 + 排序键。）
        $chain = $collection->resolve($style->family, $style->weight, $style->slant);
        $primary = $chain === [] ? null : $chain[0];

        $runs = [];
        $face = null;
        $glyphs = [];
        $start = 0;
        $length = 0;

        foreach (Utf8::decode($text) as [$codepoint, $offset, $size]) {
            $current = $primary !== null && $primary->hasGlyph($codepoint)
                ? $primary
                : $collection->faceFor($codepoint, $style->family, $style->weight, $style->slant);
            if ($face !== $current) {
                if ($face !== null) {
                    $runs[] = $this->run($glyphs, $face, $style, $start, $length);
                }
                $face = $current;
                $glyphs = [];
                $start = $offset;
                $length = 0;
            }

            $advance = round($current->glyphAdvance($codepoint) * $style->size * $device) / $device;
            $glyphs[] = new Glyph($codepoint, $advance, 0.0, 0.0, $offset);
            $length += $size;
        }

        if ($face !== null) {
            $runs[] = $this->run($glyphs, $face, $style, $start, $length);
        }

        return $runs;
    }

    /**
     * @param list<Glyph> $glyphs
     */
    private function run(array $glyphs, FontFace $face, TextStyle $style, int $start, int $length): GlyphRun
    {
        $width = 0.0;
        foreach ($glyphs as $glyph) {
            $width += $glyph->advance + $style->letterSpacing;
        }
        return new GlyphRun($glyphs, $face, $style, $width, $start, $length);
    }
}
