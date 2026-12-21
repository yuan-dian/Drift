<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\TtfFace;
use PHPUnit\Framework\TestCase;

/**
 * COLR v0 / CPAL 图层解析与 glyf 轮廓（简单 + 复合 + 二次曲线保留）。
 *
 * 夹具是手搓的最小字体：gid 1 是两层的基字形（三角形 + 前景色方块），
 * gid 4 是引用 gid 2 并平移的复合基字形，gid 6 是二次曲线轮廓。
 */
final class TtfFaceColorTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    private static int $seq = 0;

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (\is_file($path)) {
                \unlink($path);
            }
        }
        $this->paths = [];
        parent::tearDown();
    }

    public function testColrLayersContoursAndCompositeOffsets(): void
    {
        $path = \sys_get_temp_dir() . '/drift-color-' . \getmypid() . '-' . (++self::$seq) . '.ttf';
        \file_put_contents($path, self::colorFont());
        $this->paths[] = $path;

        $face = TtfFace::fromFile($path);
        self::assertNotNull($face);
        self::assertSame('colr', $face->colorFormat());
        self::assertSame('Test Color', $face->familyName());

        $layers = $face->colorGlyphLayers(1);
        self::assertNotNull($layers);
        self::assertCount(2, $layers);
        self::assertSame(0xFFFF0000, $layers[0]['argb'], '调色板 1 = 红（CPAL 记录是 BGRA）');
        self::assertCount(1, $layers[0]['contours']);
        self::assertSame(
            [[0.0, 0.0, true], [0.2, 0.0, true], [0.1, 0.2, true]],
            $layers[0]['contours'][0],
            '字体单位 ÷ upem = em，保留 on-curve 标记',
        );
        self::assertSame(-1, $layers[1]['argb'], '0xFFFF 调色板下标 = 文字前景色');
        self::assertCount(4, $layers[1]['contours'][0]);

        $composite = $face->colorGlyphLayers(4);
        self::assertNotNull($composite);
        self::assertSame(0xFF000000, $composite[0]['argb']);
        self::assertEqualsWithDelta(
            [[0.1, 0.0, true], [0.3, 0.0, true], [0.2, 0.2, true]],
            $composite[0]['contours'][0],
            1e-9,
            '复合字形平移 (100, 0) 字体单位',
        );

        $curved = $face->colorGlyphLayers(6);
        self::assertNotNull($curved);
        $contour = $curved[0]['contours'][0];
        self::assertCount(3, $contour, '二次曲线保留控制点，不在字体层扁平化');
        self::assertFalse($contour[1][2], '中间点是 off-curve 控制点');
        self::assertEqualsWithDelta([0.1, 0.2], [$contour[1][0], $contour[1][1]], 1e-9, '控制点 (100, 200) 字体单位');

        self::assertNull($face->colorGlyphLayers(0), '空字形不是彩色基字形');
        self::assertNull($face->colorGlyphLayers(2), '图层字形本身不是基字形');
        self::assertNull($face->colorGlyphLayers(3));
    }

    public function testNonColorFontReportsNullFormat(): void
    {
        $noto = \dirname(__DIR__, 3) . '/cpp/fonts/NotoSansSC-Regular.ttf';
        $face = TtfFace::fromFile($noto, [], 'sans');
        self::assertNotNull($face);
        self::assertNull($face->colorFormat());
        self::assertNull($face->colorGlyphLayers($face->glyphId(0x41)));
    }

    private static function colorFont(): string
    {
        $upem = 1000;
        $head = \pack('N', 0x00010000) . \pack('N', 0x00010000) . \pack('N', 0) . \pack('N', 0x5F0F3CF5)
            . \pack('n', 0) . \pack('n', $upem)
            . \str_repeat("\0", 16)
            . \pack('n', 0) . \pack('n', 0) . \pack('n', $upem) . \pack('n', $upem)
            . \pack('n', 0) . \pack('n', 8) . \pack('n', 2) . \pack('n', 0) . \pack('n', 0);
        $numGlyphs = 7;
        $hhea = \pack('N', 0x00010000) . \pack('n', 880) . \pack('n', (-120) & 0xFFFF) . \pack('n', 0)
            . \pack('n', 900) . \pack('n', 0) . \pack('n', 0) . \pack('n', 900)
            . \pack('n', 1) . \pack('n', 0) . \pack('n', 0) . \str_repeat("\0", 8)
            . \pack('n', 0) . \pack('n', $numGlyphs);
        $advances = [500, 1000, 500, 500, 500, 500, 500];
        $hmtx = '';
        foreach ($advances as $advance) {
            $hmtx .= \pack('n', $advance) . \pack('n', 0);
        }
        $os2 = \str_repeat("\0", 96);
        $os2 = \substr_replace($os2, \pack('n', 400), 4, 2);
        $os2 = \substr_replace($os2, \pack('n', 5), 6, 2);
        $os2 = \substr_replace($os2, \pack('n', 880) . \pack('n', (-120) & 0xFFFF) . \pack('n', 0), 68, 6);
        $cmap = \pack('n', 0) . \pack('n', 1) . \pack('n', 3) . \pack('n', 10) . \pack('N', 12)
            . \pack('n', 12) . \pack('n', 0) . \pack('N', 28) . \pack('N', 0) . \pack('N', 1)
            . \pack('N', 0x41) . \pack('N', 0x41) . \pack('N', 1);
        $maxp = \pack('N', 0x00005000) . \pack('n', $numGlyphs) . \str_repeat("\0", 24);

        // glyf：0/1/4 空，2 三角形，3 方块，5 复合（2 平移），6 二次曲线
        $empty = '';
        $triangle = self::simpleGlyph(
            1,
            [[0, 0, true], [200, 0, true], [100, 200, true]],
        );
        $square = self::simpleGlyph(
            1,
            [[0, 0, true], [100, 0, true], [100, 100, true], [0, 100, true]],
        );
        $composite = \pack('n', 0xFFFF) . \pack('n', 0) . \pack('n', 0) . \pack('n', 300) . \pack('n', 200)
            . \pack('n', 0x0003) . \pack('n', 2) . \pack('n', 100) . \pack('n', 0);
        $curve = self::simpleGlyph(
            1,
            [[0, 0, true], [100, 200, false], [200, 0, true]],
        );
        $glyphData = [$empty, $empty, $triangle, $square, $empty, $composite, $curve];
        $glyf = '';
        $loca = [];
        foreach ($glyphData as $data) {
            $loca[] = \strlen($glyf) / 2;
            $glyf .= $data;
            if (\strlen($glyf) % 4 !== 0) {
                $glyf .= \str_repeat("\0", 4 - \strlen($glyf) % 4);
            }
        }
        $loca[] = \strlen($glyf) / 2;
        $locaTable = '';
        foreach ($loca as $offset) {
            $locaTable .= \pack('n', $offset);
        }

        $colr = \pack('n', 0) . \pack('n', 3) . \pack('N', 14) . \pack('N', 32) . \pack('n', 4)
            . \pack('n', 1) . \pack('n', 0) . \pack('n', 2)
            . \pack('n', 4) . \pack('n', 2) . \pack('n', 1)
            . \pack('n', 6) . \pack('n', 3) . \pack('n', 1)
            . \pack('n', 2) . \pack('n', 1)
            . \pack('n', 3) . \pack('n', 0xFFFF)
            . \pack('n', 5) . \pack('n', 0)
            . \pack('n', 6) . \pack('n', 1);
        $cpal = \pack('n', 0) . \pack('n', 2) . \pack('n', 1) . \pack('n', 2) . \pack('N', 16)
            . \pack('n', 0) . "\0\0"
            . "\x00\x00\x00\xFF"
            . "\x00\x00\xFF\xFF";

        $tables = [
            'head' => $head,
            'hhea' => $hhea,
            'hmtx' => $hmtx,
            'OS/2' => $os2,
            'cmap' => $cmap,
            'name' => self::nameTable('Test Color'),
            'maxp' => $maxp,
            'loca' => $locaTable,
            'glyf' => $glyf,
            'COLR' => $colr,
            'CPAL' => $cpal,
        ];

        $count = \count($tables);
        $header = \pack('N', 0x00010000) . \pack('n', $count) . \pack('n', 64) . \pack('n', 2) . \pack('n', 0);
        $records = '';
        $body = '';
        $offset = 12 + 16 * $count;
        foreach ($tables as $tag => $data) {
            $records .= $tag . \pack('N', 0) . \pack('N', $offset) . \pack('N', \strlen($data));
            $pad = (4 - \strlen($data) % 4) % 4;
            $body .= $data . \str_repeat("\0", $pad);
            $offset += \strlen($data) + $pad;
        }

        return $header . $records . $body;
    }

    /**
     * @param list<array{int, int, bool}> $points 字体单位，y 向上
     */
    private static function simpleGlyph(int $contours, array $points): string
    {
        $xs = \array_column($points, 0);
        $ys = \array_column($points, 1);
        $out = \pack('n', $contours)
            . \pack('n', \min($xs) & 0xFFFF) . \pack('n', \min($ys) & 0xFFFF)
            . \pack('n', \max($xs) & 0xFFFF) . \pack('n', \max($ys) & 0xFFFF)
            . \pack('n', \count($points) - 1)
            . \pack('n', 0);
        $flags = '';
        $dx = '';
        $dy = '';
        $prevX = 0;
        $prevY = 0;
        foreach ($points as [$x, $y, $onCurve]) {
            $flags .= \chr($onCurve ? 0x01 : 0x00);
            $dx .= \pack('n', ($x - $prevX) & 0xFFFF);
            $dy .= \pack('n', ($y - $prevY) & 0xFFFF);
            $prevX = $x;
            $prevY = $y;
        }

        return $out . $flags . $dx . $dy;
    }

    private static function nameTable(string $family): string
    {
        $utf16 = '';
        for ($i = 0, $n = \strlen($family); $i < $n; $i++) {
            $utf16 .= "\0" . $family[$i];
        }

        return \pack('n', 0) . \pack('n', 1) . \pack('n', 18)
            . \pack('n', 3) . \pack('n', 1) . \pack('n', 0x0409) . \pack('n', 1)
            . \pack('n', \strlen($utf16)) . \pack('n', 0)
            . $utf16;
    }
}
