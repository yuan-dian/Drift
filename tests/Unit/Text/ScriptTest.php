<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\Unicode\UnicodeData;
use PHPUnit\Framework\TestCase;

/**
 * UAX #24 Script 属性与 UCD 16.0 官方数据对账。
 *
 * 判据来自 `tests/Data/UCD-16.0.0/Scripts.txt`（同版、随测试入库）+ 别名表；
 * 逐区间查首/中/尾，间隙查 Zzzz —— 编码是区间差分，边界错会当场红。
 */
final class ScriptTest extends TestCase
{
    public function testMatchesOfficialScriptsData(): void
    {
        $dir = \dirname(__DIR__, 3) . '/tests/Data/UCD-16.0.0';
        $aliases = \file($dir . '/PropertyValueAliases.txt', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($aliases);
        $names = [];
        foreach ($aliases as $line) {
            $line = \trim(\explode('#', $line, 2)[0]);
            if ($line === '') {
                continue;
            }
            $parts = \array_map('trim', \explode(';', $line));
            if (\count($parts) >= 3 && $parts[0] === 'sc') {
                $names[$parts[2]] = $parts[1];
            }
        }

        $lines = \file($dir . '/Scripts.txt', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        $ranges = [];
        foreach ($lines as $line) {
            $line = \trim(\explode('#', $line, 2)[0]);
            if ($line === '') {
                continue;
            }
            [$span, $name] = \array_map('trim', \explode(';', $line, 2));
            self::assertArrayHasKey($name, $names, '别名表缺脚本：' . $name);
            if (\str_contains($span, '..')) {
                [$a, $b] = \explode('..', $span);
                $start = \hexdec($a);
                $end = \hexdec($b);
            } else {
                $start = $end = \hexdec($span);
            }
            $ranges[] = [$start, $end, $names[$name]];
        }
        self::assertGreaterThan(900, \count($ranges));
        \usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $checked = 0;
        $previousEnd = -1;
        foreach ($ranges as [$start, $end, $code]) {
            if ($previousEnd + 1 < $start) {
                self::assertSame('Zzzz', UnicodeData::script($previousEnd + 1), \sprintf('间隙 U+%04X', $previousEnd + 1));
                self::assertSame('Zzzz', UnicodeData::script($start - 1), \sprintf('间隙 U+%04X', $start - 1));
            }
            foreach (\array_unique([$start, \intdiv($start + $end, 2), $end]) as $cp) {
                self::assertSame($code, UnicodeData::script($cp), \sprintf('U+%04X', $cp));
                $checked++;
            }
            $previousEnd = $end;
        }
        self::assertSame('Zzzz', UnicodeData::script(0x10FFFF));
        self::assertSame('Zzzz', UnicodeData::script(-1));
        self::assertGreaterThan(2900, $checked);
    }

    public function testAnchors(): void
    {
        self::assertSame('Latn', UnicodeData::script(0x41));
        self::assertSame('Hani', UnicodeData::script(0x4E2D));
        self::assertSame('Hira', UnicodeData::script(0x3042));
        self::assertSame('Kana', UnicodeData::script(0x30A2));
        self::assertSame('Hebr', UnicodeData::script(0x05D0));
        self::assertSame('Arab', UnicodeData::script(0x0627));
        self::assertSame('Cyrl', UnicodeData::script(0x0416));
        self::assertSame('Grek', UnicodeData::script(0x03B1));
        self::assertSame('Zyyy', UnicodeData::script(0x31));
        self::assertSame('Zyyy', UnicodeData::script(0x1F600));
        self::assertSame('Zinh', UnicodeData::script(0x0301));
    }
}
