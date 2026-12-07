<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\LocaleNegotiator;
use PHPUnit\Framework\TestCase;

/**
 * 语言协商：两份清单的匹配规则。
 *
 * 判据：① 按偏好顺序走；② 每门语言由具体到泛化（`en-GB` 命中 `en`）；
 * ③ 不做近似匹配（`zh-TW` 不命中 `zh-CN`，返回 null 让调用方用默认）；
 * ④ 空清单 / 空标签不炸，也不吞掉后面的偏好。
 */
final class LocaleNegotiatorTest extends TestCase
{
    public function testExactMatchWins(): void
    {
        $locale = LocaleNegotiator::negotiate(['zh-CN', 'en'], ['zh-CN']);

        self::assertNotNull($locale);
        self::assertSame('zh-CN', $locale->tag);
    }

    public function testFallsBackToParentOfPreferred(): void
    {
        // 系统是 en-GB，应用只有 en ⇒ 用 en（不是"没匹配"）
        $locale = LocaleNegotiator::negotiate(['zh-CN', 'en'], ['en-GB']);

        self::assertNotNull($locale);
        self::assertSame('en', $locale->tag);
    }

    public function testPreferenceOrderBeatsAvailableOrder(): void
    {
        // 用户先要 en，应用默认是 zh-CN ⇒ 跟用户，不跟默认
        $locale = LocaleNegotiator::negotiate(['zh-CN', 'en'], ['en-US', 'zh-CN']);

        self::assertNotNull($locale);
        self::assertSame('en', $locale->tag);
    }

    public function testSkipsPreferencesWithNoTable(): void
    {
        $locale = LocaleNegotiator::negotiate(['zh-CN'], ['de-DE', 'ja', 'zh-CN']);

        self::assertNotNull($locale);
        self::assertSame('zh-CN', $locale->tag);
    }

    public function testDoesNotApproximateAcrossRegions(): void
    {
        // zh-TW 与 zh-CN 共享 `zh` 父级，但应用只有 zh-CN ⇒ 不硬塞繁体用户
        self::assertNull(LocaleNegotiator::negotiate(['zh-CN'], ['zh-TW']));
        // 反过来也一样：应用只有 zh-TW 时不把简体用户塞进去
        self::assertNull(LocaleNegotiator::negotiate(['zh-TW'], ['zh-CN']));
    }

    public function testEmptyInputsReturnNull(): void
    {
        self::assertNull(LocaleNegotiator::negotiate([], ['en']));
        self::assertNull(LocaleNegotiator::negotiate(['en'], []));
        self::assertNull(LocaleNegotiator::negotiate(['en'], ['', '']));
    }

    public function testKeepsTheAppSpelling(): void
    {
        // 比对用小写连字符，返回用应用给的写法：`zh_CN` 不该被悄悄改写
        $locale = LocaleNegotiator::negotiate(['zh_CN'], ['zh-CN']);

        self::assertNotNull($locale);
        self::assertSame('zh_CN', $locale->tag);
    }

    public function testPrivateUseTagDoesNotCrash(): void
    {
        // `x-private` 切不出父级（parents() 为空）⇒ 不匹配，也不抛
        self::assertNull(LocaleNegotiator::negotiate(['en'], ['x-private']));
    }

    /**
     * Windows 的 MUI 列表给的是 `zh-Hans-CN`（带 script），不是 `zh-CN`。
     *
     * ★ RFC 4647 只从**尾部**截断 ⇒ `zh-Hans-CN` 截到 `zh-Hans` / `zh`，永远截不到
     *   `zh-CN`。所以简体应用要声明 `zh-Hans`，否则中文用户静默落到默认值 ——
     *   现象与"协商成功"一模一样，这条判据就是那次真机探针抓出来的。
     */
    public function testScriptSubtagMatchesSimplifiedButNotRegion(): void
    {
        $locale = LocaleNegotiator::negotiate(['zh-Hans', 'en'], ['zh-Hans-CN']);

        self::assertNotNull($locale);
        self::assertSame('zh-Hans', $locale->tag);

        self::assertNull(LocaleNegotiator::negotiate(['zh-CN'], ['zh-Hans-CN']));
    }
}
