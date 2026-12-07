<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\ArrayMessages;
use Drift\Text\Locale;
use PHPUnit\Framework\TestCase;

/**
 * i18n 最小闭环：语言判定 + 消息表。
 *
 * 判据：① `Locale` 只做判定（主语言子标签 / RTL），空标签构造即抛；
 * ② `Messages` 缺失必须返回 key —— 返回空串在界面上与"本来没内容"无法区分；
 * ③ 占位符只替换已知名字，不误伤文案里的其它冒号。
 */
final class MessagesTest extends TestCase
{
    public function testLocaleLanguageSubtag(): void
    {
        self::assertSame('zh', (new Locale('zh-CN'))->language());
        self::assertSame('en', (new Locale('en'))->language());
        self::assertSame('ar', (new Locale('ar-EG'))->language());
        self::assertSame('zh', (new Locale('zh_CN'))->language());
    }

    public function testLocaleRtlIsLanguageLevel(): void
    {
        self::assertTrue((new Locale('ar'))->isRtl());
        self::assertTrue((new Locale('he-IL'))->isRtl());
        self::assertFalse((new Locale('zh-CN'))->isRtl());
        self::assertFalse((new Locale('en'))->isRtl());
    }

    public function testParentsWalkFromSpecificToGeneral(): void
    {
        // 回退链的骨架：查表按这条链由具体到泛化，末项必须等于 language()
        self::assertSame(['zh-hant-tw', 'zh-hant', 'zh'], (new Locale('zh-Hant-TW'))->parents());
        self::assertSame(['en-us', 'en'], (new Locale('en_US'))->parents());
        self::assertSame(['en'], (new Locale('en'))->parents());
        self::assertSame('zh', (new Locale('zh-Hant-TW'))->language());
    }

    public function testParentsStopBeforeExtensionSubtags(): void
    {
        // `-u-` / `-x-` 之后不再切：`en-US-u-ca-gregory` 的父级是 `en-US`，
        // 不是 `en-US-u-ca`（那种标签谁也不认识，白查一次还让人以为链有三级）
        self::assertSame(['en-us', 'en'], (new Locale('en-US-u-ca-gregory'))->parents());

        // 整条标签都是私有段 ⇒ 切不出父级，原样返回（不抛、不返回空串）
        self::assertSame([], (new Locale('x-private'))->parents());
        self::assertSame('x-private', (new Locale('x-private'))->language());
    }

    public function testEmptyLocaleTagThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Locale('');
    }

    public function testTranslateReturnsTextAndSubstitutesArgs(): void
    {
        $messages = new ArrayMessages([
            'greet' => '你好，:name',
            'plain' => '只有冒号: 没有占位符',
        ]);

        self::assertSame('你好，小明', $messages->translate('greet', ['name' => '小明']));
        // 未传的占位符原样保留（可见的漏参，不是静默清空）
        self::assertSame('你好，:name', $messages->translate('greet'));
        // 文案里不带 `:` 前缀的冒号不该被替换逻辑动到
        self::assertSame('只有冒号: 没有占位符', $messages->translate('plain'));
    }

    public function testLongerPlaceholderWinsRegardlessOfArgOrder(): void
    {
        $messages = new ArrayMessages(['x' => '共 :num 项，名称 :n']);

        // `:n` 是 `:num` 的前缀：短名先换会把 `:num` 削成 `1um`，而且结果随
        // `$args` 的书写顺序变 —— 必须两种顺序都得到同一句。
        self::assertSame('共 5 项，名称 A', $messages->translate('x', ['n' => 'A', 'num' => 5]));
        self::assertSame('共 5 项，名称 A', $messages->translate('x', ['num' => 5, 'n' => 'A']));
    }

    public function testSubstitutionIsSinglePass(): void
    {
        $messages = new ArrayMessages(['x' => ':a 和 :b']);

        // 单次扫描：`:a` 换出来的 `:b` 不会被 `:b` 的取值再吃一遍。
        // 换成逐条 `str_replace` 就会变成 `X 和 X` —— 参数值里带占位符时静默串味。
        self::assertSame(':b 和 X', $messages->translate('x', ['a' => ':b', 'b' => 'X']));
    }

    public function testMissingKeyReturnsKeyNotEmptyString(): void
    {
        $messages = new ArrayMessages([]);

        self::assertSame('missing.key', $messages->translate('missing.key'));
        self::assertFalse($messages->has('missing.key'));
    }

    public function testHasDistinguishesMissingFromEmptyText(): void
    {
        $messages = new ArrayMessages(['empty' => '']);

        self::assertTrue($messages->has('empty'));
        self::assertSame('', $messages->translate('empty'));
    }
}
