<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\DeterministicFontManager;
use Drift\Text\FontFamily;
use Drift\Text\FontSlant;
use Drift\Text\FontWeight;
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
}
