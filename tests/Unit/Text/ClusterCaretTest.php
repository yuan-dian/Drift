<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\DeterministicFontManager;
use Drift\Text\FontCollection;
use Drift\Text\FontFace;
use Drift\Text\FontMetrics;
use Drift\Text\FontSlant;
use Drift\Text\FontWidth;
use Drift\Text\FontWeight;
use Drift\Text\Glyph;
use Drift\Text\GlyphBitmap;
use Drift\Text\GlyphRun;
use Drift\Text\Paragraph;
use Drift\Text\TextLayout;
use Drift\Text\TextShaper;
use Drift\Text\TextStyle;
use PHPUnit\Framework\TestCase;

/**
 * cluster 区间内的 caret / 命中细分判据。
 *
 * ★ 用可控字形序列，不赌字体：ligature 把多字节合成一个字形，光标必须落得进
 *   区间内部，点击也要命得中。判的是 Paragraph 的字节↔x 映射，不是 HarfBuzz。
 * ★ `caretX()` 与 `indexAt()` 必须严格互逆 —— 一个进不去、一个命不中，就是
 *   "点中间放不下光标 / 光标画在错位置"的静默 bug。
 */
final class ClusterCaretTest extends TestCase
{
    public const float SIZE = 20.0;

    private function paragraph(TextShaper $shaper, string $text): Paragraph
    {
        $manager = new DeterministicFontManager();
        $manager->registerFace(new CaretFace());
        return (new TextLayout($shaper))->layout($text, TextStyle::of(self::SIZE), 1000.0, $manager->collection());
    }

    public function testLigatureBytesHaveDistinctCaretPositions(): void
    {
        $p = $this->paragraph(new LigatureShaper(), 'fia');

        self::assertSame(0.0, $p->caretX(0));
        self::assertEqualsWithDelta(self::SIZE / 2.0, $p->caretX(1), 0.001,
            'ligature 内第二字节的插入点在字形中间，不与首字节重合');
        self::assertSame(self::SIZE, $p->caretX(2), 'ligature 末字节落在字形右缘');
        self::assertSame(self::SIZE * 1.5, $p->caretX(3));
    }

    public function testHitInsideLigatureResolvesToInnerByte(): void
    {
        $p = $this->paragraph(new LigatureShaper(), 'fia');

        self::assertSame(0, $p->indexAt(self::SIZE * 0.4, 5.0), 'ligature 前半归首字节');
        self::assertSame(1, $p->indexAt(self::SIZE * 0.6, 5.0), 'ligature 后半归区间内第二字节');
        self::assertSame(2, $p->indexAt(self::SIZE * 1.2, 5.0));
    }

    public function testCaretAndHitAreStrictInverses(): void
    {
        $p = $this->paragraph(new LigatureShaper(), 'fia');

        foreach ([0, 1, 2, 3] as $offset) {
            $x = $p->caretX($offset);
            self::assertSame($offset, $p->indexAt($x, 5.0), "offset {$offset} 经 caretX→indexAt 往返应回原值");
        }
    }

    public function testSingleByteGlyphsKeepLeftAlignedCaret(): void
    {
        // 每个字形 cluster 长 1 ⇒ 插值退化为 0，插入点仍吸附字形左缘（旧行为）。
        $p = $this->paragraph(new SingleByteShaper(), 'abcd');

        self::assertSame(0.0, $p->caretX(0));
        self::assertSame(self::SIZE, $p->caretX(1));
        self::assertSame(self::SIZE * 2, $p->caretX(2));
    }

    public function testHitTestIndexSnapsToNearestBoundary(): void
    {
        $p = $this->paragraph(new SingleByteShaper(), 'abcd');

        self::assertSame(0, $p->hitTestIndexAt(self::SIZE * 0.4, 5.0), '左半吸到簇首');
        self::assertSame(1, $p->hitTestIndexAt(self::SIZE * 0.6, 5.0), '右半吸到簇尾');
        self::assertSame(1, $p->hitTestIndexAt(self::SIZE, 5.0), '边界归下一簇首');

        $ligature = $this->paragraph(new LigatureShaper(), 'fia');
        self::assertSame(0, $ligature->hitTestIndexAt(self::SIZE * 0.4, 5.0));
        self::assertSame(2, $ligature->hitTestIndexAt(self::SIZE * 0.6, 5.0), 'ligature 右半落整簇之后，不进簇内字节');
    }

