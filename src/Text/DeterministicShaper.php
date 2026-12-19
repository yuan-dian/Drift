<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 塑形的确定性实现（可选接整形端口）。
 *
 * ★ 按回退链把文本切成多 run（拉丁 → CJK），每 run 一个 face；回退单位是
 *   **字素**：整字素共用同一 face，mark 与基字不会被 run 边界切开 —— HarfBuzz
 *   的 mark 定位 / ligature 只在同一 face 内有效，跨面就静默失效。
 * ★ 逻辑单位塑形：advance 不乘 dpr、不取整，布局与 DPR 无关；栅格化时才量化。
 * ★ 给了 `TextShapingPort` 且 face 是 `ttf:` 面时，run 内交端口整形（kerning /
 *   ligature / mark 定位），度量从字体单位换算成逻辑单位；端口不可用或输出不可信
 *   时退回逐码点确定性度量（解释器与无桥环境行为不变）。
 *
 * @api
 */
final class DeterministicShaper implements TextShaper
{
    public function __construct(private readonly ?TextShapingPort $shaping = null)
    {
    }

    public function shape(string $text, TextStyle $style, FontCollection $collection): array
    {
        // 链只取决于样式，不取决于码位 ⇒ 一次 resolve 就够。
        $chain = $collection->resolve($style->family, $style->weight, $style->slant);

        // 第一步：按字素边界分组。整组是回退与 run 切分的最小单位。
        $clusters = [];
        $group = [];
        foreach (Utf8::decode($text) as [$codepoint, $offset, $size]) {
            if ($group !== [] && Grapheme::isBoundary($text, $offset)) {
                $clusters[] = $group;
                $group = [];
            }
            $group[] = [$codepoint, $offset, $size];
        }
        if ($group !== []) {
            $clusters[] = $group;
        }

        // 第二步：整组选 face，相邻同 face 的字素并入同一 run。
        $runs = [];
        $face = null;
        $chars = [];
        $start = 0;
        $length = 0;
        foreach ($clusters as $cluster) {
            $current = $this->faceForCluster($cluster, $chain, $collection, $style);
            if ($face !== $current) {
                if ($face !== null) {
                    $runs[] = $this->buildRun($face, $chars, $style, $start, $length, $text);
                }
                $face = $current;
                $chars = [];
                $start = $cluster[0][1];
                $length = 0;
            }
            foreach ($cluster as [$codepoint, $offset, $size]) {
                $chars[] = [$codepoint, $offset, $size];
                $length += $size;
            }
        }
        if ($face !== null) {
            $runs[] = $this->buildRun($face, $chars, $style, $start, $length, $text);
        }

        return $runs;
    }

    /**
     * 为一个字素选 face：优先整组覆盖，否则退回基字 face。
     *
     * ★ 整组覆盖优先：宁可让基字退到链上次级 face，也要让 mark 与基字同面；按链序取
     *   第一个覆盖整组的 face，于是"最优先且覆盖整组"仍是首选，单码位字素则退化为
     *   原 `faceFor()` 行为（链首覆盖即用链首）。
     * ★ 退回基字：链上无面覆盖整组时基字仍用最合适的 face；缺 mark 字形就走 notdef，
     *   好过把基字让给一个只含 mark 的面。
     *
     * @param list<array{int, int, int}> $chars 同一字素的码位 `[码位, 字节偏移, 字节长度]`
     * @param list<FontFace> $chain
     */
    private function faceForCluster(
        array $chars,
        array $chain,
        FontCollection $collection,
        TextStyle $style,
    ): FontFace {
        foreach ($chain as $face) {
            if ($this->coversAll($face, $chars)) {
                return $face;
            }
        }

        return $collection->faceFor($chars[0][0], $style->family, $style->weight, $style->slant);
    }

    /** @param list<array{int, int, int}> $chars */
    private function coversAll(FontFace $face, array $chars): bool
    {
        foreach ($chars as [$codepoint]) {
            if (!$face->hasGlyph($codepoint)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array{int, int, int}> $chars 每码位 `[码位, 字节偏移, 字节长度]`
     */
    private function buildRun(
        FontFace $face,
        array $chars,
        TextStyle $style,
        int $start,
        int $length,
        string $text,
    ): GlyphRun {
        $glyphs = $this->shapeWithPort($face, $chars, $style, $start, $length, $text);
        if ($glyphs === null) {
            $glyphs = [];
            foreach ($chars as [$codepoint, $offset, $size]) {
                $advance = $face->glyphAdvance($codepoint) * $style->size;
                $glyphs[] = new Glyph($codepoint, $face->glyphId($codepoint), $advance, 0.0, 0.0, $offset, $offset + $size);
            }
        }

        $width = 0.0;
        foreach ($glyphs as $glyph) {
            $width += $glyph->advance + $style->letterSpacing;
        }
        return new GlyphRun($glyphs, $face, $style, $width, $start, $length);
    }

    /**
     * @param list<array{int, int, int}> $chars
     * @return list<Glyph>|null null = 无端口 / 面不可整形 / 输出不可信 ⇒ 逐码点
     */
    private function shapeWithPort(
        FontFace $face,
        array $chars,
        TextStyle $style,
        int $start,
        int $length,
        string $text,
    ): ?array {
        if ($this->shaping === null) {
            return null;
        }
        $fontKey = $face->fontKey();
        if (!\str_starts_with($fontKey, 'ttf:')) {
            return null;
        }
        $upem = $face->unitsPerEm();
        if ($upem <= 0) {
            return null;
        }

        $shaped = $this->shaping->shape($fontKey, $text, $start, $length);
        $count = \count($shaped);
        if ($count === 0) {
            return null;
        }
        $endByte = $start + $length;
        if ($shaped[0]->cluster < $start || $shaped[$count - 1]->cluster >= $endByte) {
            return null;
        }

        $codepointAt = [];
        foreach ($chars as [$codepoint, $offset]) {
            $codepointAt[$offset] = $codepoint;
        }

        // cluster 区间：同一 cluster 的连续字形共享终点，最后一个到 run 末尾。
        $ends = [];
        $next = $endByte;
        for ($i = $count - 1; $i >= 0; --$i) {
            $cluster = $shaped[$i]->cluster;
            $ends[$i] = $next;
            if ($i > 0 && $shaped[$i - 1]->cluster < $cluster) {
                $next = $cluster;
            }
        }

        $scale = $style->size / (float)$upem;
        $glyphs = [];
        for ($i = 0; $i < $count; ++$i) {
            $g = $shaped[$i];
            if (!isset($codepointAt[$g->cluster])) {
                return null;
            }
            $glyphs[] = new Glyph(
                $codepointAt[$g->cluster],
                $g->glyphId,
                $g->advance * $scale,
                $g->offsetX * $scale,
                $g->offsetY * $scale,
                $g->cluster,
                $ends[$i],
            );
        }
        return $glyphs;
    }
}
