<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicShaper;
use Drift\Text\FontFace;
use Drift\Text\FontMetrics;
use Drift\Text\FontSlant;
use Drift\Text\FontWidth;
use Drift\Text\FontWeight;
use Drift\Text\GlyphBitmap;
use Drift\Text\ShapedGlyph;
use Drift\Text\ShapeRequest;
use Drift\Text\TextShapingPort;
use Drift\Text\TextStyle;
use PHPUnit\Framework\TestCase;

/**
 * 回退单位从码位上移到字素的判据。
 *
 * ★ 用可控的覆盖集合造「基字与 mark 分属不同面」：真机字体清单随系统变化，
 *   判据不能赌某台机器上恰好缺 U+0301。判的是塑形器的回退决策，不是 cmap。
 */
final class GraphemeFallbackTest extends TestCase
{
    private const int BASE = 0x65;   // e
    private const int MARK = 0x301;  // 组合重音
    private const string CLUSTER = "e\xCC\x81";

    /** @return list<FontFace> */
    private function collectionFrom(FontFace ...$faces): \Drift\Text\FontCollection
    {
        $manager = new DeterministicFontManager();
        foreach ($faces as $face) {
            $manager->registerFace($face);
        }
        return $manager->collection();
    }

    public function testFaceCoveringWholeGraphemeWinsOverBaseOnlyFace(): void
    {
        $baseOnly = new CoverageFace('ttf:base', [self::BASE => 10]);
        $full = new CoverageFace('ttf:full', [self::BASE => 20, self::MARK => 21]);
        $port = new RecordingPort([
            new ShapedGlyph(20, 0, 500),
            new ShapedGlyph(21, 0, 0, 30, 0),
        ]);

        $runs = (new DeterministicShaper($port))->shape(
            self::CLUSTER,
            TextStyle::of(20.0),
            $this->collectionFrom($baseOnly, $full),
        );

        self::assertCount(1, $runs, '整字素不分叉成两个 run');
        self::assertSame('ttf:full', $runs[0]->face->fontKey(), '选覆盖整字素的面，而非只覆盖基字的链首');
        self::assertSame([['ttf:full', self::CLUSTER, 0, 3, 'Latn']], $port->calls, '整字素一次整形');
        self::assertCount(2, $runs[0]->glyphs);
        self::assertSame([0, 0], [$runs[0]->glyphs[0]->cluster, $runs[0]->glyphs[1]->cluster], 'mark 与基字同 cluster');
        self::assertSame(3, $runs[0]->glyphs[1]->clusterEnd());
    }

    public function testFirstWholeClusterFaceWinsEvenWhenLaterOneAlsoCovers(): void
    {
        $first = new CoverageFace('ttf:first', [self::BASE => 10, self::MARK => 11]);
        $second = new CoverageFace('ttf:second', [self::BASE => 20, self::MARK => 21]);

        $runs = (new DeterministicShaper())->shape(
            self::CLUSTER,
            TextStyle::of(20.0),
            $this->collectionFrom($first, $second),
        );

        self::assertCount(1, $runs);
        self::assertSame('ttf:first', $runs[0]->face->fontKey(), '两个面都覆盖整字素时取链首');
    }

    public function testNoWholeClusterFaceFallsBackToBaseFaceInOneRun(): void
    {
        $base = new CoverageFace('ttf:base', [self::BASE => 10]);
        $markOnly = new CoverageFace('ttf:mark', [self::MARK => 21]);

        $runs = (new DeterministicShaper())->shape(
            self::CLUSTER,
            TextStyle::of(20.0),
            $this->collectionFrom($base, $markOnly),
        );

        self::assertCount(1, $runs, '没有面覆盖整字素时也不把 mark 拆成独立 run');
        self::assertSame('ttf:base', $runs[0]->face->fontKey(), '退回覆盖基字的面');
    }

