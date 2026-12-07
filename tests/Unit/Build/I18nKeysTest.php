<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Build;

use Drift\Dev\Build\I18nKeys;
use PHPUnit\Framework\TestCase;

/**
 * 内置文案对账的合成用例。
 *
 * 四类漂移各一条牙：源码有表里没有（漏翻）、表里有源码没用（死键）、动态家族整族
 * 没翻、**占位符集合不一致**（表里写 `:months` 只在英文下露 `:months`）。
 * 另加三条防误报：变量键不算字面量、家族键算可达、语序不同不算漂移。
 */
final class I18nKeysTest extends TestCase
{
    public function testScanSeparatesLiteralsFromFamiliesAndKeepsDefaults(): void
    {
        $scan = I18nKeys::scan([
            'src/A.php' => "return \$ctx->text('a.b', ':x 与 :y');",
            'src/B.php' => "return \$ctx->text('c.' . \$n, \$n . ' 月');",
            'src/C.php' => "return \$ctx->text(\$key, '丁');",
        ]);

        self::assertSame(['a.b' => 'src/A.php'], $scan['literal']);
        self::assertSame(['c.' => 'src/B.php'], $scan['family']);
        self::assertSame(['a.b' => ':x 与 :y'], $scan['default']);
    }

    public function testPlaceholdersAreUniqueAndSorted(): void
    {
        self::assertSame(['a', 'b'], I18nKeys::placeholders(':b :a :b'));
        // 数字开头的不是占位符（`12:30` 这种时间不会被当成参数）
        self::assertSame([], I18nKeys::placeholders('12:30'));
    }

    public function testCleanSetHasNoErrors(): void
    {
        self::assertSame(
            [],
            I18nKeys::diff(
                ['a.b' => 'src/A.php'],
                [],
                ['a.b' => ':x 与 :y'],
                ['a.b' => ':y and :x'],
            ),
        );
    }

    public function testMissingTranslationIsRed(): void
    {
        $errors = I18nKeys::diff(['a.b' => 'src/A.php'], [], ['a.b' => '甲'], []);

        self::assertCount(1, $errors);
        self::assertStringContainsString('src/A.php', $errors[0]);
        self::assertStringContainsString('a.b', $errors[0]);
    }

    public function testNonLiteralDefaultIsRed(): void
    {
        // 缺省是算出来的 ⇒ 占位符无从对账。宁可报红，不静默跳过（那是绿壳）
        $errors = I18nKeys::diff(
            ['a.b' => 'src/A.php'],
            [],
            [],
            ['a.b' => 'A'],
        );

        self::assertCount(1, $errors);
        self::assertStringContainsString('不是字面量', $errors[0]);
    }

    public function testFamilyWithoutAnyTranslationIsRed(): void
    {
        $errors = I18nKeys::diff([], ['m.' => 'src/A.php'], [], ['other' => 'X']);

        // `other` 也是死键 ⇒ 两条红：整族没翻 + 表里多一条
        self::assertCount(2, $errors);
        self::assertStringContainsString('m.* 这一族一条翻译都没有', $errors[0]);
        self::assertStringContainsString('死键', $errors[1]);
    }

    public function testFamilyCoverageCountsAsReachable(): void
    {
        self::assertSame(
            [],
            I18nKeys::diff([], ['m.' => 'src/A.php'], [], ['m.1' => '一', 'm.2' => '二']),
        );
    }

    public function testFamilyGapIsRed(): void
    {
        // 翻了一半：第 3 格静默回退中文，整族判据照样绿 —— 所以判 1..N 连续
        $errors = I18nKeys::diff([], ['m.' => 'src/A.php'], [], ['m.1' => '一', 'm.2' => '二', 'm.4' => '四']);

        self::assertCount(1, $errors);
        self::assertStringContainsString('缺 m.3', $errors[0]);
    }

    public function testNonNumericSuffixIsNotJudged(): void
    {
        // 没有"第几格"概念的家族不硬判（硬判只会误报）
        self::assertSame(
            [],
            I18nKeys::diff([], ['m.' => 'src/A.php'], [], ['m.foo' => '甲', 'm.bar' => '乙']),
        );
    }

    public function testDeadKeyIsRed(): void
    {
        $errors = I18nKeys::diff(['a.b' => 'src/A.php'], [], ['a.b' => '甲'], ['a.b' => 'A', 'gone.key' => 'B']);

        self::assertCount(1, $errors);
        self::assertStringContainsString('gone.key', $errors[0]);
    }

    public function testPlaceholderDriftIsRed(): void
    {
        // 表里少一个占位符：英文界面会原样显示 `:month`
        $errors = I18nKeys::diff(
            ['calendar.title.day' => 'src/A.php'],
            [],
            ['calendar.title.day' => ':year 年 :month'],
            ['calendar.title.day' => ':month :year'],
        );
        self::assertSame([], $errors, '语序不同不算漂移');

        $errors = I18nKeys::diff(
            ['calendar.title.day' => 'src/A.php'],
            [],
            ['calendar.title.day' => ':year 年 :month'],
            ['calendar.title.day' => ':years :month'],
        );
        self::assertCount(1, $errors);
        self::assertStringContainsString(':years', $errors[0]);
        self::assertStringContainsString(':year', $errors[0]);
    }
}
