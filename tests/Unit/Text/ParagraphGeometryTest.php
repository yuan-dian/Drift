<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\Paragraph;
use Drift\Text\TextAlign;
use Drift\Text\TextStyle;
use Drift\Text\Utf8;
use PHPUnit\Framework\TestCase;

/**
 * `Paragraph` 的**正向**几何（字节偏移 → 行列坐标）。
 *
 * ★ 这是 `indexAt()` 的反面，多行输入框的插入符 / 选区 / IME 候选窗全靠它。
 *   它坏了的现象不是报错，是"插入符画在上一行"或"选区少涂一行"。
 *
 * ★ 断言尽量用**相对关系**（跨行落点、段数、差值）而不是绝对像素：字体度量
 *   换了之后绝对像素会变，关系不会 —— 后者才是要守的契约。
 */
final class ParagraphGeometryTest extends TestCase
{
    private function para(string $text, float $maxWidth = INF): Paragraph
    {
        return smokeContext()->metrics()->layout($text, TextStyle::of(14.0), $maxWidth);
    }

    public function testEmptyParagraphIsEmpty(): void
    {
        self::assertTrue($this->para('')->isEmpty(), '空段落不能被一行空 TextLine 伪装成非空');
        self::assertFalse($this->para('a')->isEmpty());
    }

    /**
     * 硬换行：`\n` 必须真的断行，且插入点**落在正确那一行**。
     *
     * ★ 这条挡的是"用单行的 `advance(前缀)` 算多行"的实现：x 会算出整段宽度，
     *   而行号永远是 0，现象是插入符画在第一行右边很远处。
     */
    public function testHardLineBreakPlacesCaretOnTheRightLine(): void
    {
        $p = $this->para("ab\ncd");

        self::assertSame(2, $p->lineCount(), '硬换行必须断成两行');
        // "ab\ncd" 的字节：a=0 b=1 \n=2 c=3 d=4
        self::assertSame(1, $p->lineIndexAt(3), '换行之后的偏移必须归第二行');
        self::assertSame(0.0, $p->caretX(0), '段首插入点在行首');
        self::assertEqualsWithDelta(
            $p->lineRect(1)->left,
            $p->caretX(3),
            0.001,
            '第二行行首的插入点 x = 第二行行左缘（不是第一行右缘）',
        );
    }

    /** 软换行：宽度不够时自动断，末尾插入点落在**最后一行** */
    public function testSoftWrapPutsTrailingCaretOnLastLine(): void
    {
        // ★ 用 CJK 而不是连续拉丁字母：`breakLines()` 只在**可断点**断行，
        //   拉丁词内部没有断点 ⇒ 整词溢出成一行（那是 C5 溢出契约，不是 bug）。
        $text = str_repeat('中文', 20);
        $narrow = $this->para($text, 60.0);
        $wide = $this->para($text);

        self::assertGreaterThan(1, $narrow->lineCount(), '窄宽度下必须折行');
        self::assertSame(1, $wide->lineCount(), '不折时就是一行');

        $lastIndex = $narrow->lineCount() - 1;
        self::assertSame($lastIndex, $narrow->lineIndexAt(strlen($text)), '文本末尾必须归最后一行');
        self::assertEqualsWithDelta(
            $narrow->lineRect($lastIndex)->left + $narrow->lineRect($lastIndex)->width,
            $narrow->caretX(strlen($text)),
            0.001,
            '末尾插入点 = 末行内容右缘',
        );
    }

    /**
     * 行首禁则不能被行首空白"穿透"。
     *
     * ★ `"中 ！"` 里断点若落在空格前，`trimWhitespace()` 会吃掉下一行的行首空格，
     *   于是 ！ 真的落到行首 —— 而 `canBreakBetween()` 只看相邻一对，看不到空格后面。
     *   这条例据用 `caretX()` 断言"叹号前面还留着字"，比断言具体行号抗字体度量变化。
     */
    public function testWhitespaceCannotSmuggleForbiddenPunctuationToLineStart(): void
    {
        $text = '中中中 ！中中中';
        $p = $this->para($text, 16.0);

        self::assertGreaterThan(1, $p->lineCount(), '窄宽度下必须真的折行');
        $line = $p->lineIndexAt(10); // U+FF01 的字节偏移
        self::assertGreaterThan(
            $p->lineRect($line)->left,
            $p->caretX(10),
            '全角叹号不能被行首空白推到行首',
        );
    }

