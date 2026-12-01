<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Errors;
use Drift\Geometry\Scale;

/**
 * 断行 / 对齐 / 行高 / ellipsize。
 *
 * ★ 真测量后端与确定性参考实现共用这份断行算法 ⇒ 差异只可能来自"度量"层，
 *   conformance 抓的是真差异，不是两套排版各自漂移。
 * ★ 贪心断行：放不下就回退到最后一个可断点（由 `Utf8::canBreakBetween()` 给）。
 *
 * @api
 */
final class TextLayout
{
    public const int ELLIPSIS = 0x2026;
    public const int LINE_FEED = 0x0A;

    public function __construct(private readonly TextShaper $shaper)
    {
    }

    public function layout(
        string $text,
        TextStyle $style,
        float $maxWidth,
        Scale $scale,
        FontCollection $collection,
    ): Paragraph {
        return $this->layoutRuns(
            $text,
            $this->shaper->shape($text, $style, $collection, $scale->dpr),
            $style,
            $maxWidth,
            $scale,
            $collection,
        );
    }

    /**
     * 多 span 排版（富文本）。
     *
     * ★ 每个 span 各自整形，run 的 `cluster` / `textStart` 抬到**全文**字节偏移
     *   ⇒ 断行 / 光标 / 选中仍然能用字节偏移映射回原文。
     * ★ 行高按**最大字号**算（把段落 style 的 size 抬上去）—— 否则 span 里一个
     *   24pt 的字会被 14pt 的行高压扁。单段 `layout()` 不走这条路径。
     * ★ `argb = -1` 的 run 保持"用调用方的 `Paint`"（单段路径的既有行为）。
     *
     * @param list<TextSpan> $spans
     */
    public function layoutSpans(
        array $spans,
        TextStyle $paragraphStyle,
        float $maxWidth,
        Scale $scale,
        FontCollection $collection,
    ): Paragraph {
        $maxSize = $paragraphStyle->size;
        foreach ($spans as $span) {
            $size = $span->style->size;
            if ($size > $maxSize) {
                $maxSize = $size;
            }
        }
        if ($maxSize !== $paragraphStyle->size) {
            $paragraphStyle = $paragraphStyle->withSize($maxSize);
        }

        $texts = [];
        $runs = [];
        $offset = 0;
        foreach ($spans as $span) {
            $spanRuns = $this->shaper->shape($span->text, $span->style, $collection, $scale->dpr);
            foreach ($spanRuns as $run) {
                $runs[] = $run->shifted($offset)->withSpan($span->argb, $span->tag, $span->underline, $span->background);
            }
            $offset += strlen($span->text);
            $texts[] = $span->text;
        }

        return $this->layoutRuns(implode('', $texts), $runs, $paragraphStyle, $maxWidth, $scale, $collection);
    }

    /** @param list<GlyphRun> $runs */
    private function layoutRuns(
        string $text,
        array $runs,
        TextStyle $style,
        float $maxWidth,
        Scale $scale,
        FontCollection $collection,
    ): Paragraph {
        $align = $style->align;
        $maxLines = $style->maxLines;
        $ellipsize = $style->ellipsize;

        // 行高与基线取**回退链首**（最匹配的那个 face）—— 空文本也要有行高，否则塌成 0
        $chain = $collection->resolve($style->family, $style->weight, $style->slant);
        if ($chain === []) {
            Errors::report('文本栈：家族「' . $style->family->name . '」没有可用的字体面');
        }
        $primary = $chain[0];

        $metrics = $primary->metrics();
        $lineHeight = $metrics->lineHeight($style->size, $style->lineHeight);
        $baseline = $metrics->baselineOffset($style->size, $style->lineHeight);

        $flat = [];
        foreach ($runs as $run) {
            foreach ($run->glyphs as $glyph) {
                $flat[] = ['g' => $glyph, 'r' => $run];
            }
        }

        $ranges = $this->breakLines($flat, $maxWidth);
        $ellipsisLine = -1;
        if ($maxLines > 0 && count($ranges) > $maxLines) {
            $ranges = array_slice($ranges, 0, $maxLines);
            if ($ellipsize) {
                $ellipsisLine = $maxLines - 1;
            }
        }

        $textLength = strlen($text);
        $ellipsisFace = $collection->faceFor(self::ELLIPSIS, $style->family, $style->weight, $style->slant);
        $ellipsisWidth = $ellipsisFace->glyphAdvance(self::ELLIPSIS) * $style->size + $style->letterSpacing;
        $lineCount = count($ranges);
        $justify = $align === TextAlign::Justify && !is_infinite($maxWidth);

        $lines = [];
        $contentWidth = 0.0;
        foreach ($ranges as $index => [$start, $end]) {
            $width = $this->measure($flat, $start, $end);

            $ellipsis = null;
            if ($index === $ellipsisLine) {
                // 省略号必须放得下：放不下就从行尾回退字形
                $budget = is_infinite($maxWidth) ? INF : max(0.0, $maxWidth - $ellipsisWidth);
                while ($end > $start && $width > $budget) {
                    $end--;
                    $width -= $flat[$end]['g']->advance + $style->letterSpacing;
                }
                $cluster = $end < count($flat) ? $flat[$end]['g']->cluster : $textLength;
                $ellipsis = $this->ellipsisRun($ellipsisFace, $style, $cluster);
                $width += $ellipsis->width;
            }

            // 末行不拉伸（排版惯例：最后一行左对齐）
            $stretch = $justify && $index < $lineCount - 1 ? max(0.0, $maxWidth - $width) : 0.0;
            $lineRuns = $this->sliceRuns($flat, $start, $end, $stretch);
            if ($ellipsis !== null) {
                $lineRuns[] = $ellipsis;
            }

            $textStart = $start < count($flat) ? $flat[$start]['g']->cluster : $textLength;
            $textEnd = $end < count($flat) ? $flat[$end]['g']->cluster : $textLength;
            $top = $index * $lineHeight;

            $lines[] = new TextLine(
                $lineRuns,
                $top,
                $top + $baseline,
                $lineHeight,
                $width,
                $this->alignOffset($align, $width, $maxWidth),
                $textStart,
                $textEnd - $textStart
            );
            $contentWidth = max($contentWidth, $width);
        }

        return new Paragraph(
            $text,
            $lines,
            is_infinite($maxWidth) ? $contentWidth : min($maxWidth, $contentWidth),
            count($lines) * $lineHeight,
            $style,
            $maxWidth
        );
    }