    public function testSingleCodepointKeepsOriginalFaceSelectionAndRunSplit(): void
    {
        $latin = new CoverageFace('ttf:latin', [0x41 => 1, self::BASE => 2]);
        $cjk = new CoverageFace('ttf:cjk', [0x4E2D => 3]);
        $later = new CoverageFace('ttf:later', [self::BASE => 9]);

        $collection = $this->collectionFrom($latin, $cjk, $later);
        $shaper = new DeterministicShaper();

        $first = $shaper->shape('e', TextStyle::of(20.0), $collection);
        self::assertSame('ttf:latin', $first[0]->face->fontKey(), '单码位仍取链首覆盖面，不被后续面抢走');

        $mixed = $shaper->shape('A中', TextStyle::of(20.0), $collection);
        self::assertCount(2, $mixed, '单码位字素维持原有 run 切分');
        self::assertSame(['ttf:latin', 'ttf:cjk'], [$mixed[0]->face->fontKey(), $mixed[1]->face->fontKey()]);
    }

    public function testWholeClusterFaceFromPortFeedsOneShapeCallAcrossNeighbours(): void
    {
        $baseOnly = new CoverageFace('ttf:base', [self::BASE => 10, 0x41 => 11]);
        $full = new CoverageFace('ttf:full', [self::BASE => 20, self::MARK => 21]);
        $port = new RecordingPort([
            new ShapedGlyph(20, 0, 500),
            new ShapedGlyph(21, 0, 0, 30, 0),
        ]);

        // A + 组合字素：A 用 base 面，字素整体切到 full 面 ⇒ 两次整形，第二次覆盖整字素。
        $runs = (new DeterministicShaper($port))->shape(
            'A' . self::CLUSTER,
            TextStyle::of(20.0),
            $this->collectionFrom($baseOnly, $full),
        );

        self::assertCount(2, $runs);
        self::assertSame('ttf:base', $runs[0]->face->fontKey());
        self::assertSame('ttf:full', $runs[1]->face->fontKey());
        self::assertSame([1, 3], [$runs[1]->textStart, $runs[1]->textLength], '第二个 run 覆盖整个字素');
        self::assertSame([
            ['ttf:base', 'A' . self::CLUSTER, 0, 1, 'Latn'],
            ['ttf:full', 'A' . self::CLUSTER, 1, 3, 'Latn'],
        ], $port->calls, '相邻 run 各自整形，mark 不与基字分开');
    }
}

/** @internal 可控覆盖面的测试替身；实现 FontFace 全部读口 */
final class CoverageFace implements FontFace
{
    /** @param array<int, int> $glyphs 码位 → 非零字形号 */
    public function __construct(
        private readonly string $key,
        private readonly array $glyphs,
    ) {
    }

    public function familyName(): string { return 'sans'; }
    public function weight(): FontWeight { return FontWeight::Regular; }
    public function slant(): FontSlant { return FontSlant::Normal; }
    public function width(): FontWidth { return FontWidth::Normal; }
    public function metrics(): FontMetrics { return FontMetrics::fromUnits(800, 200, 0, 1000); }
    public function unitsPerEm(): int { return 1000; }
    public function hasGlyph(int $codepoint): bool { return ($this->glyphs[$codepoint] ?? 0) !== 0; }
    public function fontKey(): string { return $this->key; }
    public function glyphId(int $codepoint): int { return $this->glyphs[$codepoint] ?? 0; }
    public function glyphAdvance(int $codepoint): float { return 0.5; }
    public function rasterizeGlyph(int $glyphId, float $pixelSize): ?GlyphBitmap { return null; }
}

/** @internal 记录端口调用，返回预设字形序列 */
final class RecordingPort implements TextShapingPort
{
    /** @var list<array{string, string, int, int, string|null}> */
    public array $calls = [];

    /** @param list<ShapedGlyph> $result */
    public function __construct(private readonly array $result)
    {
    }

    public function shape(ShapeRequest $request): array
    {
        $this->calls[] = [$request->fontKey, $request->text, $request->start, $request->length, $request->script];
        // 预设 cluster 是相对 run 起点的；按 start 平移，否则第二个 run 会被判越界。
        $shifted = [];
        foreach ($this->result as $g) {
            $shifted[] = new ShapedGlyph($g->glyphId, $request->start + $g->cluster, $g->advance, $g->offsetX, $g->offsetY);
        }
        return $shifted;
    }
}