    public function testZeroAdvanceMarkDoesNotDivideByZero(): void
    {
        // mark 字形 advance=0：caret 落在簇内任一字节都吸附簇首，命中也不崩。
        $p = $this->paragraph(new MarkShaper(), "e\xCC\x81"); // e + U+0301，3 字节一簇

        // 基字形 advance>0，簇内 3 字节按比例插值；mark 字形 advance=0 不产生 NaN/Inf。
        $x0 = $p->caretX(0);
        $x1 = $p->caretX(1);
        $x2 = $p->caretX(2);
        self::assertSame(0.0, $x0);
        self::assertLessThan($x2, $x1, '簇内字节按 advance 单调插值');
        self::assertTrue(is_finite($x1) && is_finite($x2), '零宽 mark 不得算出 NaN/Inf');
        self::assertSame(0, $p->indexAt(0.0, 5.0));
        self::assertSame(2, $p->indexAt($x2, 5.0), '簇内第二字节位置往返命中回该字节');
        self::assertSame(3, $p->indexAt(self::SIZE, 5.0), '点簇右缘越过零宽 mark ⇒ 文本末尾');
    }
}

/** @internal ligature：首字形覆盖 cluster [0,2)，第二字形 [2,3) */
final class LigatureShaper implements TextShaper
{
    public function shape(string $text, TextStyle $style, FontCollection $collection, ?\Drift\Text\BidiResult $bidi = null): array
    {
        $face = new CaretFace();
        return [new GlyphRun([
            new Glyph(0x66, 1, ClusterCaretTest::SIZE, 0.0, 0.0, 0, 2),
            new Glyph(0x61, 2, ClusterCaretTest::SIZE / 2, 0.0, 0.0, 2, 3),
        ], $face, $style, ClusterCaretTest::SIZE * 1.5, 0, 3)];
    }
}

/** @internal 逐字节字形：cluster 长 1 */
final class SingleByteShaper implements TextShaper
{
    public function shape(string $text, TextStyle $style, FontCollection $collection, ?\Drift\Text\BidiResult $bidi = null): array
    {
        $face = new CaretFace();
        $glyphs = [];
        for ($i = 0; $i < strlen($text); ++$i) {
            $glyphs[] = new Glyph(ord($text[$i]), $i + 1, ClusterCaretTest::SIZE, 0.0, 0.0, $i, $i + 1);
        }
        return [new GlyphRun($glyphs, $face, $style, ClusterCaretTest::SIZE * strlen($text), 0, strlen($text))];
    }
}

/** @internal 一个字素两字形，mark 零宽，同 cluster [0,3) */
final class MarkShaper implements TextShaper
{
    public function shape(string $text, TextStyle $style, FontCollection $collection, ?\Drift\Text\BidiResult $bidi = null): array
    {
        $face = new CaretFace();
        return [new GlyphRun([
            new Glyph(0x65, 1, ClusterCaretTest::SIZE, 0.0, 0.0, 0, 3),
            new Glyph(0x301, 2, 0.0, 0.0, -8.0, 0, 3),
        ], $face, $style, ClusterCaretTest::SIZE, 0, 3)];
    }
}

/** @internal 只供字形归属的占位面 */
final class CaretFace implements FontFace
{
    public function familyName(): string { return 'sans'; }
    public function weight(): FontWeight { return FontWeight::Regular; }
    public function slant(): FontSlant { return FontSlant::Normal; }
    public function width(): FontWidth { return FontWidth::Normal; }
    public function metrics(): FontMetrics { return FontMetrics::fromUnits(800, 200, 0, 1000); }
    public function unitsPerEm(): int { return 1000; }
    public function hasGlyph(int $codepoint): bool { return true; }
    public function fontKey(): string { return 'bitmap:test'; }
    public function glyphId(int $codepoint): int { return 0; }
    public function glyphAdvance(int $codepoint): float { return 1.0; }
    public function rasterizeGlyph(int $glyphId, float $pixelSize): ?GlyphBitmap { return null; }
}