    /**
     * 贪心断行。
     *
     * ★ **只在可断点断行**：拉丁词内部没有断点，所以放不下的整词**溢出**而不是被
     *   劈开（溢出策略是契约）。CJK 的字边界处处可断，所以中文永远能折。
     *   ⇒ "溢出了"与"断错位置"是两种症状，各有确定来源。
     *
     * ★ 溢出判定必须**早于**本位置的断点登记：否则本位置刚登记的断点会把溢出的
     *   那个字形一起吞进上一行（实测 bug）。
     *
     * @param list<array{g: Glyph, r: GlyphRun}> $flat
     * @return list<array{0: int, 1: int}> 每行的 [起, 止) 在 $flat 上的下标
     */
    private function breakLines(array $flat, float $maxWidth): array
    {
        $count = count($flat);
        if ($count === 0) {
            return [[0, 0]];
        }

        $lines = [];
        $lineStart = 0;
        $lastBreak = -1;
        $pen = 0.0;
        $index = 0;

        while ($index < $count) {
            $codepoint = $flat[$index]['g']->codepoint;

            if ($codepoint === self::LINE_FEED) {
                $lines[] = [$lineStart, $index];
                $index++;
                $lineStart = $index;
                $pen = 0.0;
                $lastBreak = -1;
                continue;
            }

            $pen += $flat[$index]['g']->advance + $flat[$index]['r']->style->letterSpacing;

            if (!is_infinite($maxWidth) && $pen > $maxWidth && $lastBreak > $lineStart) {
                $lines[] = [$lineStart, $lastBreak];
                $lineStart = $lastBreak;
                $index = $lastBreak;
                $pen = 0.0;
                $lastBreak = -1;
                continue;
            }

            if ($index + 1 < $count
                && Utf8::canBreakBetween($codepoint, $flat[$index + 1]['g']->codepoint)
                && !self::leavesForbiddenBoundary($flat, $index + 1)) {
                $lastBreak = $index + 1;
            }

            $index++;
        }

        $lines[] = [$lineStart, $count];

        return $this->trimWhitespace($lines, $flat);
    }

    /**
     * 在 `$breakIndex` 处断行，会不会让禁则标点露到**行首或行尾**？
     *
     * ★ `trimWhitespace()` 会吃掉行首与行尾空白，于是"中 + 空格 + ！"会把 ！ 推到
     *   下行行首，"（ + 空格 + 中"会把（留在上行行尾。两侧都要按**trim 之后真正
     *   相邻**的码位复核禁则。`canBreakBetween()` 只认传入的相邻一对，看不到空白
     *   后面，所以补眼放在持有整段字形的断行循环里，而不是改那个纯谓词（A106 复审）。
     *
     * @param list<array{g: Glyph, r: GlyphRun}> $flat
     */
    private static function leavesForbiddenBoundary(array $flat, int $breakIndex): bool
    {
        $count = \count($flat);
        if ($breakIndex <= 0 || $breakIndex >= $count) {
            return false;
        }

        // 上一行的最后一个可见码位：从断点前一位起吃掉会被 trim 的行尾空白
        $beforeIndex = $breakIndex - 1;
        while ($beforeIndex >= 0 && Utf8::isWhitespace($flat[$beforeIndex]['g']->codepoint)) {
            $beforeIndex--;
        }
        // 下一行的第一个可见码位：从断点起吃掉会被 trim 的行首空白
        $afterIndex = $breakIndex;
        while ($afterIndex < $count && Utf8::isWhitespace($flat[$afterIndex]['g']->codepoint)) {
            $afterIndex++;
        }
        // 一侧全是空白 ⇒ trim 后没有可见码位可露禁则
        if ($beforeIndex < 0 || $afterIndex >= $count) {
            return false;
        }

        return !Utf8::allowsLineBoundary(
            $flat[$beforeIndex]['g']->codepoint,
            $flat[$afterIndex]['g']->codepoint,
        );
    }

