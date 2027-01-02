<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Diagnostics;
use Drift\Geometry\TextDirection;
use Drift\Text\Unicode\UnicodeData;

/**
 * 塑形的确定性实现（可选接整形端口）。
 *
 * ★ 按回退链把文本切成多 run（拉丁 → CJK），每 run 一个 face；回退单位是
 *   **字素**：整字素共用同一 face，mark 与基字不会被 run 边界切开。
 * ★ 先跑 UAX #9（{@see BidiResolver}）：run 按 **bidi 级别 + face** 切分，每 run
 *   带 `level`。镜像归字形映射：有整形端口时由端口做（HarfBuzz 对 RTL 自己镜像），
 *   逐码点回退时在 `glyphId` 与步进上选镜像码位 —— `Glyph::$codepoint` 恒为源码位。
 *   端口输出（视觉顺序）反转回逻辑顺序 —— `GlyphRun` 的 glyphs 恒为逻辑顺序，
 *   行内重排归排版层。
 * ★ 双向格式控制字符（X9 删除类与隔离符）不送整形，生成零宽字形占位，
 *   保持 cluster 区间连续。
 * ★ 逻辑单位塑形：advance 不乘 dpr、不取整，布局与 DPR 无关。
 *
 * @api
 */
final class DeterministicShaper implements TextShaper
{
    public function __construct(private readonly ?TextShapingPort $shaping = null)
    {
    }

    public function shape(
        string $text,
        TextStyle $style,
        FontCollection $collection,
        ?BidiResult $bidi = null,
    ): array {
        if ($this->shaping === null && $style->features !== []) {
            Diagnostics::degraded(
                'text/features-ignored',
                '没有整形端口（TextShapingPort）：OpenType 特性开关（'
                    . \implode(', ', \array_keys($style->features)) . '）被忽略。'
                    . "\n" . '修法：接入整形端口（AOT 下是 NativeTextShaping），或去掉 features()。',
            );
        }
        $chain = $collection->resolve($style->family, $style->weight, $style->slant, $style->width, $style->variations);
        if ($text === '') {
            return [];
        }
        // 简单单 run 快路（A323）：纯 ASCII 可打印字符 + 汉字/中文标点、LTR、首面全覆盖
        // ⇒ 跳过字素分组 / bidi / 脚本分段 / 逐簇选面，直接整段送整形端口。
        // 覆盖不到、混合脚本、RTL、控制符、组合字素一律回通用路径。
        // ★ 调用方传了段落级 bidi（富文本 `layoutSpans()`）时不能忽略它：只有段落级别与
        //   所有码位级别都为 0 才等价于「无 bidi 的纯 LTR」；RTL 段落里拉丁 span 的
        //   level 是 2，快路给 0 会让 `visualRuns()` 的 L2 反转排错序。
        if (
            $style->direction === TextDirection::Ltr
            && $this->shaping !== null
            && self::bidiIsPlainLtr($bidi)
        ) {
            $fast = $this->shapeSimpleLtr($text, $style, $chain);
            if ($fast !== null) {
                return $fast;
            }
        }
        if ($bidi === null) {
            $bidi = BidiResolver::resolve($text, $style->direction);
        }
        $levels = $bidi->levels;

        // 第一步：按字素边界分组（整组是回退、run 切分与 bidi 级别的最小单位）
        // 纯单码位簇文本（绝大多数）单遍直出：免逐偏移 isBoundary 重解两侧码位。
        $decoded = Utf8::decode($text);
        $clusters = [];
        $standalone = true;
        foreach ($decoded as [$codepoint]) {
            if (!Grapheme::isStandalone($codepoint)) {
                $standalone = false;
                break;
            }
        }
        if ($standalone) {
            foreach ($decoded as $cpIndex => [$codepoint, $offset, $size]) {
                $clusters[] = [[$codepoint, $offset, $size, $cpIndex]];
            }
        } else {
            $group = [];
            $cpIndex = 0;
            foreach ($decoded as [$codepoint, $offset, $size]) {
                if ($group !== [] && Grapheme::isBoundary($text, $offset)) {
                    $clusters[] = $group;
                    $group = [];
                }
                $group[] = [$codepoint, $offset, $size, $cpIndex];
                $cpIndex++;
            }
            if ($group !== []) {
                $clusters[] = $group;
            }
        }

        // 脚本分段：Common/Inherited 继承前一个强脚本，开头则看后一个
        $clusterScripts = self::clusterScripts($clusters);

        // 第二步：整组选 face，按（face, bidi 级别, script）切 run
        $runs = [];
        $face = null;
        $level = 0;
        $script = null;
        $chars = [];
        $start = 0;
        $length = 0;
        foreach ($clusters as $clusterIndex => $cluster) {
            $clusterLevel = $levels[$cluster[0][3]] ?? 0;
            $clusterScript = $clusterScripts[$clusterIndex];

            // 格式控制字符：零宽占位，不送整形
            if (\count($cluster) === 1 && UnicodeData::isBidiControl($cluster[0][0])) {
                if ($face !== null && $chars !== []) {
                    $runs[] = $this->buildRun($face, $chars, $style, $start, $length, $text, $level, $script);
                }
                $face = null;
                $chars = [];
                $cp = $cluster[0][0];
                $off = $cluster[0][1];
                $sz = $cluster[0][2];
                $ctrlFace = $chain[0] ?? $collection->faceFor($cp, $style->family, $style->weight, $style->slant, $style->width, $style->variations);
                $runs[] = new GlyphRun(
                    [new Glyph($cp, 0, 0.0, 0.0, 0.0, $off, $off + $sz)],
                    $ctrlFace,
                    $style,
                    0.0,
                    $off,
                    $sz,
                    -1,
                    '',
                    false,
                    -1,
                    $clusterLevel < 0 ? $bidi->paragraphLevel : $clusterLevel,
                );
                continue;
            }

            $current = $this->faceForCluster($cluster, $chain, $collection, $style);
            if ($face !== $current || $level !== $clusterLevel || $script !== $clusterScript) {
                if ($face !== null && $chars !== []) {
                    $runs[] = $this->buildRun($face, $chars, $style, $start, $length, $text, $level, $script);
                }
                $face = $current;
                $level = $clusterLevel;
                $script = $clusterScript;
                $chars = [];
                $start = $cluster[0][1];
                $length = 0;
            }
            foreach ($cluster as [$codepoint, $offset, $size]) {
                $chars[] = [$codepoint, $offset, $size];
                $length += $size;
            }
        }
        if ($face !== null && $chars !== []) {
            $runs[] = $this->buildRun($face, $chars, $style, $start, $length, $text, $level, $script);
        }

        return $runs;
    }

