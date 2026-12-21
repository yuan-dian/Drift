<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\BitmapFontFace;
use Drift\Text\DeterministicFontCollection;
use Drift\Text\DeterministicFontData;
use Drift\Text\DeterministicFontManager;
use Drift\Text\FontFamily;
use Drift\Text\FontFace;
use Drift\Text\FontMetrics;
use Drift\Text\FontSlant;
use Drift\Text\FontWidth;
use Drift\Text\FontWeight;
use Drift\Text\GlyphBitmap;
use Drift\Text\NotdefFontFace;
use Drift\Text\VariableFontFace;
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

    public function testFallbackFacesAppendToEveryChain(): void
    {
        $glyphs = DeterministicFontData::latin();
        $primary = BitmapFontFace::fromGlyphs('sans', FontWeight::Regular, FontSlant::Normal, 32, 28, 4, 0, $glyphs);
        $emoji = BitmapFontFace::fromGlyphs('emoji', FontWeight::Regular, FontSlant::Normal, 16, 14, 2, 0, [0x1F600 => ['#']]);

        $collection = new DeterministicFontCollection(['sans' => [$primary]], new NotdefFontFace(), 'sans', [$emoji]);
        $family = FontFamily::sans();
        $weight = FontWeight::Regular;
        $slant = FontSlant::Normal;

        self::assertSame([$primary, $emoji], $collection->resolve($family, $weight, $slant), '回退面追加在主链末尾');
        self::assertSame($primary, $collection->faceFor(0x41, $family, $weight, $slant), '主链覆盖时优先主链');
        self::assertSame($emoji, $collection->faceFor(0x1F600, $family, $weight, $slant), '主链缺字落到全局回退面');
        self::assertSame(
            [],
            $collection->resolve(FontFamily::named('not-registered'), $weight, $slant),
            '显式家族名未注册仍返回空（不借回退面）',
        );
    }

    public function testManagerFallbackReachesCollection(): void
    {
        $manager = DeterministicFontManager::standard();
        $emoji = BitmapFontFace::fromGlyphs('emoji', FontWeight::Regular, FontSlant::Normal, 16, 14, 2, 0, [0x1F600 => ['#']]);
        $manager->registerFallback($emoji);

        self::assertContains($emoji, $manager->collection()->resolve(FontFamily::sans(), FontWeight::Regular, FontSlant::Normal));
    }

    public function testWidthIsPartOfRankingAndCacheKey(): void
    {
        $glyphs = DeterministicFontData::latin();
        $normal = BitmapFontFace::fromGlyphs('sans', FontWeight::Regular, FontSlant::Normal, 32, 28, 4, 0, $glyphs);
        $condensed = BitmapFontFace::fromGlyphs('sans', FontWeight::Regular, FontSlant::Normal, 32, 28, 4, 0, $glyphs, FontWidth::Condensed);
        $expanded = BitmapFontFace::fromGlyphs('sans', FontWeight::Regular, FontSlant::Normal, 32, 28, 4, 0, $glyphs, FontWidth::Expanded);

        $collection = new DeterministicFontCollection(['sans' => [$normal, $condensed, $expanded]], new NotdefFontFace());
        $family = FontFamily::sans();
        $weight = FontWeight::Regular;
        $slant = FontSlant::Normal;

        self::assertSame($normal, $collection->resolve($family, $weight, $slant, FontWidth::Normal)[0]);
        self::assertSame($condensed, $collection->resolve($family, $weight, $slant, FontWidth::Condensed)[0], '字宽是键的一部分');
        self::assertSame($expanded, $collection->resolve($family, $weight, $slant, FontWidth::Expanded)[0]);
        self::assertSame($normal, $collection->resolve($family, $weight, $slant, FontWidth::Normal)[0], '回到第一次问的那条仍是它');
    }

    public function testVariableFaceDerivesCoordinatesForRequestedStyle(): void
    {
        $variable = new VariableTestFace('sans');
        $collection = new DeterministicFontCollection(['sans' => [$variable]], new NotdefFontFace());
        $family = FontFamily::sans();

        self::assertSame($variable, $collection->resolve($family, FontWeight::Regular, FontSlant::Normal)[0], '默认样式 ⇒ 原面');

        $bold = $collection->resolve($family, FontWeight::Bold, FontSlant::Normal)[0];
        self::assertNotSame($variable, $bold);
        self::assertSame(['wght' => 700.0], $bold->variations(), '字重自动派生到 wght 轴');
        self::assertSame('var:wght=700', $bold->fontKey());

        $condensed = $collection->resolve($family, FontWeight::Regular, FontSlant::Normal, FontWidth::Condensed)[0];
        self::assertSame(['wdth' => 75.0], $condensed->variations(), '字宽自动派生到 wdth 轴');

        $explicit = $collection->resolve($family, FontWeight::Regular, FontSlant::Normal, FontWidth::Normal, ['wght' => 650.0])[0];
        self::assertSame(['wght' => 650.0], $explicit->variations(), '显式轴坐标覆盖自动派生');
        self::assertSame(
            $explicit,
            $collection->resolve($family, FontWeight::Regular, FontSlant::Normal, FontWidth::Normal, ['wght' => 650.0])[0],
            '显式轴坐标是缓存键的一部分',
        );
    }

    public function testMatchingFollowsCssFontsOrder(): void
    {
        $glyphs = DeterministicFontData::latin();
        $make = static fn (FontWeight $w, FontSlant $s, FontWidth $wd = FontWidth::Normal): BitmapFontFace =>
            BitmapFontFace::fromGlyphs('sans', $w, $s, 32, 28, 4, 0, $glyphs, $wd);

        // 字宽优先于倾斜：请求 Condensed + Italic 时宁可换倾斜也不换字宽
        $italic = $make(FontWeight::Regular, FontSlant::Italic);
        $condensed = $make(FontWeight::Regular, FontSlant::Normal, FontWidth::Condensed);
        $collection = new DeterministicFontCollection(['sans' => [$italic, $condensed]], new NotdefFontFace());
        self::assertSame(
            $condensed,
            $collection->resolve(FontFamily::sans(), FontWeight::Regular, FontSlant::Italic, FontWidth::Condensed)[0],
            '字宽匹配优先于倾斜',
        );

        // 字重：请求 400 时 500 先于 300；请求 500 时 400 先于 600
        $light = $make(FontWeight::Light, FontSlant::Normal);
        $medium = $make(FontWeight::Medium, FontSlant::Normal);
        $collection = new DeterministicFontCollection(['sans' => [$light, $medium]], new NotdefFontFace());
        self::assertSame(
            $medium,
            $collection->resolve(FontFamily::sans(), FontWeight::Regular, FontSlant::Normal)[0],
            '400 缺时 500 先于 300',
        );
        $regular = $make(FontWeight::Regular, FontSlant::Normal);
        $semiBold = $make(FontWeight::SemiBold, FontSlant::Normal);
        $collection = new DeterministicFontCollection(['sans' => [$semiBold, $regular]], new NotdefFontFace());
        self::assertSame(
            $regular,
            $collection->resolve(FontFamily::sans(), FontWeight::Medium, FontSlant::Normal)[0],
            '500 缺时 400 先于 600',
        );

        // 倾斜：斜体缺时 Oblique 先于 Normal
        $normal = $make(FontWeight::Regular, FontSlant::Normal);
        $oblique = $make(FontWeight::Regular, FontSlant::Oblique);
        $collection = new DeterministicFontCollection(['sans' => [$normal, $oblique]], new NotdefFontFace());
        self::assertSame(
            $oblique,
            $collection->resolve(FontFamily::sans(), FontWeight::Regular, FontSlant::Italic)[0],
            '斜体缺时 Oblique 先于 Normal',
        );
    }
}

