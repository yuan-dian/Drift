<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Scale;
use Drift\Rendering\Color;
use Drift\Rendering\Paint;
use Drift\Rendering\RasterCanvas;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Text\TextStyle;

/**
 * 文本绘制的跨 DPR 判据。
 *
 * ★ 排版层 DPR 无关由 `TextLayout` 签名保证（没有 Scale），那是恒真、不判；
 *   这里判的是**绘制侧**：`RasterCanvas::blendBitmap()` 把逻辑笔位经
 *   `Scale::deviceX/deviceY` 换成设备像素。删掉它 dpr=1 全绿、只有 dpr≠1
 *   文字挤成一团 —— 静默 bug，golden（全 dpr=1）与单测都抓不到。
 * ★ 判据量墨迹外接跨度：dpr=2 应约等于 dpr=1 的 2 倍（round 量化容差）。
 *   用内置位图面，确定性、不赌字体。
 */
final class TextDprRasterTest extends SmokeTestCase
{
    private const string TEXT = 'AAAA';
    private const float SIZE = 20.0;

    /** @return array{0: int, 1: int} [墨迹外接跨度(px), 墨点数] */
    private function inkExtent(float $dpr): array
    {
        $width = (int) (300 * $dpr);
        $height = (int) (100 * $dpr);
        $metrics = new DeterministicMetricsProvider(
            DeterministicFontManager::standard()->collection(),
            new DeterministicShaper(),
        );
        $canvas = new RasterCanvas($width, $height, Color::white(), Scale::of($dpr));
        $canvas->drawParagraph(
            $metrics->layout(self::TEXT, TextStyle::of(self::SIZE), 1000.0),
            new Paint(color: Color::black()),
            0.0,
            20.0,
        );

        $rgba = $canvas->toRgba();
        $minX = $width;
        $maxX = -1;
        $ink = 0;
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ($rgba[($y * $width + $x) * 4] >= 200) {
                    continue;
                }
                $ink++;
                if ($x < $minX) {
                    $minX = $x;
                }
                if ($x > $maxX) {
                    $maxX = $x;
                }
            }
        }

        return [$maxX < 0 ? 0 : $maxX - $minX + 1, $ink];
    }

    public function testGlyphPenAdvanceScalesWithDpr(): void
    {
        [$span1, $ink1] = $this->inkExtent(1.0);
        [$span2, $ink2] = $this->inkExtent(2.0);

        check(
            '文本 · dpr=2 墨迹跨度 ≈ dpr=1 的 2 倍（deviceX 换算；漏乘则字挤在左半）',
            $span1 > 0 && $span2 > 0
                && $span2 >= $span1 * 1.7 && $span2 <= $span1 * 2.3,
            "dpr1 跨度={$span1} dpr2 跨度={$span2}",
        );
        check(
            '文本 · dpr=2 墨点增长（字形按设备像素放大，不留白、不重叠成一条）',
            $ink2 >= $ink1 * 2,
            "dpr1 墨点={$ink1} dpr2 墨点={$ink2}",
        );

        $this->flushChecks();
    }
}