    /**
     * 行尾禁则不能被行尾空白"穿透"——上一条的对称面。
     *
     * ★ `"（ 中中中"` 里 `（` 后按 LB14（OP SP* ×）不可断，`（` 不会落成行尾。
     *   这条直接断言每行末可见码位与后续汉字之间是 UAX #14 的合法断点。
     */
    public function testWhitespaceCannotSmuggleForbiddenPunctuationToLineEnd(): void
    {
        $text = '（ 中中中中';
        $p = $this->para($text, 20.0);

        self::assertGreaterThan(1, $p->lineCount(), '窄宽度下必须真的折行');
        foreach ($p->lines as $index => $line) {
            $slice = \substr($text, $line->textStart, $line->textLength);
            $chars = Utf8::decode($slice);
            if ($chars === []) {
                continue;
            }
            $last = $chars[\count($chars) - 1][0];
            $pair = Utf8::encode($last) . '中';
            self::assertContains(
                Utf8::byteLength($last),
                \Drift\Text\LineBreaker::scan($pair)->offsets,
                \sprintf('第 %d 行以 U+%04X 收尾，开标点不能落行尾', $index, $last),
            );
        }
    }

    /** 行内单调：偏移越大，x 不减小 */
    public function testCaretXIsMonotonicWithinALine(): void
    {
        $p = $this->para('abcd');
        $prev = -INF;

        for ($offset = 0; $offset <= 4; $offset++) {
            $x = $p->caretX($offset);
            self::assertGreaterThanOrEqual($prev, $x, "offset {$offset} 的 x 不应小于前一个");
            $prev = $x;
        }

        self::assertEqualsWithDelta($p->lineRect(0)->width, $p->caretX(4), 0.001, '文本末尾的插入点 = 行内容右缘');
    }

    /**
     * 选区**每行一段**：跨两行的选区不是一个大盒子。
     *
     * ★ 反例（用一个大矩形包住）在两行长度差很多时会把行尾空白也涂上。
     */
    public function testSelectionSplitsPerLine(): void
    {
        $p = $this->para("ab\ncd");
        $rects = $p->selectionRects(0, 5);

        self::assertCount(2, $rects, '跨行选区必须断成两段');
        self::assertSame($p->lineRect(0)->top, $rects[0]->top, '第一段在第一行');
        self::assertSame($p->lineRect(1)->top, $rects[1]->top, '第二段在第二行');
    }

    /** 单行选区就是一段，且宽度等于两端插入点之差 */
    public function testSingleLineSelectionWidth(): void
    {
        $p = $this->para('abcd');
        $rects = $p->selectionRects(1, 3);

        self::assertCount(1, $rects);
        self::assertEqualsWithDelta($p->caretX(3) - $p->caretX(1), $rects[0]->width, 0.001, '选区宽度 = 两端插入点之差');
    }

    /** 空选区 / 反向区间 ⇒ 没有矩形（不许画出幽灵高亮） */
    public function testEmptySelectionProducesNothing(): void
    {
        $p = $this->para('abcd');

        self::assertSame([], $p->selectionRects(2, 2));
        self::assertSame([], $p->selectionRects(3, 1));
    }

    /** 空行：`a\n\nb` 是三行，中间那行宽度为 0 但**行框存在** */
    public function testEmptyLineStillOccupiesARow(): void
    {
        $p = $this->para("a\n\nb");

        self::assertSame(3, $p->lineCount());
        self::assertSame(1, $p->lineIndexAt(2), '换行后、第二个换行前的偏移落在空行上');
        self::assertSame(0.0, $p->lineRect(1)->width, '空行没有墨水');
        self::assertGreaterThan(0.0, $p->lineRect(1)->height, '但空行有高度');
        self::assertEqualsWithDelta(
            $p->lineRect(1)->left,
            $p->caretX(2),
            0.001,
            '空行的插入点在本行左缘',
        );
    }

    /** `lineIndexAt` 的边界：换行符属上一行，换行之后属下一行，末尾属最后一行 */
    public function testLineIndexBoundaries(): void
    {
        $p = $this->para("ab\ncd");

        self::assertSame(0, $p->lineIndexAt(0));
        self::assertSame(0, $p->lineIndexAt(2), '换行符本身仍属上一行');
        self::assertSame(1, $p->lineIndexAt(3), '换行之后属于下一行');
        self::assertSame(1, $p->lineIndexAt(5), '文本末尾属于最后一行');
    }

    /** 空文本：不崩，且给出零尺寸 */
    public function testEmptyTextIsSafe(): void
    {
        $p = $this->para('');

        self::assertSame(0.0, $p->caretX(0));
        self::assertSame(0.0, $p->lineRect(0)->width);
        self::assertSame([], $p->selectionRects(0, 0));
    }

