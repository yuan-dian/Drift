<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Bench;

use Drift\Dev\Bench\AotMicro;
use Drift\Dev\Bench\AotMicroCompare;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 阶梯表的**解析与相除**（A98 的量具，2026-12-04 补回入口时一并钉住）。
 *
 * ★ 这些错法都很安静，所以值得单测：
 *   解析器只认"标签 + 7 个数字"的形状 —— 少认一列、少认一级，比值表照样打印，
 *   只是悄悄少算了。而 A98 的结论（热路径别用闭包换接口）就建在这张表上。
 *
 * ## 五条口径
 *
 * | # | 口径 | 错的后果 |
 * |---|---|---|
 * | ① | `parse()` 与 `report()` 往返一致（长标签不丢） | 列宽一改就静默少行 |
 * | ② | 取的是 `ns/op`（第 4 列），不是 `minUs` | 比值整体偏 1000 倍，看不出 |
 * | ③ | 级集合与 `n` 的唯一权威是 `levels()` | 两侧互相比看不出"一起漏掉一级" |
 * | ④ | 缺级 / 多级 / `n` 不同 ⇒ 不可比 | 拿不可比的表相除，比值是垃圾 |
 * | ⑤ | 同侧多次运行取 **min**，`n` 不同则不可合并 | 抖动被平均进去，比值漂 |
 */
final class AotMicroCompareTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        return [
            ['label' => 'L00 fold', 'n' => 800000, 'minUs' => 1.20, 'nsPerOp' => 1.50, 'jitter' => 1.02, 'linear' => 1.50, 'checksum' => 800000],
            // 21 字符，超过 `report()` 的 `%-16s` ⇒ 列会错位，解析不能靠列位置
            ['label' => 'L15 a-very-long-label', 'n' => 400000, 'minUs' => 21.60, 'nsPerOp' => 54.00, 'jitter' => 1.05, 'linear' => 1.80, 'checksum' => 400000],
        ];
    }

    /** @return array<string, int> */
    private static function expected(): array
    {
        return ['L00 fold' => 800000, 'L15 a-very-long-label' => 400000];
    }

    /** 真跑 `report()` 再解析回来 —— 手抄一份表格等于把列宽写死两遍。 */
    private static function roundTrip(): array
    {
        \ob_start();
        AotMicro::report(self::rows(), [], 'selftest', 1234);
        $text = (string) \ob_get_clean();

        return AotMicroCompare::parse($text);
    }

    #[Test]
    public function testRoundTripKeepsEveryRow(): void
    {
        $back = self::roundTrip();

        self::assertCount(2, $back['rows'], '长标签那行不能被漏掉');
        self::assertSame(1234, $back['base'], 'base 从表头读');
    }

    #[Test]
    public function testParsesNsPerOpNotMinUs(): void
    {
        $back = self::roundTrip();

        self::assertSame(1.50, $back['rows']['L00 fold']['nsPerOp']);
        self::assertSame(800000, $back['rows']['L00 fold']['n']);
    }

    #[Test]
    public function testSameSideIsComparable(): void
    {
        $rows = self::roundTrip()['rows'];

        self::assertTrue(AotMicroCompare::compare($rows, $rows, self::expected())['ok']);
    }

    #[Test]
    public function testDifferentNIsNotComparable(): void
    {
        $rows = self::roundTrip()['rows'];
        $other = $rows;
        $other['L00 fold']['n'] = 400000;

        $result = AotMicroCompare::compare($rows, $other, self::expected());

        self::assertFalse($result['ok']);
        self::assertStringContainsString('n=400000', \implode(' ', $result['problems']));
    }

    #[Test]
    public function testMissingLevelIsNotComparable(): void
    {
        $rows = self::roundTrip()['rows'];
        $short = $rows;
        unset($short['L15 a-very-long-label']);

        $result = AotMicroCompare::compare($rows, $short, self::expected());

        self::assertFalse($result['ok']);
        self::assertStringContainsString('缺这一级', \implode(' ', $result['problems']));
    }

    #[Test]
    public function testExtraLevelIsNotComparable(): void
    {
        $rows = self::roundTrip()['rows'];
        $extra = $rows + ['L16 ghost' => ['n' => 1, 'nsPerOp' => 1.0]];

        $result = AotMicroCompare::compare($rows, $extra, self::expected());

        self::assertFalse($result['ok']);
        self::assertStringContainsString('多出一级', \implode(' ', $result['problems']));
    }

    #[Test]
    public function testNotALadderTableParsesToNothing(): void
    {
        self::assertSame([], AotMicroCompare::parse("随便什么\n")['rows']);
    }

    #[Test]
    public function testMergeTakesMinPerLevel(): void
    {
        $a = ['base' => 200000, 'rows' => ['L00 fold' => ['n' => 800000, 'nsPerOp' => 2.0]]];
        $b = ['base' => 200000, 'rows' => ['L00 fold' => ['n' => 800000, 'nsPerOp' => 1.5]]];

        $merged = AotMicroCompare::merge([$a, $b]);

        self::assertSame([], $merged['problems']);
        self::assertSame(1.5, $merged['rows']['L00 fold']['nsPerOp']);
    }

    #[Test]
    public function testMergeRejectsDifferentN(): void
    {
        $a = ['base' => 200000, 'rows' => ['L00 fold' => ['n' => 800000, 'nsPerOp' => 2.0]]];
        $b = ['base' => 400000, 'rows' => ['L00 fold' => ['n' => 1600000, 'nsPerOp' => 1.5]]];

        $merged = AotMicroCompare::merge([$a, $b]);

        self::assertNotSame([], $merged['problems']);
    }
}
