<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\Locale;
use Drift\Text\NumberFormat;
use Drift\Text\NumberFormatData;
use PHPUnit\Framework\TestCase;

/**
 * 数字按 locale 分组。
 *
 * ★ 判据用**写死的 CLDR 符号与 pattern**（注释里给出），不拿 `NumberFormatData`
 *   自己核自己；表本身只核结构不变量。
 * ★ 非拉丁数字 / 12 进制那些**故意不做**的部分不在这里测 —— 它们读出来是拉丁数字，
 *   由文档（A227）承诺边界，不靠测试证明"没做"。
 */
final class NumberFormatTest extends TestCase
{
    public function testGroupingFollowsLocale(): void
    {
        $cases = [
            // #,##0.### · decimal="." group=","
            'en' => '1,234,567.5',
            'en-US' => '1,234,567.5',
            // #,##0.### · decimal="," group="."
            'de' => '1.234.567,5',
            // #,##,##0.### · 先三位、其后两位
            'hi' => '12,34,567.5',
            // #,##0.### · 分组符是窄空格 U+202F
            'fr' => "1\u{202F}234\u{202F}567,5",
            // 未收录 / 没装 locale ⇒ 根格式
            'xx-YY' => '1,234,567.5',
        ];

        foreach ($cases as $tag => $expected) {
            self::assertSame($expected, NumberFormat::of(new Locale($tag))->format(1234567.5), $tag);
        }

        self::assertSame('1,234,567.5', NumberFormat::of(null)->format(1234567.5));
    }

    public function testTrailingZerosAreTrimmedButPrecisionIsKept(): void
    {
        $en = NumberFormat::of(new Locale('en'));

        // 默认：最多 3 位、去尾零
        self::assertSame('2.5', $en->format(2.5));
        self::assertSame('2', $en->format(2.0));
        self::assertSame('0.125', $en->format(0.125));
        self::assertSame('0.125', $en->format(0.1254));

        // 固定位数：不裁
        self::assertSame('1.50', $en->format(1.5, 2));
        self::assertSame('1,234.00', $en->format(1234.0, 2));
        self::assertSame('1.235', $en->format(1.2346, 3));
    }

    public function testSignAndRoundToZero(): void
    {
        $en = NumberFormat::of(new Locale('en'));

        self::assertSame('-1,234.5', $en->format(-1234.5));
        self::assertSame('-0.4', $en->format(-0.4));
        // 收到 0 位时不能写成 `-0`
        self::assertSame('0', $en->format(-0.4, 0));
        self::assertSame('0', $en->format(0));
        self::assertSame('-1', $en->format(-1));
    }

    public function testBigIntegersStayExact(): void
    {
        $en = NumberFormat::of(new Locale('en'));

        // 整数不走 `number_format`（它内部转 float）：超过 2^53 的 id 必须逐位保留
        self::assertSame('9,007,199,254,740,993', $en->format(9007199254740993));
        self::assertSame('-9,223,372,036,854,775,808', $en->format(PHP_INT_MIN));
        self::assertSame('5.00', $en->format(5, 2));
    }

    public function testNonFinitePassesThrough(): void
    {
        $en = NumberFormat::of(new Locale('en'));

        self::assertSame('INF', $en->format(INF));
        self::assertSame('-INF', $en->format(-INF));
        self::assertSame('NAN', $en->format(NAN));
    }

    /**
     * 表的结构性不变量 —— 生成器已断言过一遍，这里守"有人手改生成物"。
     */
    public function testTableInvariants(): void
    {
        self::assertSame('49.0.0', NumberFormatData::VERSION);
        self::assertCount(657, NumberFormatData::BY_LOCALE, '换 CLDR 版本时这条与本文件一起改');

        foreach (NumberFormatData::BY_LOCALE as $tag => $entry) {
            self::assertSame($tag, \strtolower($tag), "标签必须小写：{$tag}");
            $parts = \explode('|', $entry);
            self::assertCount(3, $parts, "编码必须是 小数符|分组符|位数：{$tag} => {$entry}");
            self::assertNotSame('', $parts[0], "缺小数符：{$tag}");
            self::assertNotSame('', $parts[1], "缺分组符：{$tag}");
            self::assertSame($parts[0] !== $parts[1], true, "小数符与分组符不能相同：{$tag} => {$entry}");
            self::assertMatchesRegularExpression('/^\d{2}$/', $parts[2], "位数必须是两位数字：{$tag} => {$entry}");
            self::assertNotSame('00', $parts[2], "有分组符却没有位数：{$tag} => {$entry}");
        }
    }
}