    /**
     * 段落 bidi 是否「纯 LTR 全 0 级」：`null`（还没解析）或段落级别 0 且每码位 level 0。
     * 有任一非 0 级 ⇒ 快路不可用（快路产出的 run level 恒 0，与通用路径不等价）。
     */
    private static function bidiIsPlainLtr(?BidiResult $bidi): bool
    {
        if ($bidi === null) {
            return true;
        }
        if ($bidi->paragraphLevel !== 0) {
            return false;
        }
        foreach ($bidi->levels as $level) {
            if ($level !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * 简单单 run 快路：ASCII 可打印字符 + 汉字（U+4E00–9FFF）/ 中文标点（U+3000–303F，
     * 排除组合音调符 U+302A–302F）、LTR 且段落 bidi 全 0 级、链首面覆盖全部字符、
     * 整形端口可用。返回 `null` ⇒ 交通用路径。
     *
     * ★ 与通用路径**逐字节等价**：通用路径下这些字符全是单码位字素、bidi level 0、
     *   单一脚本（有汉字 ⇒ Hani；仅 ASCII 有字母 ⇒ Latn；纯数字/标点 ⇒ null），
     *   首面全覆盖 ⇒ 只有一个 run（level 0、face = chain[0]）；端口请求参数、Glyph
     *   字段（cluster 区间 / 码位归属 / 缩放）与 buildRun + shapeWithPort 同式。
     * ★ 不进快路的：ASCII 字母与汉字混排（要按 script 切 run）、RTL、控制符 /
     *   换行 / 组合字素（含 U+302A–302F）、非上述码位、首面覆盖不全（回退可能切多 run）、
     *   无端口、传入非零 bidi 级别（RTL 段落里的 span）。
     *
     * @param list<FontFace> $chain
     * @return list<GlyphRun>|null
     */
    private function shapeSimpleLtr(string $text, TextStyle $style, array $chain): ?array
    {
        $len = \strlen($text);
        $hasHan = false;
        $hasLetter = false;
        $i = 0;
        while ($i < $len) {
            $b = \ord($text[$i]);
            if ($b < 0x80) {
                if ($b < 0x20 || $b === 0x7F) {
                    return null;
                }
                if (($b >= 0x41 && $b <= 0x5A) || ($b >= 0x61 && $b <= 0x7A)) {
                    $hasLetter = true;
                }
                ++$i;
                continue;
            }
            if ($b < 0xE0 || $b > 0xEF || $i + 2 >= $len) {
                return null;
            }
            $b1 = \ord($text[$i + 1]);
            $b2 = \ord($text[$i + 2]);
            if (($b1 & 0xC0) !== 0x80 || ($b2 & 0xC0) !== 0x80) {
                return null;
            }
            $cp = (($b & 0x0F) << 12) | (($b1 & 0x3F) << 6) | ($b2 & 0x3F);
            if ($cp >= 0x4E00 && $cp <= 0x9FFF) {
                $hasHan = true;
                $i += 3;
                continue;
            }
            if ($cp >= 0x3000 && $cp <= 0x303F) {
                // 302A–302F 是组合音调符（Mn/Mc），与基字构成一个字素簇 ⇒ 不是单码位字素
                if ($cp >= 0x302A && $cp <= 0x302F) {
                    return null;
                }
                $i += 3;
                continue;
            }
            return null;
        }
        if ($hasHan && $hasLetter) {
            return null;
        }
        $script = $hasHan ? 'Hani' : ($hasLetter ? 'Latn' : null);

        $face = $chain[0] ?? null;
        if ($face === null) {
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
        if (!$this->simpleFaceCovers($face, $text)) {
            return null;
        }

        $shaped = $this->shaping->shape(new ShapeRequest(
            $fontKey,
            $text,
            0,
            $len,
            TextDirection::Ltr,
            $style->features,
            $script,
        ));
        $count = \count($shaped);
        if ($count === 0) {
            return null;
        }
        if ($shaped[0]->cluster < 0 || $shaped[$count - 1]->cluster >= $len) {
            return null;
        }

        $ends = [];
        $next = $len;
        for ($k = $count - 1; $k >= 0; --$k) {
            $cluster = $shaped[$k]->cluster;
            $ends[$k] = $next;
            if ($k > 0 && $shaped[$k - 1]->cluster < $cluster) {
                $next = $cluster;
            }
        }

        $scale = $style->size / (float) $upem;
        $letterSpacing = $style->letterSpacing;
        $glyphs = [];
        $width = 0.0;
        for ($k = 0; $k < $count; ++$k) {
            $g = $shaped[$k];
            $cp = self::simpleCodepointAt($text, $g->cluster);
            if ($cp < 0) {
                return null;
            }
            $advance = $g->advance * $scale;
            $glyphs[] = new Glyph(
                $cp,
                $g->glyphId,
                $advance,
                $g->offsetX * $scale,
                $g->offsetY * $scale,
                $g->cluster,
                $ends[$k],
            );
            $width += $advance + $letterSpacing;
        }

        return [new GlyphRun($glyphs, $face, $style, $width, 0, $len, -1, '', false, -1, 0)];
    }

    /**
     * 快路的字符覆盖检查：链首面含文本里每个字符（按码位去重，避免长串重复查）。
     */
    private function simpleFaceCovers(FontFace $face, string $text): bool
    {
        $len = \strlen($text);
        $i = 0;
        $seen = [];
        while ($i < $len) {
            $b = \ord($text[$i]);
            if ($b < 0x80) {
                $cp = $b;
                ++$i;
            } else {
                $cp = (($b & 0x0F) << 12)
                    | ((\ord($text[$i + 1]) & 0x3F) << 6)
                    | (\ord($text[$i + 2]) & 0x3F);
                $i += 3;
            }
            if (isset($seen[$cp])) {
                continue;
            }
            $seen[$cp] = true;
            if (!$face->hasGlyph($cp)) {
                return false;
            }
        }

        return true;
    }

    /** 快路的码位解码：只有字节落在码位起点才返回码位，否则 -1（交通用路径） */
    private static function simpleCodepointAt(string $text, int $offset): int
    {
        if ($offset < 0 || $offset >= \strlen($text)) {
            return -1;
        }
        $b = \ord($text[$offset]);
        if ($b < 0x80) {
            return ($b >= 0x20 && $b !== 0x7F) ? $b : -1;
        }
        if ($b < 0xE0 || $b > 0xEF) {
            return -1;   // 快路里只有 3 字节汉字 / 中文标点
        }
        $b1 = \ord($text[$offset + 1] ?? '');
        $b2 = \ord($text[$offset + 2] ?? '');
        if (($b1 & 0xC0) !== 0x80 || ($b2 & 0xC0) !== 0x80) {
            return -1;
        }
        $cp = (($b & 0x0F) << 12) | (($b1 & 0x3F) << 6) | ($b2 & 0x3F);
        $inRange = ($cp >= 0x4E00 && $cp <= 0x9FFF)
            || ($cp >= 0x3000 && $cp <= 0x303F && ($cp < 0x302A || $cp > 0x302F));

        return $inRange ? $cp : -1;
    }

    /**
     * 每个字素簇的脚本：强脚本取自身，Common/Inherited 继承前一个强脚本（开头看后一个）。
     *
     * @param list<list<array{int, int, int, int}>> $clusters
     * @return list<string|null> null = 整段没有强脚本（交给端口推断）
     */
    private static function clusterScripts(array $clusters): array
    {
        $strong = [];
        foreach ($clusters as $i => $cluster) {
            $script = UnicodeData::script($cluster[0][0]);
            $strong[$i] = ($script === 'Zyyy' || $script === 'Zinh' || $script === 'Zzzz') ? null : $script;
        }
        $next = [];
        $carry = null;
        for ($i = \count($clusters) - 1; $i >= 0; --$i) {
            $next[$i] = $carry;
            if ($strong[$i] !== null) {
                $carry = $strong[$i];
            }
        }
        $out = [];
        $prev = null;
        foreach ($clusters as $i => $cluster) {
            if ($strong[$i] !== null) {
                $prev = $strong[$i];
                $out[$i] = $strong[$i];
            } else {
                $out[$i] = $prev ?? $next[$i];
            }
        }

        return $out;
    }

    /**
     * 为一个字素选 face：优先整组覆盖，否则退回基字 face。
     *
     * @param list<array{int, int, int, int}> $chars 同一字素的码位 `[码位, 字节偏移, 字节长度, 码位下标]`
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

        return $collection->faceFor($chars[0][0], $style->family, $style->weight, $style->slant, $style->width, $style->variations);
    }

    /** @param list<array{int, int, int, int}> $chars */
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
        int $level,
        ?string $script = null,
    ): GlyphRun {
        $rtl = ($level & 1) === 1;
        $glyphs = $this->shapeWithPort($face, $chars, $style, $start, $length, $text, $rtl, $script);
        if ($glyphs === null) {
            $glyphs = [];
            foreach ($chars as [$codepoint, $offset, $size]) {
                $mapped = $codepoint;
                if ($rtl) {
                    $mirror = UnicodeData::bidiMirror($codepoint);
                    if ($mirror !== 0 && $face->glyphId($mirror) !== 0) {
                        $mapped = $mirror;
                    }
                }
                $advance = $face->glyphAdvance($mapped) * $style->size;
                $glyphs[] = new Glyph(
                    $codepoint,
                    $face->glyphId($mapped),
                    $advance,
                    0.0,
                    0.0,
                    $offset,
                    $offset + $size,
                );
            }
        }

        $width = 0.0;
        foreach ($glyphs as $glyph) {
            $width += $glyph->advance + $style->letterSpacing;
        }

        return new GlyphRun($glyphs, $face, $style, $width, $start, $length, -1, '', false, -1, $level);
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
        bool $rtl,
        ?string $script,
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

        $codepointAt = [];
        foreach ($chars as [$codepoint, $offset]) {
            $codepointAt[$offset] = $codepoint;
        }

        // 镜像不在 PHP 做：HarfBuzz 对 RTL 文本自己按 Unicode 镜像（rtlm / 码位交换），
        // 这里再预镜像会二次镜像回原形。RTL 输出是视觉顺序（cluster 递减）⇒ 反转回逻辑顺序。
        $request = new ShapeRequest(
            $fontKey,
            $text,
            $start,
            $length,
            $rtl ? TextDirection::Rtl : TextDirection::Ltr,
            $style->features,
            $script,
        );
        $shaped = $this->shaping->shape($request);
        $count = \count($shaped);
        if ($count === 0) {
            return null;
        }
        if ($rtl) {
            // HarfBuzz RTL 输出视觉顺序（cluster 递减）⇒ 反转回逻辑顺序
            $shaped = \array_reverse($shaped);
        }
        $endByte = $start + $length;
        if ($shaped[0]->cluster < $start || $shaped[$count - 1]->cluster >= $endByte) {
            return null;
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
