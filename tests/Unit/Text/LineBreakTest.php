<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\Unicode\UnicodeData;
use Drift\Text\Paragraph;
use Drift\Text\TextStyle;
use Drift\Text\LineBreaker;
use Drift\Text\Utf8;
use PHPUnit\Framework\TestCase;

/**
 * UAX #14 断行：官方一致性用例（`LineBreakTest.txt`，与表同版）。
 *
 * ★ 判据来自 UCD，不是本仓生成器 —— 同 `GraphemeTest` 的纪律。
 * ★ 只比较内部位置（1..n-1）：sot / eot 不是 `LineBreaker::scan()` 的输出。
 */
final class LineBreakTest extends TestCase
{
    private const string DATA = __DIR__ . '/../../Data/UCD-16.0.0/LineBreakTest.txt';

    public function testUcdConformance(): void
    {
        self::assertSame('16.0.0', UnicodeData::VERSION, '判据文件与表的版本必须同版');

        $raw = \file_get_contents(self::DATA);
        self::assertIsString($raw, '缺 ' . self::DATA);

        $failures = [];
        $cases = 0;
        foreach (\explode("\n", $raw) as $number => $line) {
            $body = \trim(\explode('#', $line, 2)[0]);
            if ($body === '') {
                continue;
            }

            $marks = [];
            $text = '';
            $offsets = [];
            $offset = 0;
            foreach (\preg_split('/\s+/', $body) ?: [] as $token) {
                if ($token === '÷') {
                    $marks[] = true;
                } elseif ($token === '×') {
                    $marks[] = false;
                } else {
                    $cp = (int) \hexdec($token);
                    $offsets[] = $offset;
                    $text .= Utf8::encode($cp);
                    $offset += Utf8::byteLength($cp);
                }
            }

            $expected = [];
            $count = \count($offsets);
            for ($i = 1; $i < $count; $i++) {
                if ($marks[$i] ?? true) {
                    $expected[] = $offsets[$i];
                }
            }

            ++$cases;
            $actual = LineBreaker::scan($text)->offsets;
            if ($actual !== $expected) {
                $failures[] = \sprintf(
                    'line %d: 期望 [%s]，实际 [%s]',
                    $number + 1,
                    \implode(',', $expected),
                    \implode(',', $actual),
                );
            }
        }

        self::assertGreaterThan(16000, $cases, '用例文件没被解析出来');
        self::assertSame([], \array_slice($failures, 0, 8), \count($failures) . ' 处不符');
    }

    public function testHardBreakIsForcedAndCrLfIsOneBreak(): void
    {
        $lf = LineBreaker::scan("a\nb");
        self::assertSame([2], $lf->offsets);
        self::assertSame([2], $lf->forced);

        $crlf = LineBreaker::scan("a\r\nb");
        self::assertSame([3], $crlf->offsets, 'CRLF 只在 LF 之后断一次');
        self::assertSame([3], $crlf->forced);

        $cr = LineBreaker::scan("a\rb");
        self::assertSame([2], $cr->offsets);
        self::assertSame([2], $cr->forced);

        $bk = LineBreaker::scan("a\u{2028}b");
        self::assertSame([4], $bk->offsets, 'U+2028 是 BK（强制断行）');
        self::assertSame([4], $bk->forced);

        self::assertTrue(LineBreaker::isHardBreak(0x0A));
        self::assertTrue(LineBreaker::isHardBreak(0x2029));
        self::assertFalse(LineBreaker::isHardBreak(0x20));
    }

    public function testLayoutConsumesUax14Breaks(): void
    {
        $layout = static fn (string $text, float $width): Paragraph => smokeContext()
            ->metrics()
            ->layout($text, TextStyle::of(14.0), $width);

        self::assertSame(2, $layout("a\r\nb", INF)->lineCount(), 'CRLF 只断一次，不产生空行');
        self::assertSame(2, $layout("a\u{2028}b", INF)->lineCount(), 'U+2028（BK）强制换行');
        self::assertSame(2, $layout("a\u{0085}b", INF)->lineCount(), 'U+0085（NL）强制换行');

        // SP ÷ IS NU：空格后的 “.5” 可从小数点前断（LB15c）
        self::assertContains(9, LineBreaker::scan('subtract .5')->offsets, '空格后小数点前可断');
    }

    public function testApplicationCases(): void
    {
        // CJK 禁则：，不能落行首，所以“中，”之间不可断；逗号后可断
        self::assertSame([3, 9], LineBreaker::scan('中中，中')->offsets);

        // 拉丁词不拆；空格后断
        self::assertSame([6], LineBreaker::scan('hello world')->offsets);

        // 数字整体不断
        self::assertSame([], LineBreaker::scan('1,234.56')->offsets);

        // 连字符后可断（HY × NU 例外：连字符后跟数字不断）
        self::assertSame([3], LineBreaker::scan('ab-cd')->offsets);
        self::assertSame([], LineBreaker::scan('a-1')->offsets);

        // 零宽空格后可断（U+200B 占 3 字节 ⇒ 偏移 5）
        self::assertSame([5], LineBreaker::scan("ab\u{200B}cd")->offsets);

        // 国旗 RI 成对：每两个一组之间才断
        $flags = "🇦🇧🇨🇩";
        self::assertSame([8], LineBreaker::scan($flags)->offsets);
    }
}
