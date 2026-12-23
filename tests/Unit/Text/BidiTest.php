<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Text\BidiResolver;
use Drift\Geometry\TextDirection;
use Drift\Text\Unicode\Data\BidiData;
use Drift\Text\Unicode\UnicodeData;
use Drift\Text\Utf8;
use PHPUnit\Framework\TestCase;

/**
 * UAX #9 双向文本：官方一致性用例（BidiCharacterTest / BidiTest，与表同版）。
 *
 * ★ 判据来自 UCD，不是本仓生成器 —— 同 `GraphemeTest` 的纪律。
 * ★ BidiCharacterTest 每行是单段落单行；`x` 表示 X9 删除字符（不检查级别，
 *   不参与视觉顺序）。
 */
final class BidiTest extends TestCase
{
    private const string DATA = __DIR__ . '/../../Data/UCD-16.0.0/BidiCharacterTest.txt';

    private const string CLASS_DATA = __DIR__ . '/../../Data/UCD-16.0.0/BidiTest.txt';

    /**
     * BidiTest 的类名 → 代表码位（每类一个已分配字符；ON 用 `!`，避开配对括号）。
     *
     * @var array<string, int>
     */
    private const array REPRESENTATIVE = [
        'L' => 0x61, 'R' => 0x05D0, 'AL' => 0x0627, 'EN' => 0x30, 'ES' => 0x2B,
        'ET' => 0x23, 'AN' => 0x0660, 'CS' => 0x2C, 'NSM' => 0x0300, 'BN' => 0x00AD,
        'B' => 0x0A, 'S' => 0x09, 'WS' => 0x20, 'ON' => 0x21,
        'LRE' => 0x202A, 'LRO' => 0x202D, 'RLE' => 0x202B, 'RLO' => 0x202E,
        'PDF' => 0x202C, 'LRI' => 0x2066, 'RLI' => 0x2067, 'FSI' => 0x2068, 'PDI' => 0x2069,
    ];

    private const array CLASS_IDS = [
        'L' => BidiData::L, 'R' => BidiData::R, 'AL' => BidiData::AL, 'EN' => BidiData::EN,
        'ES' => BidiData::ES, 'ET' => BidiData::ET, 'AN' => BidiData::AN, 'CS' => BidiData::CS,
        'NSM' => BidiData::NSM, 'BN' => BidiData::BN, 'B' => BidiData::B, 'S' => BidiData::S,
        'WS' => BidiData::WS, 'ON' => BidiData::ON, 'LRE' => BidiData::LRE, 'LRO' => BidiData::LRO,
        'RLE' => BidiData::RLE, 'RLO' => BidiData::RLO, 'PDF' => BidiData::PDF,
        'LRI' => BidiData::LRI, 'RLI' => BidiData::RLI, 'FSI' => BidiData::FSI, 'PDI' => BidiData::PDI,
    ];

    public function testUcdCharacterConformance(): void
    {
        self::assertSame('16.0.0', UnicodeData::VERSION, '判据文件与表的版本必须同版');

        $raw = \file_get_contents(self::DATA);
        self::assertIsString($raw, '缺 ' . self::DATA);

        $failures = [];
        $cases = 0;
        foreach (\explode("\n", $raw) as $number => $line) {
            $body = \trim(\explode('#', $line, 2)[0]);
            if ($body === '') {
                continue;
            }
            $fields = \explode(';', $body);
            if (\count($fields) < 5) {
                continue;
            }
            $cps = [];
            $text = '';
            foreach (\preg_split('/\s+/', \trim($fields[0])) ?: [] as $hex) {
                if ($hex === '') {
                    continue;
                }
                $cp = (int) \hexdec($hex);
                $cps[] = $cp;
                $text .= Utf8::encode($cp);
            }
            $dirField = (int) $fields[1];
            $direction = match ($dirField) {
                0 => TextDirection::Ltr,
                1 => TextDirection::Rtl,
                default => null,
            };
            $result = BidiResolver::resolve($text, $direction);

            $expectedLevels = \preg_split('/\s+/', \trim($fields[3])) ?: [];
            $expectedOrder = \preg_split('/\s+/', \trim($fields[4])) ?: [];
            $order = [];
            foreach ($expectedOrder as $v) {
                if ($v !== '') {
                    $order[] = (int) $v;
                }
            }

            ++$cases;
            $ok = $result->paragraphLevel === (int) $fields[2];
            if ($ok) {
                foreach ($expectedLevels as $i => $v) {
                    if ($v === 'x') {
                        if ($result->levels[$i] !== -1) {
                            $ok = false;
                            break;
                        }
                    } elseif ($result->levels[$i] !== (int) $v) {
                        $ok = false;
                        break;
                    }
                }
            }
            if ($ok && $result->visualOrder !== $order) {
                $ok = false;
            }
            if (!$ok) {
                $failures[] = \sprintf(
                    'line %d: %s | base=%d/%d levels=[%s]/[%s] order=[%s]/[%s]',
                    $number + 1,
                    \implode(' ', \array_map(static fn (int $c): string => \sprintf('%04X', $c), $cps)),
                    $result->paragraphLevel,
                    (int) $fields[2],
                    \implode(' ', $result->levels),
                    \implode(' ', $expectedLevels),
                    \implode(' ', $result->visualOrder),
                    \implode(' ', $order),
                );
            }
        }

        self::assertGreaterThan(90000, $cases, '用例文件没被解析出来');
        self::assertSame([], \array_slice($failures, 0, 6), \count($failures) . ' 处不符');
    }

