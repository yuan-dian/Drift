<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Scale;
use Drift\Rendering\Color;
use Drift\Rendering\Paint;
use Drift\Rendering\SkiaCanvas;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Text\Paragraph;
use Drift\Text\TextStyle;

/**
 * `Paragraph::$packed` 预打包判据。
 *
 * ★ 判据分两块：① 结构（20 字节/字、相对段落原点的逻辑坐标含行偏移与基线）；
 *   ② 与旧现打包路径**逐值等价**（fake 桥记录到的 `draw_glyph` 条目逐字段相同）。
 *   预打包公式错一像素时结构仍「看起来对」，只有等价判据能抓住。
 */
final class ParagraphPackedTest extends SmokeTestCase
{
    private function provider(): DeterministicMetricsProvider
    {
        return new DeterministicMetricsProvider(
            DeterministicFontManager::standard()->collection(),
            new DeterministicShaper(),
        );
    }

    public function testPackedStructureMatchesLines(): void
    {
        $p = $this->provider()->layout('AB', TextStyle::of(16.0), 200.0);

        check(
            'Packed · 每个 line 都有对应的 run 打包',
            \count($p->packedRuns()) === \count($p->lines)
                && \count($p->packedRuns()[0]) === \count($p->lines[0]->runs),
            'lines=' . \count($p->packedRuns()),
        );

        $run = $p->lines[0]->runs[0];
        $data = $p->packedRuns()[0][0];
        check(
            'Packed · 每字 20 字节（l + d + d）',
            \strlen($data) === \count($run->glyphs) * 20,
            'len=' . \strlen($data) . ' glyphs=' . \count($run->glyphs),
        );

        $g0 = $run->glyphs[0];
        $rec = \unpack('lgid/dx/dy', $data);
        check(
            'Packed · 首字字形号一致',
            (int) $rec['gid'] === $g0->glyphId,
            'gid=' . (string) $rec['gid'],
        );
        $expectX = (float) $p->lines[0]->offsetX + (float) $g0->offsetX;
        $expectY = (float) $p->lines[0]->baseline + (float) $g0->offsetY;
        check(
            'Packed · 相对坐标含行对齐偏移与基线',
            \abs((float) $rec['x'] - $expectX) < 1e-9 && \abs((float) $rec['y'] - $expectY) < 1e-9,
            'x=' . (string) $rec['x'] . ' y=' . (string) $rec['y'],
        );
    }

    public function testPackedPathMatchesDirectPack(): void
    {
        // 多 run（拉丁 + CJK 回退）：同行 run 之间笔位必须连续，每 run 重置会被等价判据抓住
        $p = $this->provider()->layout('A中B', TextStyle::of(16.0), 200.0);
        check(
            'Packed · 夹具确实是多 run 行',
            \count($p->lines[0]->runs) >= 2,
            'runs=' . \count($p->lines[0]->runs),
        );
        $canvas = new SkiaCanvas(200, 100, Color::white(), Scale::of(1.25));
        $paint = Paint::fill(Color::black());

        $GLOBALS['DRIFT_SMOKE_SKIA_CALLS'] = [];
        $canvas->drawParagraph($p, $paint, 10.0, 20.0);
        $fast = skiaGlyphCalls();

        // 伪造不匹配的 packed ⇒ 走现打包回退路径（与旧实现同一条）
        $fallback = new Paragraph(
            $p->text,
            $p->lines,
            $p->width,
            $p->height,
            $p->style,
            $p->maxWidth,
            [[\str_repeat('x', 12)]],
        );
        $GLOBALS['DRIFT_SMOKE_SKIA_CALLS'] = [];
        $canvas->drawParagraph($fallback, $paint, 10.0, 20.0);
        $slow = skiaGlyphCalls();

        check(
            'Packed · 预打包路径与现打包路径的桥记录逐字段一致',
            $fast !== [] && $fast === $slow,
            'fast=' . \count($fast) . ' slow=' . \count($slow),
        );
    }
}
