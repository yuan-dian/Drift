<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Errors;
use Drift\Geometry\TextDirection;
use Drift\Text\Unicode\Data\BidiData;
use Drift\Text\Unicode\UnicodeData;

/**
 * 断行 / 对齐 / 行高 / ellipsize。
 *
 * ★ 真测量后端与确定性参考实现共用这份断行算法 ⇒ 差异只可能来自"度量"层，
 *   conformance 抓的是真差异，不是两套排版各自漂移。
 * ★ 贪心断行：放不下就回退到最后一个可断点（断点由 UAX #14 的 {@see LineBreaker} 给）。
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
        bool $preserveTrailingWhitespace = false,
    ): Paragraph {
        return $this->layoutRuns(
            $text,
            $this->shaper->shape($text, $style, $collection),
            $style,
            $maxWidth,
            $collection,
            $preserveTrailingWhitespace,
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
        foreach ($spans as $span) {
            $texts[] = $span->text;
        }
        $runs = [];
        $offset = 0;
        $fullText = \implode('', $texts);
        // 富文本的 bidi 是段落级的（跨 span 连续）：全文解析一次，按 span 切片下发
        $fullBidi = BidiResolver::resolve($fullText, $paragraphStyle->direction);
        $fullOffsets = $fullBidi->offsets;
        $fullLevels = $fullBidi->levels;
        $cpCount = \count($fullOffsets);
        $cpStart = 0;
        foreach ($spans as $span) {
            $spanLen = \strlen($span->text);
            $spanEnd = $offset + $spanLen;
            while ($cpStart < $cpCount && $fullOffsets[$cpStart] < $offset) {
                $cpStart++;
            }
            $cpEnd = $cpStart;
            while ($cpEnd < $cpCount && $fullOffsets[$cpEnd] < $spanEnd) {
                $cpEnd++;
            }
            $levels = [];
            $offsets = [];
            for ($k = $cpStart; $k < $cpEnd; $k++) {
                $levels[] = $fullLevels[$k];
                $offsets[] = $fullOffsets[$k] - $offset;
            }
            $localBidi = new BidiResult($fullBidi->paragraphLevel, $levels, $offsets, []);
            $spanRuns = $this->shaper->shape($span->text, $span->style, $collection, $localBidi);
            foreach ($spanRuns as $run) {
                $runs[] = $run->shifted($offset)->withSpan($span->argb, $span->tag, $span->underline, $span->background);
            }
            $offset = $spanEnd;
            $cpStart = $cpEnd;
        }

        return $this->layoutRuns($fullText, $runs, $paragraphStyle, $maxWidth, $collection);
    }

    /** @param list<GlyphRun> $runs */
    private function layoutRuns(
        string $text,
        array $runs,
        TextStyle $style,
        float $maxWidth,
        FontCollection $collection,
        bool $preserveTrailingWhitespace = false,
    ): Paragraph {
        $align = $style->align;
        $maxLines = $style->maxLines;
        $ellipsize = $style->ellipsize;

        // 行高与基线取**回退链首**（最匹配的那个 face）—— 空文本也要有行高，否则塌成 0
        $chain = $collection->resolve($style->family, $style->weight, $style->slant, $style->width, $style->variations);
        if ($chain === []) {
            Errors::report('文本栈：家族「' . $style->family->name . '」没有可用的字体面');
        }
        $primary = $chain[0];

        $metrics = $primary->metrics();
        $lineHeight = $metrics->lineHeight($style->size, $style->lineHeight);
        $baseline = $metrics->baselineOffset($style->size, $style->lineHeight);

        // 单行直出：绝大多数单元格/标签（全 LTR、放得下、无硬换行）不必摊平与断行。
        $single = $this->singleLine($text, $runs, $style, $maxWidth, $preserveTrailingWhitespace, $lineHeight, $baseline);
        if ($single !== null) {
            return $single;
        }

        // 摊平成**平行数组**，不是「每字形一个 `['g'=>…, 'r'=>…]`」：断行、量宽、切 run
        // 要逐字走好几趟，每趟一次哈希查找 + 一次对象跳转就是每字符几百纳秒。
        // `$cum` 是前缀和 ⇒ 行宽 = `$cum[$end] - $cum[$start]`，不再多趟重新累加。
        $glyphs = [];
        $owner = [];
        $spacing = [];
        $levels = [];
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
                $levels[] = $run->level;
                $i++;
                $cum[] = $cum[$i - 1] + $glyph->advance + $ls;
            }
            $runLast[$index] = $i - 1;
        }

        // 单行快路：没有硬换行且总量放得下 ⇒ 不必逐字走断行循环。这是绝大多数情形
        // （标签、单元格、按钮文字），而断行循环的每字符成本是塑形的两倍。
        // 累加顺序与 `breakLines()` 内的 `$pen` 完全一致 ⇒ 两者不会在边界上分歧。
        $ranges = $maxWidth >= $cum[$i] && !LineBreaker::hasHardBreak($text)
            ? $this->trimWhitespace([[0, $i]], $glyphs, $preserveTrailingWhitespace)
            : $this->breakLines($glyphs, $spacing, $maxWidth, LineBreaker::scan($text), $preserveTrailingWhitespace);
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
            $ellipsisFace = $collection->faceFor(self::ELLIPSIS, $style->family, $style->weight, $style->slant, $style->width, $style->variations);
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
                $ellipsis = $this->ellipsisRun($ellipsisFace, $style, $cluster, $style->direction->baseLevel());
                $width += $ellipsis->width;
            }

            // 末行不拉伸（排版惯例：最后一行左对齐）
            $stretch = $justify && $index < $lineCount - 1 ? max(0.0, $maxWidth - $width) : 0.0;
            $lineRuns = $this->sliceRuns($runs, $owner, $glyphs, $spacing, $runFirst, $runLast, $start, $end, $stretch);
            if ($ellipsis !== null) {
                $lineRuns[] = $ellipsis;
            }
            // UAX #9 L1/L2：行内视觉重排（全 LTR 零级别直接复用逻辑 runs）
            $lineRuns = $this->visualRuns($lineRuns, $style->direction->baseLevel());

            $textStart = $start < $count ? $glyphs[$start]->cluster : $textLength;
            $textEnd = $end < $count ? $glyphs[$end]->cluster : $textLength;
            $top = $index * $lineHeight;

            $lines[] = new TextLine(
                $lineRuns,
                $top,
                $top + $baseline,
                $lineHeight,
                $width,
                $this->alignOffset($align, $width, $maxWidth, $style->direction),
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
     * 单行整段直出：条件全满足时与通用路径逐字段同解。
     *
     * 条件：全 0 级（段方向 LTR）、无字距、无硬换行、总宽 ≤ maxWidth、无尾空白可裁。
     * 不满足任一条落回通用路径（负责断行、裁剪、省略号、字距与 RTL 重排）。
     *
     * @param list<GlyphRun> $runs
     */
    private function singleLine(
        string $text,
        array $runs,
        TextStyle $style,
        float $maxWidth,
        bool $preserveTrailingWhitespace,
        float $lineHeight,
        float $baseline,
    ): ?Paragraph {
        if ($runs === [] || $style->direction !== TextDirection::Ltr || LineBreaker::hasHardBreak($text)) {
            return null;
        }
        $width = 0.0;
        $last = null;
        foreach ($runs as $run) {
            if ($run->level !== 0 || $run->style->letterSpacing !== 0.0 || $run->glyphs === []) {
                return null;
            }
            foreach ($run->glyphs as $glyph) {
                $width += $glyph->advance;
            }
            $last = $run->glyphs[\count($run->glyphs) - 1];
        }
        if (!($maxWidth >= $width)) {
            return null;
        }
        if (!$preserveTrailingWhitespace && $last !== null && Utf8::isWhitespace($last->codepoint)) {
            return null;
        }

        $textStart = $runs[0]->glyphs[0]->cluster;
        $textLength = \strlen($text) - $textStart;
        $line = new TextLine(
            $runs,
            0.0,
            $baseline,
            $lineHeight,
            $width,
            $this->alignOffset($style->align, $width, $maxWidth, TextDirection::Ltr),
            $textStart,
            $textLength,
        );

        return new Paragraph(
            $text,
            [$line],
            \is_infinite($maxWidth) ? $width : \min($maxWidth, $width),
            $lineHeight,
            $style,
            $maxWidth,
        );
    }

    /**
     * 贪心断行：断点由 UAX #14 给，放不下就回退到最后一个可断点。
     *
     * ★ **只在可断点断行**：拉丁词内部没有断点，所以放不下的整词**溢出**而不是被
     *   劈开（溢出策略是契约）。
     * ★ 强制换行符（BK/CR/LF/NL）不进入行内容；CRLF 只算一次换行。
     * ★ 溢出判定必须**早于**本位置的断点登记：否则本位置刚登记的断点会把溢出的
     *   那个字形一起吞进上一行（实测 bug）。
     *
     * @param list<Glyph> $glyphs
     * @param list<float> $spacing 每字形的字距（同 run 内相同，摊平时按字形存一份）
     * @return list<array{0: int, 1: int}> 每行的 [起, 止) 在 `$glyphs` 上的下标
     */
    private function breakLines(array $glyphs, array $spacing, float $maxWidth, LineBreaks $breaks, bool $preserveTrailingWhitespace = false): array
    {
        $count = \count($glyphs);
        if ($count === 0) {
            return [[0, 0]];
        }

        $breakSet = [];
        foreach ($breaks->offsets as $offset) {
            $breakSet[$offset] = true;
        }

        $lines = [];
        $lineStart = 0;
        $lastBreak = -1;
        $pen = 0.0;
        $index = 0;

        while ($index < $count) {
            $codepoint = $glyphs[$index]->codepoint;

            if (LineBreaker::isHardBreak($codepoint)) {
                $lines[] = [$lineStart, $index];
                $index++;
                // CRLF 是一个硬断：CR 后紧跟 LF 时一起跳过，不留空行
                if ($codepoint === 0x0D && $index < $count && $glyphs[$index]->codepoint === 0x0A) {
                    $index++;
                }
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
                && isset($breakSet[$glyphs[$index + 1]->cluster])) {
                $lastBreak = $index + 1;
            }

            $index++;
        }

        $lines[] = [$lineStart, $count];

        return $this->trimWhitespace($lines, $glyphs, $preserveTrailingWhitespace);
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
     * 行首 / 行尾空白不参与排版：断点落在空白之后，所以空白会留成上一行的尾部。
     *
     * ★ 编辑框要保留**最后一行**的尾空白：用户刚打下的空格必须把插入符推过去，
     *   否则看起来像"空格没上屏、下个字才跳"。中间行仍裁，换行点空白不占宽。
     *
     * @param list<array{0: int, 1: int}> $lines
     * @param list<Glyph> $glyphs
     * @return list<array{0: int, 1: int}>
     */
    private function trimWhitespace(array $lines, array $glyphs, bool $preserveLastLine = false): array
    {
        $trimmed = [];
        $last = \count($lines) - 1;
        foreach ($lines as $position => [$start, $end]) {
            if (!($preserveLastLine && $position === $last)) {
                while ($end > $start && Utf8::isWhitespace($glyphs[$end - 1]->codepoint)) {
                    $end--;
                }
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
            $owner->level,
        );
    }

    private function ellipsisRun(FontFace $face, TextStyle $style, int $cluster, int $level): GlyphRun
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
            $end - $cluster,
            -1,
            '',
            false,
            -1,
            $level
        );
    }

    /**
     * UAX #9 L1/L2：把逻辑顺序的行内 runs 重排成视觉顺序。
     *
     * ★ 全 LTR 零级别（绝大多数文本）直接返回原 runs —— 零分配、行为逐字节不变。
     * ★ L1 用原始 bidi 类重置行尾空白 / 隔离符；L2 从最高级别向下反转连续段。
     * ★ 视觉 run 的 `glyphs` 是视觉顺序，`textStart/textLength` 仍是逻辑范围。
     *
     * @param list<GlyphRun> $runs
     * @return list<GlyphRun>
     */
    private function visualRuns(array $runs, int $baseLevel): array
    {
        if ($runs === []) {
            return [];
        }
        // 全 LTR 零级别（多数）：按 run 判，不必先摊平字形
        if ($baseLevel === 0) {
            $plain = true;
            foreach ($runs as $run) {
                if ($run->level !== 0) {
                    $plain = false;
                    break;
                }
            }
            if ($plain) {
                return $runs;
            }
        }
        $flatGlyphs = [];
        $flatRuns = [];
        $flatLevels = [];
        $maxLevel = 0;
        $minOdd = \PHP_INT_MAX;
        foreach ($runs as $ri => $run) {
            foreach ($run->glyphs as $glyph) {
                $flatGlyphs[] = $glyph;
                $flatRuns[] = $ri;
                $flatLevels[] = $run->level;
                if ($run->level > $maxLevel) {
                    $maxLevel = $run->level;
                }
                if (($run->level & 1) === 1 && $run->level < $minOdd) {
                    $minOdd = $run->level;
                }
            }
        }
        $count = \count($flatGlyphs);
        if ($count === 0) {
            return $runs;
        }

        // L1：行尾空白 / 隔离符重置为段落级别
        for ($i = $count - 1; $i >= 0; $i--) {
            $cls = UnicodeData::bidiClass($flatGlyphs[$i]->codepoint);
            if ($cls === BidiData::WS || $cls === BidiData::S
                || $cls === BidiData::FSI || $cls === BidiData::LRI
                || $cls === BidiData::RLI || $cls === BidiData::PDI) {
                $flatLevels[$i] = $baseLevel;
            } else {
                break;
            }
        }

        // L2：从最高级别到最低奇数级别反转 level >= 该级别的连续段
        $order = \range(0, $count - 1);
        $maxLevel = 0;
        $minOdd = \PHP_INT_MAX;
        foreach ($flatLevels as $lvl) {
            if ($lvl > $maxLevel) {
                $maxLevel = $lvl;
            }
            if (($lvl & 1) === 1 && $lvl < $minOdd) {
                $minOdd = $lvl;
            }
        }
        if ($minOdd !== \PHP_INT_MAX) {
            for ($lvl = $maxLevel; $lvl >= $minOdd; $lvl--) {
                $segStart = -1;
                for ($p = 0; $p < $count; $p++) {
                    if ($flatLevels[$order[$p]] >= $lvl) {
                        if ($segStart < 0) {
                            $segStart = $p;
                        }
                    } elseif ($segStart >= 0) {
                        $lo = $segStart;
                        $hi = $p - 1;
                        while ($lo < $hi) {
                            $tmp = $order[$lo];
                            $order[$lo] = $order[$hi];
                            $order[$hi] = $tmp;
                            $lo++;
                            $hi--;
                        }
                        $segStart = -1;
                    }
                }
                if ($segStart >= 0) {
                    $lo = $segStart;
                    $hi = $count - 1;
                    while ($lo < $hi) {
                        $tmp = $order[$lo];
                        $order[$lo] = $order[$hi];
                        $order[$hi] = $tmp;
                        $lo++;
                        $hi--;
                    }
                }
            }
        }

        // 视觉 runs：相邻视觉字形同原 run 合并
        $out = [];
        $buf = [];
        $active = -1;
        foreach ($order as $i) {
            $ri = $flatRuns[$i];
            if ($ri !== $active) {
                if ($active >= 0) {
                    $out[] = $this->makeVisualRun($buf, $runs[$active]);
                }
                $active = $ri;
                $buf = [];
            }
            $buf[] = $flatGlyphs[$i];
        }
        if ($active >= 0) {
            $out[] = $this->makeVisualRun($buf, $runs[$active]);
        }

        return $out;
    }

    /** @param list<Glyph> $glyphs 视觉顺序字形 */
    private function makeVisualRun(array $glyphs, GlyphRun $owner): GlyphRun
    {
        $width = 0.0;
        $min = \PHP_INT_MAX;
        $max = 0;
        foreach ($glyphs as $glyph) {
            $width += $glyph->advance;
            if ($glyph->cluster < $min) {
                $min = $glyph->cluster;
            }
            $end = $glyph->clusterEnd();
            if ($end > $max) {
                $max = $end;
            }
        }

        return new GlyphRun(
            $glyphs,
            $owner->face,
            $owner->style,
            $width,
            $min,
            $max - $min,
            $owner->argb,
            $owner->tag,
            $owner->underline,
            $owner->background,
            $owner->level,
        );
    }

    private function alignOffset(TextAlign $align, float $lineWidth, float $maxWidth, TextDirection $direction): float
    {
        if (is_infinite($maxWidth)) {
            return 0.0;
        }
        $startOffset = $direction === TextDirection::Rtl ? max(0.0, $maxWidth - $lineWidth) : 0.0;
        return match ($align) {
            // Justify 的富余已经在 sliceRuns 里摊成步进，这里不再偏移
            TextAlign::Start, TextAlign::Justify => $startOffset,
            TextAlign::Center => max(0.0, ($maxWidth - $lineWidth) / 2.0),
            TextAlign::End => $direction === TextDirection::Rtl ? 0.0 : max(0.0, $maxWidth - $lineWidth),
        };
    }
}
