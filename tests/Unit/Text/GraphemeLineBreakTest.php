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
 * 断行的字素边界判据。
 *
 * ★ 用假 shaper 直接给字形序列，不赌本机字体：整形把「基字 + mark」摊成两个
 *   同 cluster 字形（ZWJ emoji 同理），断行不许在它们之间下刀。判的是 TextLayout
 *   的断点逻辑，不是 HarfBuzz 的输出。
 */
final class GraphemeLineBreakTest extends TestCase
{
    private const float SIZE = 20.0;

    /** 一个字素两字形：基字宽 20，mark 宽 `$markAdvance`、共享 cluster 区间 [0,4) */
    private function paragraphWithGrapheme(
        string $text,
        float $maxWidth,
        bool $ellipsize = false,
        float $markAdvance = 0.0,
    ): Paragraph {
        $style = TextStyle::of(self::SIZE);
        if ($ellipsize) {
            $style = $style->withMaxLines(1)->withEllipsize(true);
        }
        $layout = new TextLayout(new ClusterShaper($markAdvance));
        return $layout->layout($text, $style, $maxWidth, $this->collection());
    }

    private function collection(): FontCollection
    {
        $manager = new DeterministicFontManager();
        $manager->registerFace(new PlainFace());
        return $manager->collection();
    }

    public function testCombiningGraphemeIsNotSplitAcrossLines(): void
    {
        // 一个字素「中 + 组合重音」；基字单字就超宽 ⇒ 旧实现会把 mark 甩到第二行。
        $p = $this->paragraphWithGrapheme(ClusterShaper::CLUSTER, 19.0);

        self::assertSame(1, $p->lineCount(), '一个字素不许被劈成两行');
        $line = $p->lines[0];
        self::assertCount(2, $line->runs[0]->glyphs, '基字与 mark 必须留在同一行');
    }

    public function testTwoGraphemesStillBreakBetweenClusters(): void
    {
        // 两个独立字素：中间 cluster 首尾相接 ⇒ 仍可断。
        $p = $this->paragraphWithGrapheme(ClusterShaper::CLUSTER . ClusterShaper::CLUSTER, 39.0);

        self::assertSame(2, $p->lineCount(), '不同字素照常断行');
    }

    public function testEllipsizeDropsWholeGraphemeNotJustBase(): void
    {
        // 两个字素折成两行后 maxLines=1 触发省略号：末行回退时不能只退基字、留下 mark。
        // ★ 宽度 39 = 一个字素 20 + 第二个基字 19 的边界；首行放一个字素，第二个溢出成第二行。
        $text = ClusterShaper::CLUSTER . ClusterShaper::CLUSTER;
        $p = $this->paragraphWithGrapheme($text, 39.0, true);

        self::assertSame(1, $p->lineCount(), 'maxLines=1 只留一行');
        $glyphIds = [];
        foreach ($p->lines[0]->runs as $run) {
            foreach ($run->glyphs as $glyph) {
                $glyphIds[] = $glyph->glyphId;
            }
        }
        // budget = 39 - 省略号宽 20 = 19，放不下 20 宽的字素 ⇒ 整组退掉。
        // ★ 判据：基字与 mark 要么同留、要么同退。旧实现逐字形退，会先退基字
        //   （gid=1）而把 mark（gid=2）留在行尾 —— 那才是要抓的 bug。
        self::assertSame(count(array_keys($glyphIds, 1)), count(array_keys($glyphIds, 2)),
            '基字与 mark 必须同进同退，不许只留一个');
        self::assertSame(0, count(array_keys($glyphIds, 1)), '放不下时整字素退掉');
    }

    public function testEllipsizeNeverLeavesOrphanBaseWhenMarkFits(): void
    {
        // mark 有 6 宽：整字素 26。budget = 42 - 省略号 20 = 22，介于基字 20 与整字素 26 之间。
        // ★ 逐字形退会先退 mark(6) ⇒ width=20 ≤ 22 停下，留下孤立基字 —— 这条抓的就是它。
        $text = ClusterShaper::CLUSTER . ClusterShaper::CLUSTER;
        $p = $this->paragraphWithGrapheme($text, 42.0, true, 6.0);

        $glyphIds = [];
        foreach ($p->lines[0]->runs as $run) {
            foreach ($run->glyphs as $glyph) {
                $glyphIds[] = $glyph->glyphId;
            }
        }
        self::assertSame(count(array_keys($glyphIds, 1)), count(array_keys($glyphIds, 2)),
            '基字与 mark 同进同退：不许退掉 mark 后留下孤立基字');
        self::assertSame(0, count(array_keys($glyphIds, 1)), 'budget 放不下整字素 ⇒ 整组退掉');
    }
}

/** @internal 给每个字素固定两个字形：基字 + mark，同 cluster */
final class ClusterShaper implements TextShaper
{
    public const string CLUSTER = "\xE4\xB8\xAD\xCC\x81"; // 中 + U+0301，5 字节

    /** @param float $markAdvance 默认 0（真实 mark 多为 0）；非零用于构造省略号回退边界 */
    public function __construct(private readonly float $markAdvance = 0.0)
    {
    }

    public function shape(string $text, TextStyle $style, FontCollection $collection, ?\Drift\Text\BidiResult $bidi = null): array
    {
        $runs = [];
        $offset = 0;
        $len = strlen(self::CLUSTER);
        $n = intdiv(strlen($text), $len);
        for ($i = 0; $i < $n; ++$i) {
            $base = $offset;
            $end = $base + $len;
            $runs[] = new GlyphRun([
                new Glyph(0x4E2D, 1, $style->size, 0.0, 0.0, $base, $end),
                new Glyph(0x4E2D, 2, $this->markAdvance, 0.0, -8.0, $base, $end),
            ], new PlainFace(), $style, $style->size + $this->markAdvance, $base, $len);
            $offset = $end;
        }
        return $runs;
    }
}

/** @internal 只供字形归属用的占位面；断行不读它的字形数据 */
final class PlainFace implements FontFace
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
