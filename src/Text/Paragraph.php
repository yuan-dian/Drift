<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Geometry\Rect;
use Drift\Geometry\Scale;

/**
 * 不可变排版结果（值对象，不是句柄）。
 *
 * Skia 后端若缓存 `skia::textlayout::Paragraph`，那是 `TextMetricsProvider`
 * 实现内部的私有细节，不上公共接口；缓存键 = `(text, style, maxWidth, scale)`。
 *
 * @api
 */
final readonly class Paragraph
{
    /** @param list<TextLine> $lines */
    public function __construct(
        public string $text,
        public array $lines,
        public float $width,
        public float $height,
        public TextStyle $style,
        public float $maxWidth,
    ) {
    }

    /**
     * 缓存键：`(text, style, maxWidth, scale)`，直接是**拼接好的串**，不做摘要。
     *
     * ★ 不 `hash('sha256')`：`TextMetricsProvider` 每次排版前都要算一遍，长文本
     *   上摘要本身就要 2µs（实测 3.6KB），而 PHP 数组键的内部哈希已经是 O(n)
     *   且**按键逐字节比较**——没有碰撞这回事。摘要唯一的好处是键短，代价是每次
     *   多算一遍；缓存有上限（`DeterministicMetricsProvider`），键长可以接受。
     * ★ 分隔符 `\x1f` 与既有口径一致：真文本里出现控制符属病态输入，且旧实现
     *   在摘要前就有同一个假设，这里不是新增风险。
     * ★ `TextMetricsProvider` 排版前就要算键，所以只暴露静态版 —— 结果对象的实例
     *   缓存键没有消费者，留着只会多一处"看起来能用"的承诺（A106 复审）。
     */
    public static function keyFor(string $text, TextStyle $style, float $maxWidth, Scale $scale): string
    {
        return implode("\x1f", [
            $text,
            $style->cacheKey(),
            (string) $maxWidth,
            (string) $scale->dpr,
        ]);
    }

    /**
     * 富文本缓存键：各 span 的 (text, 样式) + 段落样式 + maxWidth + scale。
     * 不含颜色：颜色不影响排版，进键会让"只换颜色"也整段重排。
     *
     * @param list<TextSpan> $spans
     */
    public static function keyForSpans(array $spans, TextStyle $style, float $maxWidth, Scale $scale): string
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
            (string) $scale->dpr,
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
     * 光标位置的唯一入口。返回源文本的字节偏移。
     * grapheme cluster 与 bidi 的复杂度只在这里面对一次，不在外面各写一套。
     */
    public function indexAt(float $x, float $y): int
    {
        if ($this->lines === []) {
            return 0;
        }

        $line = $this->lines[0];
        foreach ($this->lines as $candidate) {
            if ($y >= $candidate->top && $y < $candidate->bottom()) {
                $line = $candidate;
                break;
            }
            if ($y >= $candidate->bottom()) {
                $line = $candidate; // 落在行间空隙 ⇒ 取上一行
            }
        }

        $pen = $line->offsetX;
        foreach ($line->runs as $run) {
            foreach ($run->glyphs as $glyph) {
                $midpoint = $pen + $glyph->advance / 2.0;
                if ($x < $midpoint) {
                    return $glyph->cluster;
                }
                $pen += $glyph->advance;
            }
        }

        return $line->textStart + $line->textLength;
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

            // ★ 端点归属本行：末行取到 `$end`，其余行取到行尾。`caretX()` 不能
            //   直接用于行尾 —— 它按 `lineIndexAt()` 定位，行尾会翻到下一行行首。
            $from = max($start, $line->textStart);
            $to = min($end, $lineEnd);
            if ($to < $from) {
                continue;
            }

            $left = $this->caretXInLine($index, $from);
            $rects[] = new Rect($left, $line->top, $this->caretXInLine($index, $to) - $left, $line->height);
        }

        return $rects;
    }

    /** 行内 `$offset` 的 x —— `caretX()` 与 `selectionRects()` 的唯一换算 */
    private function caretXInLine(int $index, int $offset): float
    {
        $line = $this->lines[$index];
        $pen = $line->offsetX;

        foreach ($line->runs as $run) {
            foreach ($run->glyphs as $glyph) {
                // cluster 是字形在源文本里的起始字节；落在这个字形之前 ⇒ 就是它左边
                if ($glyph->cluster >= $offset) {
                    return $pen;
                }
                $pen += $glyph->advance;
            }
        }

        return $pen;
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