    /**
     * 行首 / 行尾空白不参与排版：断点落在空白之后，所以空白会留成上一行的尾部。
     *
     * @param list<array{0: int, 1: int}> $lines
     * @param list<array{g: Glyph, r: GlyphRun}> $flat
     * @return list<array{0: int, 1: int}>
     */
    private function trimWhitespace(array $lines, array $flat): array
    {
        $trimmed = [];
        foreach ($lines as $position => [$start, $end]) {
            while ($end > $start && Utf8::isWhitespace($flat[$end - 1]['g']->codepoint)) {
                $end--;
            }
            if ($position > 0) {
                while ($start < $end && Utf8::isWhitespace($flat[$start]['g']->codepoint)) {
                    $start++;
                }
            }
            $trimmed[] = [$start, $end];
        }
        return $trimmed;
    }

    /** @param list<array{g: Glyph, r: GlyphRun}> $flat */
    private function measure(array $flat, int $start, int $end): float
    {
        $width = 0.0;
        for ($i = $start; $i < $end; $i++) {
            $width += $flat[$i]['g']->advance + $flat[$i]['r']->style->letterSpacing;
        }
        return $width;
    }

    /**
     * 把 [start, end) 的字形按**所属 run** 切回若干 `GlyphRun`。
     *
     * `$stretch` > 0 时把富余宽度摊到空白上（没有空白就摊到字形之间）—— 这就是
     * `TextAlign::Justify` 的落点：拉伸改变的是**步进**，不是别的什么。
     *
     * @param list<array{g: Glyph, r: GlyphRun}> $flat
     * @return list<GlyphRun>
     */
    private function sliceRuns(array $flat, int $start, int $end, float $stretch): array
    {
        $gapCount = 0;
        for ($i = $start; $i < $end; $i++) {
            if (Utf8::isWhitespace($flat[$i]['g']->codepoint)) {
                $gapCount++;
            }
        }
        $glyphCount = $end - $start;
        $share = 0.0;
        if ($stretch > 0.0 && $glyphCount > 1) {
            $share = $gapCount > 0 ? $stretch / $gapCount : $stretch / ($glyphCount - 1);
        }

        $runs = [];
        $glyphs = [];
        $active = null;
        $width = 0.0;

        for ($i = $start; $i < $end; $i++) {
            $glyph = $flat[$i]['g'];
            $owner = $flat[$i]['r'];
            if ($active !== $owner) {
                if ($active !== null) {
                    $runs[] = $this->makeRun($glyphs, $active->face, $active->style, $width, $active->argb, $active->tag, $active->underline, $active->background);
                }
                $active = $owner;
                $glyphs = [];
                $width = 0.0;
            }

            $advance = $glyph->advance + $owner->style->letterSpacing;
            if ($share > 0.0) {
                if ($gapCount > 0) {
                    if (Utf8::isWhitespace($glyph->codepoint)) {
                        $advance += $share;
                    }
                } elseif ($i < $end - 1) {
                    $advance += $share;
                }
            }
            $glyphs[] = $glyph->withAdvance($advance);
            $width += $advance;
        }
        if ($active !== null) {
            $runs[] = $this->makeRun($glyphs, $active->face, $active->style, $width, $active->argb, $active->tag, $active->underline, $active->background);
        }

        return $runs;
    }

    /** @param list<Glyph> $glyphs */
    private function makeRun(array $glyphs, FontFace $face, TextStyle $style, float $width, int $argb = -1, string $tag = '', bool $underline = false, int $background = -1): GlyphRun
    {
        $first = $glyphs[0];
        $last = $glyphs[count($glyphs) - 1];
        $start = $first->cluster;

        return new GlyphRun(
            $glyphs,
            $face,
            $style,
            $width,
            $start,
            $last->cluster + Utf8::byteLength($last->codepoint) - $start,
            $argb,
            $tag,
            $underline,
            $background,
        );
    }

    private function ellipsisRun(FontFace $face, TextStyle $style, int $cluster): GlyphRun
    {
        $advance = $face->glyphAdvance(self::ELLIPSIS) * $style->size;
        $glyph = new Glyph(self::ELLIPSIS, $advance, 0.0, 0.0, $cluster);

        return new GlyphRun(
            [$glyph],
            $face,
            $style,
            $advance + $style->letterSpacing,
            $cluster,
            Utf8::byteLength(self::ELLIPSIS)
        );
    }

    private function alignOffset(TextAlign $align, float $lineWidth, float $maxWidth): float
    {
        if (is_infinite($maxWidth)) {
            return 0.0;
        }
        return match ($align) {
            // Justify 的富余已经在 sliceRuns 里摊成步进，这里不再偏移
            TextAlign::Start, TextAlign::Justify => 0.0,
            TextAlign::Center => max(0.0, ($maxWidth - $lineWidth) / 2.0),
            TextAlign::End => max(0.0, $maxWidth - $lineWidth),
        };
    }
}
