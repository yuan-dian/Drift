<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Errors;

/**
 * 断行 / 对齐 / 行高 / ellipsize。
 *
 * ★ 真测量后端与确定性参考实现共用这份断行算法 ⇒ 差异只可能来自"度量"层，
 *   conformance 抓的是真差异，不是两套排版各自漂移。
 * ★ 贪心断行：放不下就回退到最后一个可断点（由 `Utf8::canBreakBetween()` 给）。
 * ★ 布局 DPR 无关：字形步进是逻辑单位分数，设备量化留到绘制侧。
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
        FontCollection $collection,
    ): Paragraph {
        return $this->layoutRuns(
            $text,
            $this->shaper->shape($text, $style, $collection),
            $style,
            $maxWidth,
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
            $spanRuns = $this->shaper->shape($span->text, $span->style, $collection);
            foreach ($spanRuns as $run) {
                $runs[] = $run->shifted($offset)->withSpan($span->argb, $span->tag, $span->underline, $span->background);
            }
            $offset += strlen($span->text);
            $texts[] = $span->text;
        }

        return $this->layoutRuns(implode('', $texts), $runs, $paragraphStyle, $maxWidth, $collection);
    }

    /** @param list<GlyphRun> $runs */
    private function layoutRuns(
        string $text,
        array $runs,
        TextStyle $style,
        float $maxWidth,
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

        // 摊平成**平行数组**，不是「每字形一个 `['g'=>…, 'r'=>…]`」：断行、量宽、切 run
        // 要逐字走好几趟，每趟一次哈希查找 + 一次对象跳转就是每字符几百纳秒。
        // `$cum` 是前缀和 ⇒ 行宽 = `$cum[$end] - $cum[$start]`，不再多趟重新累加。
        $glyphs = [];
        $owner = [];
        $spacing = [];
        $runFirst = [];
        $runLast = [];
        $cum = [0.0];
        $i = 0;
        foreach ($runs as $index => $run) {
            $ls = $run->style->letterSpacing;
            $runFirst[$index] = $i;
            foreach ($run->glyphs as $glyph) {
                $glyphs[] = $glyph;
                $owner[] = $index;
                $spacing[] = $ls;
                $i++;
                $cum[] = $cum[$i - 1] + $glyph->advance + $ls;
            }
            $runLast[$index] = $i - 1;
        }

        // 单行快路：没有硬换行且总量放得下 ⇒ 不必逐字走断行循环。这是绝大多数情形
        // （标签、单元格、按钮文字），而断行循环的每字符成本是塑形的两倍。
        // 累加顺序与 `breakLines()` 内的 `$pen` 完全一致 ⇒ 两者不会在边界上分歧。
        $ranges = $maxWidth >= $cum[$i] && !str_contains($text, "\n")
            ? $this->trimWhitespace([[0, $i]], $glyphs)
            : $this->breakLines($glyphs, $spacing, $maxWidth);
        $count = $i;
        $ellipsisLine = -1;
        if ($maxLines > 0 && count($ranges) > $maxLines) {
            $ranges = array_slice($ranges, 0, $maxLines);
            if ($ellipsize) {
                $ellipsisLine = $maxLines - 1;
            }
        }

        $textLength = strlen($text);
        $lineCount = count($ranges);
        $justify = $align === TextAlign::Justify && !is_infinite($maxWidth);

        // 省略号只在真要截断时才查：查它要过一次回退链 + 一次步进（实测 ~1µs/次排版），
        // 而绝大多数排版没有省略号。
        $ellipsisFace = null;
        $ellipsisWidth = 0.0;
        if ($ellipsisLine >= 0) {
            $ellipsisFace = $collection->faceFor(self::ELLIPSIS, $style->family, $style->weight, $style->slant);
            $ellipsisWidth = $ellipsisFace->glyphAdvance(self::ELLIPSIS) * $style->size + $style->letterSpacing;
        }

        $lines = [];
        $contentWidth = 0.0;
        foreach ($ranges as $index => [$start, $end]) {
            $width = $cum[$end] - $cum[$start];

            $ellipsis = null;
            if ($index === $ellipsisLine && $ellipsisFace !== null) {
                // 省略号必须放得下：放不下就从行尾回退字形
                $budget = is_infinite($maxWidth) ? INF : max(0.0, $maxWidth - $ellipsisWidth);
                while ($end > $start && $width > $budget) {
                    // 整字素退：同 cluster 的字形要么一起走，要么一起留 —— 逐个退会把
                    // 基字留下、mark 甩掉（或反过来），省略号旁挂一个孤立重音。
                    $cluster = $glyphs[$end - 1]->cluster;
                    while ($end > $start && $glyphs[$end - 1]->cluster === $cluster) {
                        $end--;
                        $width -= $glyphs[$end]->advance + $spacing[$end];
                    }
                }
                $cluster = $end < $count ? $glyphs[$end]->cluster : $textLength;
                $ellipsis = $this->ellipsisRun($ellipsisFace, $style, $cluster);
                $width += $ellipsis->width;
            }

            // 末行不拉伸（排版惯例：最后一行左对齐）
            $stretch = $justify && $index < $lineCount - 1 ? max(0.0, $maxWidth - $width) : 0.0;
            $lineRuns = $this->sliceRuns($runs, $owner, $glyphs, $spacing, $runFirst, $runLast, $start, $end, $stretch);
            if ($ellipsis !== null) {
                $lineRuns[] = $ellipsis;
            }

            $textStart = $start < $count ? $glyphs[$start]->cluster : $textLength;
            $textEnd = $end < $count ? $glyphs[$end]->cluster : $textLength;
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
     * @param list<Glyph> $glyphs
     * @param list<float> $spacing 每字形的字距（同 run 内相同，摊平时按字形存一份）
     * @return list<array{0: int, 1: int}> 每行的 [起, 止) 在 `$glyphs` 上的下标
     */
    private function breakLines(array $glyphs, array $spacing, float $maxWidth): array
    {
        $count = \count($glyphs);
        if ($count === 0) {
            return [[0, 0]];
        }

        $lines = [];
        $lineStart = 0;
        $lastBreak = -1;
        $pen = 0.0;
        $index = 0;

        while ($index < $count) {
            $codepoint = $glyphs[$index]->codepoint;

            if ($codepoint === self::LINE_FEED) {
                $lines[] = [$lineStart, $index];
                $index++;
                $lineStart = $index;
                $pen = 0.0;
                $lastBreak = -1;
                continue;
            }

            $pen += $glyphs[$index]->advance + $spacing[$index];

            if (!is_infinite($maxWidth) && $pen > $maxWidth && $lastBreak > $lineStart) {
                $lines[] = [$lineStart, $lastBreak];
                $lineStart = $lastBreak;
                $index = $lastBreak;
                $pen = 0.0;
                $lastBreak = -1;
                continue;
            }

            if ($index + 1 < $count
                && self::isGraphemeBoundary($glyphs, $index + 1)
                && Utf8::canBreakBetween($codepoint, $glyphs[$index + 1]->codepoint)
                && !self::leavesForbiddenBoundary($glyphs, $index + 1)) {
                $lastBreak = $index + 1;
            }

            $index++;
        }

        $lines[] = [$lineStart, $count];

        return $this->trimWhitespace($lines, $glyphs);
    }

    /**
     * 字形边界 `$index` 是否是字素边界（能否在这里断行）。
     *
     * ★ 整形把一个字素摊成多字形时（combining mark 共享 cluster、ZWJ emoji），
     *   相邻字形可能同属一个 cluster：在它们之间断开，会把重音甩到下一行行首。
     *   判据是 cluster 区间**首尾相接**：前字形的 `clusterEnd` 恰等于后字形的
     *   `cluster` 才是字素边界；区间重叠（同 cluster）或留缝都不算。
     * ★ 一项例外：`codepoint = U+FFFD` 的畸形字形没有 cluster 区间，按码位逐字
     *   处理，`clusterEnd()` 由 `byteLength()` 推出，仍是相接的。
     *
     * @param list<Glyph> $glyphs
     */
    private static function isGraphemeBoundary(array $glyphs, int $index): bool
    {
        if ($index <= 0 || $index >= \count($glyphs)) {
            return false;
        }

        return $glyphs[$index - 1]->clusterEnd() === $glyphs[$index]->cluster;
    }

    /**
     * 在 `$breakIndex` 处断行，会不会让禁则标点露到**行首或行尾**？
     *
     * ★ `trimWhitespace()` 会吃掉行首与行尾空白，于是"中 + 空格 + ！"会把 ！ 推到
     *   下行行首，"（ + 空格 + 中"会把（留在上行行尾。两侧都要按**trim 之后真正
     *   相邻**的码位复核禁则。`canBreakBetween()` 只认传入的相邻一对，看不到空白
     *   后面，所以补眼放在持有整段字形的断行循环里，而不是改那个纯谓词（A106 复审）。
     *
     * @param list<Glyph> $glyphs
     */
    private static function leavesForbiddenBoundary(array $glyphs, int $breakIndex): bool
    {
        $count = \count($glyphs);
        if ($breakIndex <= 0 || $breakIndex >= $count) {
            return false;
        }

        // 上一行的最后一个可见码位：从断点前一位起吃掉会被 trim 的行尾空白
        $beforeIndex = $breakIndex - 1;
        while ($beforeIndex >= 0 && Utf8::isWhitespace($glyphs[$beforeIndex]->codepoint)) {
            $beforeIndex--;
        }
        // 下一行的第一个可见码位：从断点起吃掉会被 trim 的行首空白
        $afterIndex = $breakIndex;
        while ($afterIndex < $count && Utf8::isWhitespace($glyphs[$afterIndex]->codepoint)) {
            $afterIndex++;
        }
        // 一侧全是空白 ⇒ trim 后没有可见码位可露禁则
        if ($beforeIndex < 0 || $afterIndex >= $count) {
            return false;
        }

        return !Utf8::allowsLineBoundary(
            $glyphs[$beforeIndex]->codepoint,
            $glyphs[$afterIndex]->codepoint,
        );
    }

    /**
     * 行首 / 行尾空白不参与排版：断点落在空白之后，所以空白会留成上一行的尾部。
     *
     * @param list<array{0: int, 1: int}> $lines
     * @param list<Glyph> $glyphs
     * @return list<array{0: int, 1: int}>
     */
    private function trimWhitespace(array $lines, array $glyphs): array
    {
        $trimmed = [];
        foreach ($lines as $position => [$start, $end]) {
            while ($end > $start && Utf8::isWhitespace($glyphs[$end - 1]->codepoint)) {
                $end--;
            }
            if ($position > 0) {
                while ($start < $end && Utf8::isWhitespace($glyphs[$start]->codepoint)) {
                    $start++;
                }
            }
            $trimmed[] = [$start, $end];
        }
        return $trimmed;
    }

    /**
     * 把 [start, end) 的字形按**所属 run** 切回若干 `GlyphRun`。
     *
     * `$stretch` > 0 时把富余宽度摊到空白上（没有空白就摊到字形之间）—— 这就是
     * `TextAlign::Justify` 的落点：拉伸改变的是**步进**，不是别的什么。
     *
     * ★ **单 run 全覆盖 + 无字距 + 无拉伸 ⇒ 原样复用塑形出的那个 run**：宽度、
     *   `textStart`、`textLength` 与 `makeRun()` 逐字段同解，不必逐字重建字形。
     *   字距非零时才必须重建 —— 切出来的字形把字距**烘进 advance**，而塑形产物没有。
     *
     * @param list<GlyphRun> $runs
     * @param list<int> $owner 每字形所属 run 的下标
     * @param list<Glyph> $glyphs
     * @param list<float> $spacing
     * @param list<int> $runFirst 每个 run 的首字形下标
     * @param list<int> $runLast 每个 run 的末字形下标
     * @return list<GlyphRun>
     */
    private function sliceRuns(
        array $runs,
        array $owner,
        array $glyphs,
        array $spacing,
        array $runFirst,
        array $runLast,
        int $start,
        int $end,
        float $stretch,
    ): array {
        if ($end <= $start) {
            return [];
        }

        $only = $owner[$start];
        if ($stretch <= 0.0
            && $spacing[$start] === 0.0
            && $start === $runFirst[$only]
            && $end === $runLast[$only] + 1) {
            return [$runs[$only]];
        }

        $gapCount = 0;
        for ($i = $start; $i < $end; $i++) {
            if (Utf8::isWhitespace($glyphs[$i]->codepoint)) {
                $gapCount++;
            }
        }
        $glyphCount = $end - $start;
        $share = 0.0;
        if ($stretch > 0.0 && $glyphCount > 1) {
            $share = $gapCount > 0 ? $stretch / $gapCount : $stretch / ($glyphCount - 1);
        }

        $result = [];
        $buffer = [];
        $active = -1;
        $width = 0.0;

        for ($i = $start; $i < $end; $i++) {
            $glyph = $glyphs[$i];
            $index = $owner[$i];
            if ($active !== $index) {
                if ($active >= 0) {
                    $result[] = $this->makeRun($buffer, $runs[$active], $width);
                }
                $active = $index;
                $buffer = [];
                $width = 0.0;
            }

            $advance = $glyph->advance + $spacing[$i];
            if ($share > 0.0) {
                if ($gapCount > 0) {
                    if (Utf8::isWhitespace($glyph->codepoint)) {
                        $advance += $share;
                    }
                } elseif ($i < $end - 1) {
                    $advance += $share;
                }
            }

            // 步进没变就复用原字形对象（不可变）—— 逐字 new 是这条路上最大的一笔分配。
            $buffer[] = $advance === $glyph->advance ? $glyph : $glyph->withAdvance($advance);
            $width += $advance;
        }
        if ($active >= 0) {
            $result[] = $this->makeRun($buffer, $runs[$active], $width);
        }

        return $result;
    }

    /** @param list<Glyph> $glyphs */
    private function makeRun(array $glyphs, GlyphRun $owner, float $width): GlyphRun
    {
        $first = $glyphs[0];
        $last = $glyphs[\count($glyphs) - 1];
        $start = $first->cluster;

        return new GlyphRun(
            $glyphs,
            $owner->face,
            $owner->style,
            $width,
            $start,
            $last->clusterEnd() - $start,
            $owner->argb,
            $owner->tag,
            $owner->underline,
            $owner->background,
        );
    }

    private function ellipsisRun(FontFace $face, TextStyle $style, int $cluster): GlyphRun
    {
        $advance = $face->glyphAdvance(self::ELLIPSIS) * $style->size;
        $end = $cluster + Utf8::byteLength(self::ELLIPSIS);
        $glyph = new Glyph(self::ELLIPSIS, $face->glyphId(self::ELLIPSIS), $advance, 0.0, 0.0, $cluster, $end);

        return new GlyphRun(
            [$glyph],
            $face,
            $style,
            $advance + $style->letterSpacing,
            $cluster,
            $end - $cluster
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
