<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\BitmapFontFace;
use Drift\Text\DeterministicFontCollection;
use Drift\Text\DeterministicFontData;
use Drift\Text\DeterministicFontManager;
use Drift\Text\FontFamily;
use Drift\Text\FontSlant;
use Drift\Text\FontWeight;
use Drift\Text\NotdefFontFace;
use PHPUnit\Framework\TestCase;

/**
 * 回退链缓存：样式 → 链只排一次，`faceFor()` 仍沿同一条链逐面问覆盖。
 *
 * ★ 断言的是**选择结果不变**，不是"调用了几次 sort"（那会把实现写进判据）。
 */
final class FontCollectionTest extends TestCase
{
    public function testResolveIsStableAndFaceForWalksThatChain(): void
    {
        $collection = DeterministicFontManager::standard()->collection();
        $family = FontFamily::sans();
        $weight = FontWeight::Regular;
        $slant = FontSlant::Normal;

        $chain = $collection->resolve($family, $weight, $slant);
        self::assertNotSame([], $chain);
        self::assertSame($chain, $collection->resolve($family, $weight, $slant));

        foreach ([0x20, 0x61, 0x4E2D, 0x6587, 0x00E9, 0x1F600] as $codepoint) {
            $expected = $collection->notdef();
            foreach ($chain as $face) {
                if ($face->hasGlyph($codepoint)) {
                    $expected = $face;
                    break;
                }
            }
            self::assertSame(
                $expected,
                $collection->faceFor($codepoint, $family, $weight, $slant),
                \sprintf('U+%04X 必须选中链上第一个含字形的面', $codepoint),
            );
        }
    }

    public function testNamedFamilyWithSameNameDoesNotBorrowLogicalChain(): void
    {
        $collection = DeterministicFontManager::standard()->collection();

        $logical = $collection->resolve(FontFamily::sans(), FontWeight::Regular, FontSlant::Normal);
        // 同名显式家族按注册名取到同一条链；缓存键仍要把 logical 分开，别让两者串味
        self::assertSame(
            $logical,
            $collection->resolve(FontFamily::named('sans'), FontWeight::Regular, FontSlant::Normal),
        );
        self::assertSame(
            [],
            $collection->resolve(FontFamily::named('not-registered'), FontWeight::Regular, FontSlant::Normal),
        );
        self::assertSame(
            $collection->notdef(),
            $collection->faceFor(0x4E2D, FontFamily::named('not-registered'), FontWeight::Regular, FontSlant::Normal),
        );
    }

    /**
     * 缓存键的四个轴缺一不可：家族名、逻辑/显式、字重、倾斜。
     *
     * ★ 内置字体栈每个家族只有一个字重/倾斜 ⇒ `standard()` 上这**两条轴根本走不到**
     *   （问 Bold 和 Regular 拿到同一条链，键里漏掉字重也不会有症状）。所以这里
     *   自己拼一个同家族三种字形的集合 —— 只有它能证明缓存没把轴吞掉。
     * ★ 断言取 `[0]`（链首）：排序键是「倾斜匹配 → 字重距离 → 注册序」，三种字形
     *   各自精确匹配时链首唯一。
     */
    public function testWeightAndSlantArePartOfTheResolveCacheKey(): void
    {
        $glyphs = DeterministicFontData::latin();
        $regular = BitmapFontFace::fromGlyphs('sans', FontWeight::Regular, FontSlant::Normal, 32, 28, 4, 0, $glyphs);
        $bold = BitmapFontFace::fromGlyphs('sans', FontWeight::Bold, FontSlant::Normal, 32, 28, 4, 0, $glyphs);
        $italic = BitmapFontFace::fromGlyphs('sans', FontWeight::Regular, FontSlant::Italic, 32, 28, 4, 0, $glyphs);

        $collection = new DeterministicFontCollection(['sans' => [$regular, $bold, $italic]], new NotdefFontFace());
        $family = FontFamily::sans();

        self::assertSame($regular, $collection->resolve($family, FontWeight::Regular, FontSlant::Normal)[0]);
        self::assertSame($bold, $collection->resolve($family, FontWeight::Bold, FontSlant::Normal)[0], '字重是键的一部分');
        self::assertSame($italic, $collection->resolve($family, FontWeight::Regular, FontSlant::Italic)[0], '倾斜是键的一部分');
        self::assertSame($regular, $collection->resolve($family, FontWeight::Regular, FontSlant::Normal)[0], '回到第一次问的那条仍是它');
    }
}