    /**
     * 单行快路的边界两侧各判一次：正好放得下仍是一行，差一点必须折。
     *
     * ★ `>=` 与 `>` 在这里**观测不到**（两条路的结论本来就相同），所以本判据守的不是
     *   那个符号，而是"快路不许带容差"：`$cum <= $maxWidth + 1` 之类会让窄的那侧
     *   少折一行，直接红。
     */
    public function testExactlyFittingWidthStaysOneLine(): void
    {
        $text = str_repeat('中文', 6);
        $exact = $this->para($text)->width;

        self::assertSame(1, $this->para($text, $exact)->lineCount(), '正好放得下 ⇒ 一行');
        self::assertGreaterThan(1, $this->para($text, $exact - 0.5)->lineCount(), '差一点就必须折');
    }

    /**
     * 硬换行**永远**不走单行快路（快路的条件是"没有 `\n`"）。
     *
     * ★ 只判 `总宽 <= maxWidth` 不看 `\n` 的话，`"ab\ncd"` 在宽约束下会被压成一行 ——
     *   画面上的症状是"多行输入框回车之后光标还在同一行"。
     */
    public function testHardNewlineBreaksEvenWhenWidthIsUnbounded(): void
    {
        self::assertSame(2, $this->para("ab\ncd")->lineCount());
    }

    /** 单行也要吃掉行尾空白（trim 与断行无关，快路不能跳过它） */
    public function testSingleLineTrimsTrailingWhitespace(): void
    {
        $p = $this->para('ab   ');

        self::assertSame(1, $p->lineCount());
        self::assertSame(2, $p->lines[0]->textLength, '行尾空白不进行宽也不进行长');
    }

    /**
     * LTR 下紧贴字形右缘的命中不得因浮点舍入弹回簇首（与 `caretXInLine` 互逆）。
     *
     * ★ 居中把行起点推到非整数 0.53：`x = end − 1ulp` 时 `(x − pen) / advance`
     *   舍入成 1.0；旧实现返回 `$start`，光标从行尾跳回字首。
     */
    public function testLtrIndexAtNearGlyphRightEdgeDoesNotJumpToClusterStart(): void
    {
        $style = TextStyle::of(34.7)->withAlign(TextAlign::Center);
        $p = smokeContext()->metrics()->layout('é', $style, 35.76);
        $line = $p->lines[0];
        $glyph = $line->runs[0]->glyphs[0];
        self::assertSame(2, $glyph->clusterEnd() - $glyph->cluster, '夹具：两字节字素');
        $y = $line->top + $line->height / 2.0;
        $end = $line->offsetX + $glyph->advance;
        $bits = \unpack('q', \pack('d', $end))[1];
        $x = \unpack('d', \pack('q', $bits - 1))[1];
        self::assertLessThan($end, $x, '夹具：x 是紧贴右缘的可表示浮点数');

        self::assertSame(
            $glyph->clusterEnd(),
            $p->indexAt($x, $y),
            'ratio 舍入成 1.0 时必须夹到簇尾，不能弹回簇首',
        );
    }

    /** 单行直出（多 run，如 CJK+拉丁）仍保持完整行范围与对齐偏移 */
    public function testSingleLineFastPathWithMultipleRuns(): void
    {
        $style = TextStyle::of(14.0)->withAlign(TextAlign::Center);
        $p = smokeContext()->metrics()->layout('用户 abc', $style, 200.0);
        $line = $p->lines[0];

        self::assertSame(1, $p->lineCount());
        self::assertSame(0, $line->textStart);
        self::assertSame(\strlen('用户 abc'), $line->textLength);
        self::assertGreaterThan(1, \count($line->runs), 'CJK 与拉丁按 script 分 run');
        self::assertEqualsWithDelta((200.0 - $p->width) / 2.0, $line->offsetX, 0.001);
    }

    /** 字距非 0 必须走通用路径（把字距烘进字形步进），不能进直出快路 */
    public function testLetterSpacingSkipsSingleLineFastPath(): void
    {
        $metrics = smokeContext()->metrics();
        $spaced = $metrics->layout('ab', TextStyle::of(14.0)->withLetterSpacing(2.0), 200.0);
        $plain = $metrics->layout('ab', TextStyle::of(14.0), 200.0);

        self::assertEqualsWithDelta($plain->width + 4.0, $spaced->width, 0.001);
    }
}
