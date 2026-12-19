<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\TextBoundary;
use PHPUnit\Framework\TestCase;

/**
 * 词边界的字素簇判据。
 *
 * ★ 与 TextBoundaryTest 的分工：那里钉单码位 / 预组合字符（café 的 é）的取侧规则，
 *   这里钉**分解形式组合字素**（基字 + 变音符）不许被按码位劈开 —— 两码位可能
 *   分属不同词类（中=CJK、U+0301=LATIN），按码位扫会在字素中间断词。
 * ★ 判据落在字节区间上：光标落在半个音标里是静默 bug，字符串断言看不出来。
 */
final class GraphemeWordBoundaryTest extends TestCase
{
    /** 中(0..3) + U+0301(3..5) 同字素；A(5..6) 另一词 */
    private const string TEXT = "中\xCC\x81A";

    public function testWordAtNeverSplitsGrapheme(): void
    {
        foreach ([0, 3, 4] as $offset) {
            self::assertSame([0, 5], TextBoundary::wordAt(self::TEXT, $offset),
                "字素内偏移 {$offset} 必须整簇成词，不得把 mark 划给后面的词");
        }
        self::assertSame([5, 6], TextBoundary::wordAt(self::TEXT, 5), 'A 独立成词');
    }

    public function testPreviousWordStartStaysOnGraphemeBoundary(): void
    {
        self::assertSame(0, TextBoundary::previousWordStart(self::TEXT, 5),
            '从 A 的词首向左，落在字素簇首而非 mark 内部');
        self::assertSame(5, TextBoundary::previousWordStart(self::TEXT, 6));
    }

    public function testNextWordStartStaysOnGraphemeBoundary(): void
    {
        self::assertSame(5, TextBoundary::nextWordStart(self::TEXT, 0),
            '从字素簇首向右到下一词，跳过整个字素');
        self::assertSame(6, TextBoundary::nextWordStart(self::TEXT, 3),
            '从字素内部向右也不停在 mark 与 A 之间');
    }

    public function testParagraphAtKeepsGraphemeIntact(): void
    {
        $text = "中\xCC\x81\nA";
        self::assertSame([0, 5], TextBoundary::paragraphAt($text, 3),
            '换行前的字素整簇归上一段');
        self::assertSame([6, 7], TextBoundary::paragraphAt($text, 6));
    }

    public function testPrecomposedAndSingleCodepointUnchanged(): void
    {
        // 预组合 é 是单码位，走原路径；分解形式 café+U+0301 则整簇成词。
        self::assertSame([0, 5], TextBoundary::wordAt('café x', 3));
        self::assertSame([0, 6], TextBoundary::wordAt("cafe\xCC\x81 x", 4),
            '分解形式的拉丁组合字素同样不裂开');
    }
}