    public function testUcdClassConformance(): void
    {
        foreach (self::REPRESENTATIVE as $name => $cp) {
            self::assertSame(self::CLASS_IDS[$name], UnicodeData::bidiClass($cp), '代表码位类不符：' . $name);
        }

        $handle = \fopen(self::CLASS_DATA, 'rb');
        self::assertIsResource($handle, '缺 ' . self::CLASS_DATA);

        $levels = null;
        $reorder = null;
        $failures = [];
        $runs = 0;
        $lineNo = 0;
        while (($raw = \fgets($handle)) !== false) {
            $lineNo++;
            $line = \trim(\explode('#', $raw, 2)[0]);
            if ($line === '') {
                continue;
            }
            if ($line[0] === '@') {
                if (\str_starts_with($line, '@Levels:')) {
                    $levels = [];
                    foreach (\preg_split('/\s+/', \trim(\substr($line, 8))) ?: [] as $tok) {
                        if ($tok !== '') {
                            $levels[] = $tok === 'x' ? -1 : (int) $tok;
                        }
                    }
                } elseif (\str_starts_with($line, '@Reorder:')) {
                    $reorder = [];
                    foreach (\preg_split('/\s+/', \trim(\substr($line, 9))) ?: [] as $tok) {
                        if ($tok !== '') {
                            $reorder[] = (int) $tok;
                        }
                    }
                }
                continue;
            }
            if ($levels === null || $reorder === null || !\str_contains($line, ';')) {
                continue;
            }
            [$input, $bits] = \explode(';', $line, 2);
            $names = \preg_split('/\s+/', \trim($input)) ?: [];
            $text = '';
            foreach ($names as $name) {
                $text .= Utf8::encode(self::REPRESENTATIVE[$name]);
            }
            $mask = (int) \hexdec(\trim($bits));
            $dirs = [];
            if (($mask & 1) !== 0) {
                $dirs[] = null;
            }
            if (($mask & 2) !== 0) {
                $dirs[] = TextDirection::Ltr;
            }
            if (($mask & 4) !== 0) {
                $dirs[] = TextDirection::Rtl;
            }
            foreach ($dirs as $dir) {
                $runs++;
                $result = BidiResolver::resolve($text, $dir);
                $ok = true;
                foreach ($levels as $i => $expected) {
                    if ($expected >= 0 && $result->levels[$i] !== $expected) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok && $result->visualOrder !== $reorder) {
                    $ok = false;
                }
                if (!$ok && \count($failures) < 12) {
                    $failures[] = \sprintf(
                        'line %d: %s dir=%s levels=[%s]/[%s] order=[%s]/[%s]',
                        $lineNo,
                        \implode(' ', $names),
                        $dir === null ? 'auto' : $dir->value,
                        \implode(' ', $result->levels),
                        \implode(' ', $levels),
                        \implode(' ', $result->visualOrder),
                        \implode(' ', $reorder),
                    );
                }
            }
        }
        \fclose($handle);

        self::assertGreaterThan(700000, $runs, '用例文件没被解析出来');
        self::assertSame([], $failures, \count($failures) . ' 处不符（前 12 条）');
    }

    /**
     * 纯 LTR 快路：只由 L/EN/中性行为正文时全 0 级、逻辑序即视觉序；
     * 混入强 RTL 或显式 RTL 段方向时必须落回完整算法。
     */
    public function testPlainLtrFastPathResultsAndFallback(): void
    {
        $text = '用户 201 a+b@c.d';
        $plain = BidiResolver::resolve($text, TextDirection::Ltr);
        $n = \count(Utf8::decode($text));
        self::assertSame(0, $plain->paragraphLevel);
        self::assertSame(\array_fill(0, $n, 0), $plain->levels);
        self::assertSame(\range(0, $n - 1), $plain->visualOrder);

        $mixed = BidiResolver::resolve("ab \u{05D0}", TextDirection::Ltr);
        self::assertSame([0, 0, 0, 1], $mixed->levels, '含强 RTL 不能进快路');

        $rtlBase = BidiResolver::resolve('abc', TextDirection::Rtl);
        self::assertSame([2, 2, 2], $rtlBase->levels, 'RTL 段方向下的 L 字符由完整算法给到 2 级');
    }
}
