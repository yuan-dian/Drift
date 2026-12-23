<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Text\TextStyle;
use PHPUnit\Framework\TestCase;

/**
 * 排版缓存的两条契约：**命中给同一份结果**，**条目数有上限**。
 *
 * ★ 上限这条挡的是内存泄漏而不是速度：键里有文本，而文本会变（每次按键一个新键、
 *   日志页每行都不同）。无界缓存在长会话里只涨不落，且**没有任何症状** ——
 *   只能靠 `cachedCount()` 咬。
 * ★ 判"命中"必须比**对象标识**：重排一遍得到的 `Paragraph` 内容一样，
 *   拿内容比等于什么都没判。
 */
final class MetricsCacheTest extends TestCase
{
    private function provider(): DeterministicMetricsProvider
    {
        return new DeterministicMetricsProvider(
            DeterministicFontManager::standard()->collection(),
            new DeterministicShaper(),
        );
    }

    public function testSameInputReusesTheSameParagraph(): void
    {
        $p = $this->provider();
        $style = TextStyle::of(14.0);

        $first = $p->layout('hello', $style, 100.0);
        $again = $p->layout('hello', $style, 100.0);

        self::assertSame($first, $again, '同键必须复用同一份结果');
        self::assertSame(1, $p->cachedCount());
    }

    /** 宽度是键的一部分：换 maxWidth 必须重排，不能拿旧结果糊弄 */
    public function testWidthIsPartOfTheKey(): void
    {
        $p = $this->provider();
        $style = TextStyle::of(14.0);

        $wide = $p->layout('中文中文中文', $style, 400.0);
        $narrow = $p->layout('中文中文中文', $style, 40.0);

        self::assertNotSame($wide, $narrow);
        self::assertGreaterThan($wide->lineCount(), $narrow->lineCount(), '窄宽度必须折更多行');
    }

    /**
     * 灌满之后条目数不越过两代上限。
     *
     * ★ 必须灌到 **1024 条以上**才咬得住：低于上限的灌法在"无界"实现下同样通过
     *   （实测把上限改成 100000 也不会红 —— 那种判据是装饰）。
     */
    public function testCacheIsBounded(): void
    {
        $p = $this->provider();
        $style = TextStyle::of(14.0);

        for ($i = 0; $i < 1500; $i++) {
            $p->layout('t' . $i, $style, 400.0);
        }

        self::assertLessThanOrEqual(1024, $p->cachedCount(), '两代各 512 条 ⇒ 上限 1024');
    }

    /**
     * 上一代里的常用键仍要命中 —— 这是"两代"而非"清空"的全部意义。
     *
     * ★ 判命中必须比**对象标识**：重排一遍得到的 `Paragraph` 内容一样。
     * ★ 只灌到刚好翻一代（512+），再灌就翻第二代、把这条挤掉了。
     */
    public function testPreviousGenerationStillHits(): void
    {
        $p = $this->provider();
        $style = TextStyle::of(14.0);

        $hot = $p->layout('hot', $style, 400.0);

        for ($i = 0; $i < 600; $i++) {
            $p->layout('t' . $i, $style, 400.0);
        }

        self::assertSame($hot, $p->layout('hot', $style, 400.0), '上一代里的常用键仍要命中');
    }

    public function testAdvanceIsCachedAndBounded(): void
    {
        $p = $this->provider();
        $style = TextStyle::of(14.0);

        $first = $p->advance('hello', $style);
        $again = $p->advance('hello', $style);
        self::assertSame($first, $again);
        self::assertSame(1, $p->cachedCount(), 'advance 命中缓存（不重复塑形）');

        for ($i = 0; $i < 1500; $i++) {
            $p->advance('t' . $i, $style);
        }
        self::assertLessThanOrEqual(1024, $p->cachedCount(), '单行宽度缓存同样有界');

        $p->clearCache();
        self::assertSame(0, $p->cachedCount(), 'clearCache 一并清掉宽度缓存');
    }

    public function testClearCacheDropsBothGenerations(): void
    {
        $p = $this->provider();
        $style = TextStyle::of(14.0);

        for ($i = 0; $i < 600; $i++) {
            $p->layout('t' . $i, $style, 400.0);
        }
        $p->clearCache();

        self::assertSame(0, $p->cachedCount());
    }
}
