<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\FontSlant;
use Drift\Text\FontWeight;
use Drift\Text\FontWidth;
use Drift\Text\TtfFace;
use PHPUnit\Framework\TestCase;

/**
 * TTC 集合、OS/2 字宽、fvar 轴坐标与 `fontKey` 身份。
 *
 * 夹具是手搓的最小字体（format 12 cmap / OS2 / name / fvar），期望值按
 * OpenType 规范手算写死，不赌本机系统字体。
 */
final class TtfFaceTtcTest extends TestCase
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

    private function write(string $suffix, string $bytes): string
    {
        $path = \sys_get_temp_dir() . '/drift-face-' . \getmypid() . '-' . (++self::$seq) . '-' . $suffix;
        \file_put_contents($path, $bytes);
        $this->paths[] = $path;

        return $path;
    }

    public function testTtcFaceIndexWidthAndFontKey(): void
    {
        $regular = self::tables('Test Sans', 400, 5, 500);
        $bold = self::tables('Test Sans', 700, 3, 700, [], true);
        $path = $this->write('collection.ttc', self::ttc([$regular, $bold]));

        self::assertSame(2, TtfFace::faceCount($path));

        $face0 = TtfFace::fromFile($path, [], null, 0);
        $face1 = TtfFace::fromFile($path, [], null, 1);
        self::assertNotNull($face0);
        self::assertNotNull($face1);

        self::assertSame('Test Sans', $face0->familyName(), 'family 缺省读 name 表');
        self::assertSame(FontWeight::Regular, $face0->weight());
        self::assertSame(FontWidth::Normal, $face0->width());
        self::assertSame(FontSlant::Normal, $face0->slant());
        self::assertSame('ttf:0::' . $path, $face0->fontKey());

        self::assertSame(FontWeight::Bold, $face1->weight());
        self::assertSame(FontWidth::Condensed, $face1->width(), 'OS/2 usWidthClass=3 ⇒ Condensed');
        self::assertSame(FontSlant::Italic, $face1->slant());
        self::assertSame('ttf:1::' . $path, $face1->fontKey(), 'fontKey 带集合下标');

        self::assertSame(0.5, $face0->glyphAdvance(0x41));
        self::assertSame(0.7, $face1->glyphAdvance(0x41), '两个 face 的 hmtx 互不串台');
        self::assertSame(0.7, $face1->glyphAdvance(0x41), 'cmap 反查路径同样按集合 face 定位');

        self::assertNull(TtfFace::fromFile($path, [], null, 2), '集合下标越界 ⇒ null');
        self::assertSame('sans', TtfFace::fromFile($path, [], 'sans', 0)?->familyName(), '显式逻辑家族覆盖 name 表');

        $single = $this->write('single.ttf', self::sfnt($regular));
        self::assertSame(1, TtfFace::faceCount($single));
        self::assertNull(TtfFace::fromFile($single, [], null, 1), '非集合字体不接受 faceIndex=1');
    }

    public function testFvarAxesAndVariationsDeriveFaceIdentity(): void
    {
        $tables = self::tables('Test Var', 400, 5, 500, [
            'wght' => [100.0, 400.0, 900.0],
            'wdth' => [50.0, 100.0, 200.0],
        ]);
        $path = $this->write('variable.ttf', self::sfnt($tables));
        $face = TtfFace::fromFile($path);
        self::assertNotNull($face);

        $axes = $face->axes();
        self::assertSame(['wght', 'wdth'], \array_keys($axes));
        self::assertSame(100.0, $axes['wght']['min']);
        self::assertSame(400.0, $axes['wght']['default']);
        self::assertSame(900.0, $axes['wght']['max']);

        self::assertSame($face, $face->withVariations(['wght' => 400.0]), '默认坐标不入键 ⇒ 返回原面');
        self::assertSame($face, $face->withVariations(['zzzz' => 1.0]), '未知轴忽略');

        $semi = $face->withVariations(['wght' => 600.0]);
        self::assertSame(['wght' => 600.0], $semi->variations());
        self::assertSame('ttf:0:wght=600:' . $path, $semi->fontKey());
        self::assertSame(FontWeight::SemiBold, $semi->weight());
        self::assertSame($semi, $face->withVariations(['wght' => 600.0]), '同坐标派生缓存同一实例');

        $clamped = $face->withVariations(['wdth' => 75.0, 'wght' => 9999.0]);
        self::assertSame(['wdth' => 75.0, 'wght' => 900.0], $clamped->variations(), '越界夹紧并按 tag 排序');
        self::assertSame(FontWidth::Condensed, $clamped->width());
        self::assertSame('ttf:0:wdth=75,wght=900:' . $path, $clamped->fontKey());
        self::assertSame($face, $clamped->withVariations(['wght' => 400.0, 'wdth' => 100.0]), '全部回到默认 ⇒ 原面');
    }

    /** @param array<string, array{0: float, 1: float, 2: float}> $axes */
    private static function tables(
        string $family,
        int $weight,
        int $width,
        int $advance,
        array $axes = [],
        bool $italic = false,
    ): array {
        $upem = 1000;
        $head = \pack('N', 0x00010000) . \pack('N', 0x00010000) . \pack('N', 0) . \pack('N', 0x5F0F3CF5)
            . \pack('n', 0) . \pack('n', $upem)
            . \str_repeat("\0", 16)
            . \pack('n', 0) . \pack('n', 0) . \pack('n', $upem) . \pack('n', $upem)
            . \pack('n', $italic ? 0x0002 : 0) . \pack('n', 8) . \pack('n', 2) . \pack('n', 0) . \pack('n', 0);
        $hhea = \pack('N', 0x00010000) . \pack('n', 880) . \pack('n', (-120) & 0xFFFF) . \pack('n', 0)
            . \pack('n', 900) . \pack('n', 0) . \pack('n', 0) . \pack('n', 900)
            . \pack('n', 1) . \pack('n', 0) . \pack('n', 0) . \str_repeat("\0", 8)
            . \pack('n', 0) . \pack('n', 2);
        $hmtx = \pack('n', 500) . \pack('n', 0) . \pack('n', $advance) . \pack('n', 0);
        $os2 = \str_repeat("\0", 96);
        $os2 = \substr_replace($os2, \pack('n', $weight), 4, 2);
        $os2 = \substr_replace($os2, \pack('n', $width), 6, 2);
        $os2 = \substr_replace($os2, \pack('n', 880) . \pack('n', (-120) & 0xFFFF) . \pack('n', 0), 68, 6);
        $cmap = \pack('n', 0) . \pack('n', 1) . \pack('n', 3) . \pack('n', 10) . \pack('N', 12)
            . \pack('n', 12) . \pack('n', 0) . \pack('N', 28) . \pack('N', 0) . \pack('N', 1)
            . \pack('N', 0x41) . \pack('N', 0x41) . \pack('N', 1);

        $tables = [
            'head' => $head,
            'hhea' => $hhea,
            'hmtx' => $hmtx,
            'OS/2' => $os2,
            'cmap' => $cmap,
            'name' => self::nameTable($family),
        ];
        if ($axes !== []) {
            $tables['fvar'] = self::fvarTable($axes);
        }

        return $tables;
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

    /** @param array<string, array{0: float, 1: float, 2: float}> $axes */
    private static function fvarTable(array $axes): string
    {
        $out = \pack('n', 1) . \pack('n', 0) . \pack('n', 16) . \pack('n', 2)
            . \pack('n', \count($axes)) . \pack('n', 20) . \pack('n', 0) . \pack('n', 0);
        foreach ($axes as $tag => [$min, $default, $max]) {
            $out .= $tag . self::fixed($min) . self::fixed($default) . self::fixed($max) . \pack('n', 0) . \pack('n', 0);
        }

        return $out;
    }

    private static function fixed(float $value): string
    {
        return \pack('N', ((int) \round($value * 65536)) & 0xFFFFFFFF);
    }

    /** @param array<string, string> $tables */
    private static function sfnt(array $tables): string
    {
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

    /** @param list<array<string, string>> $faces */
    private static function ttc(array $faces): string
    {
        $num = \count($faces);
        $offset = 12 + 4 * $num;
        $offsets = [];
        foreach ($faces as $tables) {
            $offsets[] = $offset;
            $offset += 12 + 16 * \count($tables);
        }
        $dataOffset = $offset;
        $dirs = '';
        $body = '';
        foreach ($faces as $tables) {
            $records = '';
            foreach ($tables as $tag => $data) {
                $abs = $dataOffset + \strlen($body);
                $records .= $tag . \pack('N', 0) . \pack('N', $abs) . \pack('N', \strlen($data));
                $body .= $data;
                $pad = (4 - \strlen($data) % 4) % 4;
                $body .= \str_repeat("\0", $pad);
            }
            $dirs .= \pack('N', 0x00010000) . \pack('n', \count($tables)) . \pack('n', 64) . \pack('n', 2) . \pack('n', 0) . $records;
        }
        $header = 'ttcf' . \pack('n', 1) . \pack('n', 0) . \pack('N', $num);
        foreach ($offsets as $value) {
            $header .= \pack('N', $value);
        }

        return $header . $dirs . $body;
    }
}
