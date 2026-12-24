<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Geometry\Rect;
use Drift\Geometry\TextDirection;

/**
 * 不可变排版结果（值对象，不是句柄）。
 *
 * Skia 后端若缓存 `skia::textlayout::Paragraph`，那是 `TextMetricsProvider`
 * 实现内部的私有细节，不上公共接口；缓存键 = `(text, style, maxWidth)`。
 * 布局 DPR 无关：同一份段落跨屏换 DPI 复用，设备量化归绘制侧。
 *
 * @api
 */
final readonly class Paragraph
{
    /**
     * 逐 run 预打包：每字 20 字节（`l` 字形号 + 两个 `d` 逻辑坐标），坐标已含行对齐偏移
     * 与基线、不含段落原点 —— 绘制端按 `(origin + rel) × dpr` 取整，排版期只做一次。
     *
     * ★ 私有：这是文本系统与回放端的**内部二进制格式**，不是 `@api` 承诺的一部分。
     *   后端经 `@internal packedRuns()` 读；公开字段会让外部 `Canvas` 实现绑死格式。
     *
     * @var list<list<string>>
     */
    private array $packed;

    /**
     * @param list<TextLine> $lines
     * @param list<list<string>> $packed 空数组 = 构造时自动生成（`@internal` 参数，应用不传）
     */
    public function __construct(
        public string $text,
        public array $lines,
        public float $width,
        public float $height,
        public TextStyle $style,
        public float $maxWidth,
        array $packed = [],
    ) {
        $this->packed = $packed !== [] ? $packed : self::packLines($lines);
    }

    /**
     * 逐 run 的预打包字节（每字 20 字节；`l` 字形号 + 两个 `d` 相对段落原点的逻辑坐标）。
     *
     * @internal 文本系统与回放端的内部表示，格式随实现变；后端只读不改。
     * @return list<list<string>>
     */
    public function packedRuns(): array
    {
        return $this->packed;
    }

    /** @param list<TextLine> $lines @return list<list<string>> */
    private static function packLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $baseline = (float) $line->baseline;
            // 笔位是**行级**状态：同行的多个 run（拉丁/CJK 回退链）共享累加，不能每 run 重置
            $pen = (float) $line->offsetX;
            $runs = [];
            foreach ($line->runs as $run) {
                $parts = [];
                foreach ($run->glyphs as $glyph) {
                    $gx = (float) $glyph->offsetX;
                    $gy = (float) $glyph->offsetY;
                    $parts[] = \pack('ldd', $glyph->glyphId, $pen + $gx, $baseline + $gy);
                    $pen += (float) $glyph->advance;
                }
                $runs[] = \implode('', $parts);
            }
            $out[] = $runs;
        }

        return $out;
    }

    /**
     * 缓存键：`(text, style, maxWidth)`，直接是**拼接好的串**，不做摘要。
     *
     * ★ 不 `hash('sha256')`：`TextMetricsProvider` 每次排版前都要算一遍，长文本
     *   上摘要本身就要 2µs（实测 3.6KB），而 PHP 数组键的内部哈希已经是 O(n)
     *   且**按键逐字节比较**——没有碰撞这回事。摘要唯一的好处是键短，代价是每次
     *   多算一遍；缓存有上限（`DeterministicMetricsProvider`），键长可以接受。
     * ★ 分隔符 `\x1f` 与既有口径一致：真文本里出现控制符属病态输入。
     * ★ `TextMetricsProvider` 排版前就要算键，所以只暴露静态版 —— 结果对象的实例
     *   缓存键没有消费者，留着只会多一处"看起来能用"的承诺（A106 复审）。
     */
    public static function keyFor(string $text, TextStyle $style, float $maxWidth, bool $preserveTrailingWhitespace = false): string
    {
        return implode("\x1f", [
            $text,
            $style->cacheKey(),
            (string) $maxWidth,
            $preserveTrailingWhitespace ? '1' : '0',
        ]);
    }

    /**
     * 富文本缓存键：各 span 的 (text, 样式) + 段落样式 + maxWidth。
     * 不含颜色：颜色不影响排版，进键会让"只换颜色"也整段重排。
     *
     * @param list<TextSpan> $spans
     */
    public static function keyForSpans(array $spans, TextStyle $style, float $maxWidth): string
    {
        $parts = [];
        foreach ($spans as $span) {
            $parts[] = $span->text;
            $parts[] = $span->style->cacheKey();
        }

        return implode("\x1f", [
            implode("\x1e", $parts),
            $style->cacheKey(),
            (string) $maxWidth,
        ]);
    }

    public function lineCount(): int
    {
        return count($this->lines);
    }

    public function isEmpty(): bool
    {
        return $this->text === '';
    }

    /**
     * `caretX()` 的字节逆映射：返回源文本字节偏移（可落在多字节簇内部）。
     *
     * grapheme cluster 与 bidi 的复杂度只在这里面对一次，不在外面各写一套。
     * 指针点击要最近的**用户可落边界** ⇒ 用 {@see self::hitTestIndexAt()}。
     */
    public function indexAt(float $x, float $y): int
    {
        if ($this->lines === []) {
            return 0;
        }
        $line = $this->lineAtY($y);

        // 视觉顺序遍历（`line->runs` 已是视觉顺序）；RTL 字形内按反向比例映射逻辑字节
        $pen = $line->offsetX;
        foreach ($line->runs as $run) {
            $rtl = $run->isRtl();
            foreach ($run->glyphs as $glyph) {
                $end = $pen + $glyph->advance;
                if ($x < $end) {
                    $start = $glyph->cluster;
                    $clusterEnd = $glyph->clusterEnd();
                    $span = $clusterEnd - $start;
                    if ($x < $pen) {
                        // 字形左缘之外：RTL 是逻辑末端，LTR 是逻辑起点
                        return $rtl ? $clusterEnd : $start;
                    }
                    if ($rtl) {
                        if ($span > 1 && $glyph->advance > 0.0) {
                            $ratio = ($end - $x) / $glyph->advance;
                            $ratio = $ratio < 0.0 ? 0.0 : ($ratio > 1.0 ? 1.0 : $ratio);
                            $byte = $start + (int) \round($ratio * $span);
                            return $byte > $clusterEnd ? $clusterEnd : $byte;
                        }
                        // 单字节 / 零宽：左半吸到逻辑末端（clusterEnd），右半到簇首
                        if ($glyph->advance > 0.0 && ($end - $x) >= $glyph->advance * 0.5) {
                            return $clusterEnd;
                        }
                        return $start;
                    }
                    // ★ 与 caretXInLine() 严格互逆：x 落在字形覆盖的宽度内时，按
                    //   该比例反算它属于 cluster 区间的哪个字节。ligature / 组合
                    //   字素的一个字形跨多字节，中点法会永远命不中区间内的字节。
                    //   单字节 / 零宽（advance=0 的 mark）⇒ 吸附簇首（旧行为）。
                    if ($span > 1 && $glyph->advance > 0.0) {
                        $ratio = ($x - $pen) / $glyph->advance;
                        $ratio = $ratio < 0.0 ? 0.0 : $ratio;
                        $byte = $start + (int) ($ratio * $span);
                        // 浮点舍入可能让 ratio 落到 1.0：夹到簇尾（与 caretXInLine 的 endFallback 互逆）
                        return $byte < $clusterEnd ? $byte : $clusterEnd;
                    }
                    return $start;
                }
                $pen = $end;
            }
        }

        return $this->style->direction === TextDirection::Rtl
            ? $line->textStart
            : $line->textStart + $line->textLength;
    }

    /**
     * 指针命中：返回最近的**用户可落插入符**的 cluster 边界（不返回簇内字节）。
     *
     * ★ 与 {@see self::indexAt()} 分工：`indexAt()` 是 `caretX()` 的字节逆映射
     *   （ligature 内可落到中间字节），命中点击要的是簇边界中点吸附 —— 点"乙"的
     *   右半边必须落在字后，而不是落进三字节汉字的中间。单行 / 多行输入框共用。
     */
    public function hitTestIndexAt(float $x, float $y): int
    {
        if ($this->lines === []) {
            return 0;
        }
        $line = $this->lineAtY($y);
        $pen = $line->offsetX;

        foreach ($line->runs as $run) {
            $rtl = $run->isRtl();
            foreach ($run->glyphs as $glyph) {
                $end = $pen + $glyph->advance;
                if ($x < $end) {
                    $start = $glyph->cluster;
                    $clusterEnd = $glyph->clusterEnd();
                    if ($x < $pen || $glyph->advance <= 0.0) {
                        return $rtl ? $clusterEnd : $start;
                    }

                    return $x < $pen + $glyph->advance * 0.5
                        ? ($rtl ? $clusterEnd : $start)
                        : ($rtl ? $start : $clusterEnd);
                }
                $pen = $end;
            }
        }

        return $this->style->direction === TextDirection::Rtl
            ? $line->textStart
            : $line->textStart + $line->textLength;
    }

    /** 行间空隙归上一行（与 `indexAt()` 同一口径） */
    private function lineAtY(float $y): TextLine
    {
        $line = $this->lines[0];
        foreach ($this->lines as $candidate) {
            if ($y >= $candidate->top && $y < $candidate->bottom()) {
                return $candidate;
            }
            if ($y >= $candidate->bottom()) {
                $line = $candidate;
            }
        }

        return $line;
    }

    /**
     * 某个字节偏移落在第几行。
     *
     * ★ 判据是「**最后一个行首 ≤ offset 的行**」，不是「offset 落在本行区间内」。
     *   后者对**空行**永远为假（`textLength` 为 0 ⇒ `offset < 行首` 恒不成立），
     *   于是空行上的插入点会翻到下一行 —— 多行输入框里表现为"空行上按右键，
     *   插入符跳到下一行行首"。换行符本身也因此归**上一行**（插入符画在该行行末），
     *   与所有编辑器的观感一致。
     */
    public function lineIndexAt(int $byteOffset): int
    {
        $found = 0;
        foreach ($this->lines as $index => $line) {
            if ($line->textStart > $byteOffset) {
                break;
            }
            $found = $index;
        }

        return $found;
    }

    /**
     * 字节偏移 ⇒ 插入点 x（**段落局部**，已含对齐后的行起点 `offsetX`）。
     *
     * ★ `indexAt()` 的反向，必须与它同住一处：多行输入框的插入符、选区端点、
     *   IME 候选窗位置全要这条换算。在外面重写一遍就是第二个答案。
     *
     * ★ 行内位置**只能靠累加字形 advance 得到**：单行输入框那种
     *   `advance(前缀)` 在这里不成立 —— 前缀跨行时量出来的是整段宽度。
     */
    public function caretX(int $offset): float
    {
        if ($this->lines === []) {
            return 0.0;
        }

        return $this->caretXInLine($this->lineIndexAt($offset), $offset);
    }

    /** 第 `$index` 行的行框（段落局部坐标） */
    public function lineRect(int $index): Rect
    {
        if (!isset($this->lines[$index])) {
            return new Rect(0.0, 0.0, 0.0, 0.0);
        }

        $line = $this->lines[$index];

        return new Rect($line->offsetX, $line->top, $line->width, $line->height);
    }

    /**
     * 选区覆盖的矩形，**每行一段**。
     *
     * ★ 多行选区不是单个矩形 —— 用一整个盒子框住会把行尾之外的空白也涂上，
     *   与所有主流实现（Win32 `EDIT`、Qt、浏览器）的观感都不同。
     * ★ 空行段宽度为 0：宽度由调用方补（它才知道插入符多粗），段落层不猜。
     *
     * @return list<Rect>
     */
    public function selectionRects(int $start, int $end): array
    {
        if ($end <= $start || $this->lines === []) {
            return [];
        }

        $first = $this->lineIndexAt($start);
        $last = $this->lineIndexAt($end);

        $rects = [];
        for ($index = $first; $index <= $last; $index++) {
            $line = $this->lines[$index];
            $lineEnd = $line->textStart + $line->textLength;

            // ★ 端点归属本行：末行取到 `$end`，其余行取到行尾。
            $from = max($start, $line->textStart);
            $to = min($end, $lineEnd);
            if ($to < $from) {
                continue;
            }
            if ($to === $from) {
                $rects[] = new Rect($this->caretXInLine($index, $from), $line->top, 0.0, $line->height);
                continue;
            }

            // 视觉顺序收集与逻辑选区相交的字形子区间，再按位置排序合并（bidi 行可多段）
            $spans = [];
            $pen = $line->offsetX;
            foreach ($line->runs as $run) {
                $rtl = $run->isRtl();
                foreach ($run->glyphs as $glyph) {
                    $gs = $glyph->cluster;
                    $ge = $glyph->clusterEnd();
                    $advance = $glyph->advance;
                    if ($ge > $from && $gs < $to) {
                        $lo = max($from, $gs);
                        $hi = min($to, $ge);
                        $span = $ge - $gs;
                        if ($span <= 0 || $advance <= 0.0) {
                            $spans[] = [$pen, $pen];
                        } else {
                            if ($rtl) {
                                $x0 = $pen + ($ge - $hi) / $span * $advance;
                                $x1 = $pen + ($ge - $lo) / $span * $advance;
                            } else {
                                $x0 = $pen + ($lo - $gs) / $span * $advance;
                                $x1 = $pen + ($hi - $gs) / $span * $advance;
                            }
                            if ($x1 < $x0) {
                                $tmp = $x0;
                                $x0 = $x1;
                                $x1 = $tmp;
                            }
                            $spans[] = [$x0, $x1];
                        }
                    }
                    $pen += $advance;
                }
            }
            if ($spans === []) {
                $rects[] = new Rect($this->caretXInLine($index, $from), $line->top, 0.0, $line->height);
                continue;
            }
            \usort($spans, static function (array $a, array $b): int {
                return $a[0] <=> $b[0];
            });
            $curLeft = $spans[0][0];
            $curRight = $spans[0][1];
            $spanCount = \count($spans);
            for ($k = 1; $k < $spanCount; $k++) {
                $span = $spans[$k];
                if ($span[0] <= $curRight + 0.001) {
                    if ($span[1] > $curRight) {
                        $curRight = $span[1];
                    }
                } else {
                    $rects[] = new Rect($curLeft, $line->top, $curRight - $curLeft, $line->height);
                    $curLeft = $span[0];
                    $curRight = $span[1];
                }
            }
            $rects[] = new Rect($curLeft, $line->top, $curRight - $curLeft, $line->height);
        }

        return $rects;
    }

    /** 行内 `$offset` 的 x —— `caretX()` 与 `selectionRects()` 的唯一换算（视觉顺序） */
    private function caretXInLine(int $index, int $offset): float
    {
        $line = $this->lines[$index];
        $pen = $line->offsetX;
        $endFallback = null;
        $startFallback = null;

        foreach ($line->runs as $run) {
            $rtl = $run->isRtl();
            foreach ($run->glyphs as $glyph) {
                $start = $glyph->cluster;
                $end = $glyph->clusterEnd();
                if ($offset >= $start && $offset < $end) {
                    $span = $end - $start;
                    if ($span <= 1 || $glyph->advance <= 0.0) {
                        // 单字节 / 零宽：LTR 吸附字形左缘（簇首），RTL 吸附右缘（簇首在右）
                        return $rtl ? $pen + $glyph->advance : $pen;
                    }
                    $ratio = $rtl ? ($end - $offset) / $span : ($offset - $start) / $span;
                    return $pen + $ratio * $glyph->advance;
                }
                if ($offset === $end && $endFallback === null) {
                    // 逻辑末端：LTR 在右缘，RTL 在左缘
                    $endFallback = $rtl ? $pen : $pen + $glyph->advance;
                }
                if ($offset === $start && $startFallback === null) {
                    // 逻辑起点：LTR 在左缘，RTL 在右缘
                    $startFallback = $rtl ? $pen + $glyph->advance : $pen;
                }
                $pen += $glyph->advance;
            }
        }

        if ($endFallback !== null) {
            return $endFallback;
        }
        if ($startFallback !== null) {
            return $startFallback;
        }

        return $this->style->direction === TextDirection::Rtl ? $line->offsetX : $pen;
    }

    /**
     * 命中链接触发标识：`(x, y)` 是段落局部坐标，`''` = 不是链接。
     * 复用 `indexAt()` 的坐标映射，不另写一份几何。
     */
    public function tagAt(float $x, float $y): string
    {
        if ($this->lines === []) {
            return '';
        }

        $cluster = $this->indexAt($x, $y);
        foreach ($this->lines as $line) {
            foreach ($line->runs as $run) {
                if ($run->tag === '') {
                    continue;
                }
                if ($cluster >= $run->textStart && $cluster < $run->textStart + $run->textLength) {
                    return $run->tag;
                }
            }
        }

        return '';
    }
}
