<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Geometry\Scale;
use Drift\Rendering\Color;
use Drift\Rendering\Paint;
use Drift\Rendering\RasterCache;
use Drift\Rendering\RasterCanvas;
use Drift\Text\ColorGlyphFace;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Text\FontMetrics;
use Drift\Text\FontSlant;
use Drift\Text\FontWeight;
use Drift\Text\FontWidth;
use Drift\Text\GlyphBitmap;
use Drift\Text\Paragraph;
use Drift\Text\TextStyle;
use PHPUnit\Framework\TestCase;

/**
 * 软光栅画 COLR 彩色字形：调色板色 / 前景色层 / 非 COLR 降级。
 *
 * 用可控图层替身，不赌本机 emoji 字体；真实字体（Segoe UI Emoji）的
 * COLR 解析由 `TtfFaceColorTest` 与真机探针覆盖。
 */
final class RasterCanvasColorGlyphTest extends TestCase
{
    private function paragraph(ColorTestFace $face): Paragraph
    {
        $manager = new DeterministicFontManager();
        $manager->registerFace($face);
        $metrics = new DeterministicMetricsProvider($manager->collection(), new DeterministicShaper());

        return $metrics->layout('A', TextStyle::of(20.0), INF);
    }

    public function testPaletteLayerIgnoresTextColorAndUsesCachedPath(): void
    {
        $face = new ColorTestFace([[
            'argb' => 0xFFFF0000,
            'contours' => [[[0.0, 0.0, true], [0.5, 0.0, true], [0.5, 0.5, true], [0.0, 0.5, true]]],
        ]]);
        $paragraph = $this->paragraph($face);
        $canvas = new RasterCanvas(40, 40, Color::white(), Scale::identity(), new RasterCache());
        $paint = Paint::fill(Color::fromRgb(0, 0, 255));

        $canvas->drawParagraph($paragraph, $paint, 0.0, 0.0);
        $pixel = $canvas->pixelAt(4, 12);
        self::assertSame([255, 0, 0, 255], [$pixel->r, $pixel->g, $pixel->b, $pixel->a], '调色板红，不被文字蓝色染');
        $white = $canvas->pixelAt(12, 12);
        self::assertSame([255, 255, 255, 255], [$white->r, $white->g, $white->b, $white->a]);
        self::assertSame(0, $face->rasterizeCalls, '彩色图层不走向量覆盖位图');

        $canvas->drawParagraph($paragraph, $paint, 0.0, 0.0);
        $again = $canvas->pixelAt(4, 12);
        self::assertSame([255, 0, 0, 255], [$again->r, $again->g, $again->b, $again->a], '重绘走路径缓存结果一致');
    }

    public function testForegroundLayerUsesTextColor(): void
    {
        $face = new ColorTestFace([[
            'argb' => -1,
            'contours' => [[[0.0, 0.0, true], [0.5, 0.0, true], [0.5, 0.5, true], [0.0, 0.5, true]]],
        ]]);
        $paragraph = $this->paragraph($face);
        $canvas = new RasterCanvas(40, 40, Color::white(), Scale::identity());
        $canvas->drawParagraph($paragraph, Paint::fill(Color::fromRgb(0, 0, 255)), 0.0, 0.0);

        $pixel = $canvas->pixelAt(4, 12);
        self::assertSame([0, 0, 255, 255], [$pixel->r, $pixel->g, $pixel->b, $pixel->a], '前景层用 Paint 颜色');
    }

    public function testQuadraticContourIsFilledThroughPathCurves(): void
    {
        $face = new ColorTestFace([[
            'argb' => 0xFFFF0000,
            'contours' => [[[0.0, 0.0, true], [0.5, 0.5, false], [1.0, 0.0, true]]],
        ]]);
        $paragraph = $this->paragraph($face);
        $canvas = new RasterCanvas(40, 40, Color::white(), Scale::identity());
        $canvas->drawParagraph($paragraph, Paint::fill(Color::black()), 0.0, 0.0);

        $inside = $canvas->pixelAt(10, 13);
        self::assertSame([255, 0, 0, 255], [$inside->r, $inside->g, $inside->b, $inside->a], '二次曲线弧下区域被填充');
        $above = $canvas->pixelAt(10, 8);
        self::assertSame([255, 255, 255, 255], [$above->r, $above->g, $above->b, $above->a], '弧顶之上不填');
    }

    public function testNonColrColorFaceFallsBackToCoverageBitmap(): void
    {
        $face = new ColorTestFace([], 'cbdt');
        $paragraph = $this->paragraph($face);
        $canvas = new RasterCanvas(40, 40, Color::white(), Scale::identity());
        $canvas->drawParagraph($paragraph, Paint::fill(Color::black()), 0.0, 0.0);

        self::assertSame(1, $face->rasterizeCalls, 'CBDT 等非 COLR 格式退回 rasterizeGlyph（无位图则空白）');
    }
}

/** @internal 可控彩色字形面替身 */
final class ColorTestFace implements ColorGlyphFace
{
    public int $rasterizeCalls = 0;

    /**
     * @param list<array{argb: int, contours: list<list<array{float, float, bool}>>}> $layers
     */
    public function __construct(
        private readonly array $layers,
        private readonly ?string $format = 'colr',
    ) {
    }

    public function familyName(): string { return 'sans'; }
    public function weight(): FontWeight { return FontWeight::Regular; }
    public function slant(): FontSlant { return FontSlant::Normal; }
    public function width(): FontWidth { return FontWidth::Normal; }
    public function metrics(): FontMetrics { return FontMetrics::fromUnits(800, 200, 0, 1000); }
    public function unitsPerEm(): int { return 1000; }
    public function hasGlyph(int $codepoint): bool { return $codepoint === 0x41; }
    public function fontKey(): string { return 'ttf:color-test'; }
    public function glyphId(int $codepoint): int { return $codepoint === 0x41 ? 1 : 0; }
    public function glyphAdvance(int $codepoint): float { return 1.0; }

    public function rasterizeGlyph(int $glyphId, float $pixelSize): ?GlyphBitmap
    {
        $this->rasterizeCalls++;

        return null;
    }

    public function colorFormat(): ?string
    {
        return $this->format;
    }

    public function colorGlyphLayers(int $glyphId): ?array
    {
        return $this->format === 'colr' && $glyphId === 1 && $this->layers !== [] ? $this->layers : null;
    }
}
