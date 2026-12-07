<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\BuiltinMessages;
use Drift\Text\Locale;
use PHPUnit\Framework\TestCase;

/**
 * 框架自带文案的随包表。
 *
 * 判据：① 按回退链找表（`en-GB` 命中 `en`）；② 没有表的语言返回 `null`
 * （中文默认文案就在源码里，再发一份 `zh` 是两份真相）；③ 表里每条都是非空串
 * —— 空串在界面上与"这行本来没内容"无法区分；④ 同一标签只造一个实例。
 */
final class BuiltinMessagesTest extends TestCase
{
    public function testResolvesThroughParents(): void
    {
        $en = BuiltinMessages::for(new Locale('en-GB'));

        self::assertNotNull($en);
        self::assertSame('Close', $en->translate('appBar.close'));
    }

    public function testNoTableForLanguageWithoutOne(): void
    {
        self::assertNull(BuiltinMessages::for(new Locale('zh-CN')));
        self::assertNull(BuiltinMessages::for(null));
    }

    public function testSubstitutesPlaceholders(): void
    {
        $en = BuiltinMessages::for(new Locale('en'));

        self::assertNotNull($en);
        // 前缀走占位符：英文语序与中文相反（`Something went wrong: X` / `X 出错`）
        self::assertSame('Something went wrong: 坏了', $en->translate('error.placeholder', ['message' => '坏了']));
        self::assertSame('2026', $en->translate('calendar.title.year', ['year' => 2026]));
    }

    public function testEveryEntryIsANonEmptyString(): void
    {
        foreach (BuiltinMessages::tags() as $tag) {
            $entries = BuiltinMessages::entries($tag);
            self::assertNotSame([], $entries, "{$tag} 表是空的");

            $table = BuiltinMessages::for(new Locale($tag));
            self::assertNotNull($table);

            foreach ($entries as $key => $_) {
                self::assertTrue($table->has($key), "{$tag} 缺 {$key}");
                self::assertNotSame('', $table->translate($key), "{$tag} 的 {$key} 是空串");
            }
        }
    }

    public function testInstanceIsSharedPerTag(): void
    {
        // 表是不可变共享资产：每帧每个控件各造一份没有意义
        self::assertSame(BuiltinMessages::for(new Locale('en')), BuiltinMessages::for(new Locale('en-US')));
    }
}
