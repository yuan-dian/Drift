<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\Unicode\Normalization;
use Drift\Text\Unicode\NormalizationForm;
use Drift\Text\Unicode\UnicodeData;
use PHPUnit\Framework\TestCase;

/** UAX #15 全量判据：NormalizationTest.txt（同版入库）+ 合成/分解标注用例。 */
final class NormalizationTest extends TestCase
{
    public function testUcdConformance(): void
    {
        $path = \dirname(__DIR__, 2) . '/Data/UCD-' . UnicodeData::VERSION . '/NormalizationTest.txt';
        $handle = @\fopen($path, 'rb');
        self::assertNotFalse($handle, '判据文件缺失：' . $path);
        $rows = 0;
        while (($line = \fgets($handle)) !== false) {
            $line = \trim(\explode('#', $line, 2)[0]);
            if ($line === '' || $line[0] === '@') {
                continue;
            }
            $cols = \explode(';', $line);
            self::assertGreaterThanOrEqual(5, \count($cols), '判据行格式：' . $line);
            [$c1, $c2, $c3, $c4, $c5] = \array_map(
                static fn (string $c): string => self::decode(\trim($c)),
                \array_slice($cols, 0, 5),
            );
            $rows++;
            self::assertSame($c2, Normalization::nfc($c1), "NFC(c1) #$rows");
            self::assertSame($c2, Normalization::nfc($c2), "NFC(c2) #$rows");
            self::assertSame($c2, Normalization::nfc($c3), "NFC(c3) #$rows");
            self::assertSame($c4, Normalization::nfc($c4), "NFC(c4) #$rows");
            self::assertSame($c4, Normalization::nfc($c5), "NFC(c5) #$rows");
            self::assertSame($c3, Normalization::nfd($c1), "NFD(c1) #$rows");
            self::assertSame($c3, Normalization::nfd($c2), "NFD(c2) #$rows");
            self::assertSame($c3, Normalization::nfd($c3), "NFD(c3) #$rows");
            self::assertSame($c5, Normalization::nfd($c4), "NFD(c4) #$rows");
            self::assertSame($c5, Normalization::nfd($c5), "NFD(c5) #$rows");
            self::assertSame($c4, Normalization::nfkc($c1), "NFKC(c1) #$rows");
            self::assertSame($c4, Normalization::nfkc($c2), "NFKC(c2) #$rows");
            self::assertSame($c4, Normalization::nfkc($c3), "NFKC(c3) #$rows");
            self::assertSame($c4, Normalization::nfkc($c4), "NFKC(c4) #$rows");
            self::assertSame($c4, Normalization::nfkc($c5), "NFKC(c5) #$rows");
            self::assertSame($c5, Normalization::nfkd($c1), "NFKD(c1) #$rows");
            self::assertSame($c5, Normalization::nfkd($c2), "NFKD(c2) #$rows");
            self::assertSame($c5, Normalization::nfkd($c3), "NFKD(c3) #$rows");
            self::assertSame($c5, Normalization::nfkd($c4), "NFKD(c4) #$rows");
            self::assertSame($c5, Normalization::nfkd($c5), "NFKD(c5) #$rows");
        }
        \fclose($handle);
        self::assertGreaterThan(19000, $rows, '判据行数');
    }

    public function testEqualsAndForms(): void
    {
        self::assertTrue(Normalization::equals("e\u{0301}", "\u{00E9}"));
        self::assertFalse(Normalization::equals('e', "\u{00E9}"));
        self::assertTrue(Normalization::isNormalized("\u{00E9}", NormalizationForm::Nfc));
        self::assertFalse(Normalization::isNormalized("e\u{0301}", NormalizationForm::Nfc));
        self::assertTrue(Normalization::isNormalized("e\u{0301}", NormalizationForm::Nfd));
        self::assertTrue(Normalization::isNormalized('ABC', NormalizationForm::Nfc));
    }

    public function testExplicitNormalizedTextKeepsOffsetsConsistent(): void
    {
        $nfd = "e\u{0301}";           // 3 字节 / 2 字素
        $nfc = Normalization::nfc($nfd); // 2 字节 / 1 字素
        self::assertSame(3, \strlen($nfd));
        self::assertSame(2, \strlen($nfc));

        $style = \Drift\Text\TextStyle::of(14.0);
        $raw = smokeContext()->metrics()->layout($nfd, $style, INF);
        $normalized = smokeContext()->metrics()->layout($nfc, $style, INF);

        // 渲染路径不接管规范化：原串排版仍按原字节偏移，cluster 不越界
        foreach ($raw->lines[0]->runs as $run) {
            foreach ($run->glyphs as $glyph) {
                self::assertGreaterThanOrEqual(0, $glyph->cluster);
                self::assertLessThanOrEqual(\strlen($nfd), $glyph->clusterEnd());
            }
        }
        // 显式规范化后的串：cluster 落在新串范围内，caretX 与 indexAt 互逆
        foreach ($normalized->lines[0]->runs as $run) {
            foreach ($run->glyphs as $glyph) {
                self::assertLessThanOrEqual(\strlen($nfc), $glyph->clusterEnd());
            }
        }
        $x = $normalized->caretX(2);
        self::assertSame(2, $normalized->indexAt($x, 0.0), '规范化串尾部 caret 可逆');
    }

    private static function decode(string $codes): string
    {
        $out = '';
        foreach (\explode(' ', $codes) as $cp) {
            if ($cp !== '') {
                $out .= \Drift\Text\Utf8::encode(\hexdec($cp));
            }
        }

        return $out;
    }
}
