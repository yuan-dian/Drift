<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Text\DateFormatData;
use Drift\Text\Locale;
use Drift\Widget\BuildContext;
use Drift\Text\DateFormat;
use Drift\Widget\Picker\DatePicker;
use Drift\Widget\Picker\DateTimePicker;
use Drift\Widget\EnvironmentValues;
use Drift\Text\LocalDate;
use Drift\Text\LocalDateTime;
use Drift\Text\LocalTime;
use PHPUnit\Framework\TestCase;

/**
 * 日期 / 时刻的 locale 排版。
 *
 * ★ 判据用**写死的 CLDR 短格式**（每处注释就是官方 pattern）抽查，不拿
 *   `DateFormatData` 自己核自己 —— 用生成物核生成物是零信息量。
 * ★ 表本身只核结构性不变量（顺序是 y/m/d 的排列、分隔符非空），全文由
 *   `tools/gen-date-format-table.py` 生成，改表请改生成器。
 */
final class DateFormatTest extends TestCase
{
    private static function oct29(): LocalDate
    {
        return LocalDate::make(2026, 10, 29);
    }

    /**
     * 各语言的顺序与分隔符（pattern 见注释，来自 cldr-dates-full 49.0.0）。
     */
    public function testCldrDateOrder(): void
    {
        $cases = [
            // M/d/yy
            'en' => '10/29/2026',
            'en-US' => '10/29/2026',
            // dd/MM/y（CLDR 里 en-GB 与 en 是两条，回退链不能把它们混成一条）
            'en-GB' => '29/10/2026',
            // dd.MM.yy
            'de' => '29.10.2026',
            'de-CH' => '29.10.2026',
            // y/M/d
            'zh' => '2026/10/29',
            'zh-Hans' => '2026/10/29',
            // y/MM/dd
            'ja' => '2026/10/29',
            // dd/MM/y
            'fr' => '29/10/2026',
            // y-MM-dd
            'fr-CA' => '2026-10-29',
            // yy. M. d.（第二处分隔符带空格，取第一处的 `. `）
            'ko' => '2026. 10. 29',
            // d‏/M‏/y（原文带 RTL 标记，生成时已去掉）
            'ar-EG' => '29/10/2026',
        ];

        foreach ($cases as $tag => $expected) {
            self::assertSame($expected, DateFormat::of(new Locale($tag))->date(self::oct29()), $tag);
        }
    }

    public function testTimeSeparatorFollowsLocale(): void
    {
        $time = LocalTime::make(9, 5, 7);

        self::assertSame('09:05', DateFormat::of(new Locale('en'))->time($time), 'h:mm a ⇒ 恒 24 小时、恒补零');
        self::assertSame('09:05', DateFormat::of(new Locale('de'))->time($time), 'HH:mm');
        self::assertSame('09.05', DateFormat::of(new Locale('fi'))->time($time), 'H.mm');
        self::assertSame('09 h 05', DateFormat::of(new Locale('fr-CA'))->time($time), "HH 'h' mm");
        self::assertSame('09:05:07', DateFormat::of(new Locale('en'))->time($time, true));
    }

    public function testPaddingIsFixedWidth(): void
    {
        $day = LocalDate::make(2026, 1, 5);

        self::assertSame('01/05/2026', DateFormat::of(new Locale('en'))->date($day));
        self::assertSame('2026/01/05', DateFormat::of(new Locale('zh'))->date($day));
        self::assertSame('05.01.2026', DateFormat::of(new Locale('de'))->date($day));
    }

    /**
     * 回退链与 `BuiltinMessages` 同一条：只砍子标签；一条都没有 ⇒ 根格式。
     */
    public function testFallbackChain(): void
    {
        // zh-Hant-TW 没有自己的短格式 ⇒ 命中的是 zh-Hant
        self::assertSame('2026/10/29', DateFormat::of(new Locale('zh-Hant-TW'))->date(self::oct29()));
        // 未收录的标签不是"猜一门语言"，是根格式
        self::assertSame('2026-10-29', DateFormat::of(new Locale('xx-YY'))->date(self::oct29()));
        self::assertSame('2026-10-29', DateFormat::of(null)->date(self::oct29()));
        self::assertSame('09:05', DateFormat::of(null)->time(LocalTime::make(9, 5)));
    }

    public function testDateTimeJoinsWithSpace(): void
    {
        $at = LocalDateTime::make(self::oct29(), LocalTime::make(9, 5, 7));

        self::assertSame('29.10.2026 09:05', DateFormat::of(new Locale('de'))->dateTime($at));
        self::assertSame('29.10.2026 09:05:07', DateFormat::of(new Locale('de'))->dateTime($at, true));
        // 值类型自己的 `label()` 是"没有环境时"的根形态，与 locale 无关
        self::assertSame('2026-10-29 09:05', $at->label());
        self::assertSame('09:05', $at->time->label());
    }

    /**
     * 表的结构性不变量 —— 生成器已断言过一遍，这里守"有人手改生成物"。
     */
    public function testTableInvariants(): void
    {
        self::assertSame('49.0.0', DateFormatData::VERSION);
        self::assertCount(656, DateFormatData::DATE, '换 CLDR 版本时这条与本文件一起改');
        self::assertCount(656, DateFormatData::TIME);

        foreach (DateFormatData::DATE as $tag => $entry) {
            self::assertSame($tag, \strtolower($tag), "标签必须小写：{$tag}");
            self::assertGreaterThan(3, \strlen($entry), "缺分隔符：{$tag} => {$entry}");
            $order = \str_split(\substr($entry, 0, 3));
            \sort($order);
            self::assertSame(['d', 'm', 'y'], $order, "顺序不是 y/m/d 的排列：{$tag} => {$entry}");
            self::assertStringNotContainsString("\n", $entry, $tag);
        }

        foreach (DateFormatData::TIME as $tag => $entry) {
            self::assertNotSame('', $entry, "缺分隔符：{$tag}");
        }
    }

    public function testPickersDisplayByLocale(): void
    {
        $en = $this->withLocale('en-US');
        $de = $this->withLocale('de');

        self::assertSame(
            '10/29/2026',
            DatePicker::make()->value(self::oct29())->displayText($en),
        );
        self::assertSame(
            '29.10.2026',
            DatePicker::make()->value(self::oct29())->displayText($de),
        );

        $at = LocalDateTime::make(self::oct29(), LocalTime::make(9, 5));
        self::assertSame(
            '29.10.2026 09:05',
            DateTimePicker::make()->value($at)->displayText($de),
        );

        // 没装 locale ⇒ 根格式（与改动前逐字相同，基线不动）
        self::assertSame('2026-10-29', DatePicker::make()->value(self::oct29())->displayText(smokeContext()));
    }

    private function withLocale(string $tag): BuildContext
    {
        return smokeContext()->withEnv(
            EnvironmentValues::empty()->withKey(Locale::class, new Locale($tag)),
        );
    }
}