/** @internal 可变面替身：wght / wdth 两轴 */
final class VariableTestFace implements VariableFontFace
{
    /** @var array<string, float> */
    private readonly array $variations;

    /**
     * @param array<string, float> $variations
     */
    public function __construct(
        private readonly string $family = 'sans',
        array $variations = [],
        private readonly ?self $base = null,
    ) {
        \ksort($variations);
        $this->variations = $variations;
    }

    public function familyName(): string { return $this->family; }
    public function weight(): FontWeight { return FontWeight::Regular; }
    public function slant(): FontSlant { return FontSlant::Normal; }
    public function width(): FontWidth { return FontWidth::Normal; }
    public function metrics(): FontMetrics { return FontMetrics::fromUnits(800, 200, 0, 1000); }
    public function unitsPerEm(): int { return 1000; }
    public function hasGlyph(int $codepoint): bool { return true; }

    public function fontKey(): string
    {
        $axes = [];
        foreach ($this->variations as $tag => $value) {
            $axes[] = $tag . '=' . (string) $value;
        }

        return 'var:' . \implode(',', $axes);
    }

    /** @return array<string, float> */
    public function variations(): array { return $this->variations; }

    public function glyphId(int $codepoint): int { return 1; }
    public function glyphAdvance(int $codepoint): float { return 0.5; }
    public function rasterizeGlyph(int $glyphId, float $pixelSize): ?GlyphBitmap { return null; }

    public function axes(): array
    {
        return [
            'wght' => ['min' => 100.0, 'default' => 400.0, 'max' => 900.0],
            'wdth' => ['min' => 50.0, 'default' => 100.0, 'max' => 200.0],
        ];
    }

    public function withVariations(array $variations): self
    {
        $normalized = [];
        foreach ($this->axes() as $tag => $axis) {
            if (!\array_key_exists($tag, $variations)) {
                continue;
            }
            $value = \max($axis['min'], \min($axis['max'], (float) $variations[$tag]));
            if (\abs($value - $axis['default']) < 1e-6) {
                continue;
            }
            $normalized[$tag] = $value;
        }
        \ksort($normalized);
        if ($normalized === $this->variations) {
            return $this;
        }
        if ($normalized === []) {
            return $this->base ?? $this;
        }

        return new self($this->family, $normalized, $this->base ?? $this);
    }
}
