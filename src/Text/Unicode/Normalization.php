<?php
declare(strict_types=1);

namespace Drift\Text\Unicode;

use Drift\Text\Unicode\Data\NormalizationData;

/**
 * UAX #15 规范化（UCD 16.0.0）：NFC / NFD / NFKC / NFKD。
 *
 * ★ 独立能力，不接管渲染管线：文本引擎保留原始字节偏移，HarfBuzz 靠 GPOS 定位 NFD 组合符；
 *   需要规范化文本（搜索键、比较、外部交换）时显式调用，返回的串与偏移天然同尺。
 * ★ Hangul 音节按 UAX #15 §3.12 算法分解/合成（不进表）；其余走生成表。
 *
 * @api
 */
final class Normalization
{
    private const SBASE = 0xAC00;
    private const LBASE = 0x1100;
    private const VBASE = 0x1161;
    private const TBASE = 0x11A7;
    private const LCOUNT = 19;
    private const VCOUNT = 21;
    private const TCOUNT = 28;
    private const NCOUNT = 588;
    private const SCOUNT = 11172;

    /** @var list<int>|null */
    private static ?array $ccc = null;

    /** @var list<int>|null */
    private static ?array $decomp = null;

    /** @var list<int>|null */
    private static ?array $compat = null;

    /** @var array<int, int>|null */
    private static ?array $compose = null;

    private function __construct()
    {
    }

    public static function nfc(string $text): string
    {
        return self::composeCodes(self::decompose($text, false));
    }

    public static function nfd(string $text): string
    {
        return self::encode(self::decompose($text, false));
    }

    public static function nfkc(string $text): string
    {
        return self::composeCodes(self::decompose($text, true));
    }

    public static function nfkd(string $text): string
    {
        return self::encode(self::decompose($text, true));
    }

    /** 规范化等价（NFC 后逐字节相同） */
    public static function equals(string $a, string $b): bool
    {
        return self::nfc($a) === self::nfc($b);
    }

    /** 已是该形式：规范化后逐字节不变 */
    public static function isNormalized(string $text, NormalizationForm $form): bool
    {
        return match ($form) {
            NormalizationForm::Nfc => self::nfc($text) === $text,
            NormalizationForm::Nfd => self::nfd($text) === $text,
            NormalizationForm::Nfkc => self::nfkc($text) === $text,
            NormalizationForm::Nfkd => self::nfkd($text) === $text,
        };
    }

    /**
     * 递归分解 + 按组合类稳定重排（UAX #15 D109）。
     *
     * @return list<array{int, int}> [码位, 组合类]
     */
    private static function decompose(string $text, bool $compat): array
    {
        $out = [];
        foreach (\Drift\Text\Utf8::decode($text) as [$cp]) {
            self::decomposeOne($cp, $compat, $out);
        }
        // 稳定插入排序：只在 ccc 递增的相邻组合符间交换，starter（ccc=0）作边界
        $n = \count($out);
        for ($i = 1; $i < $n; ++$i) {
            $ccc = $out[$i][1];
            if ($ccc === 0) {
                continue;
            }
            $j = $i;
            while ($j > 0 && $out[$j - 1][1] > $ccc && $out[$j - 1][1] !== 0) {
                [$out[$j - 1], $out[$j]] = [$out[$j], $out[$j - 1]];
                --$j;
            }
        }

        return $out;
    }

    /** @param list<array{int, int}> $out */
    private static function decomposeOne(int $cp, bool $compat, array &$out): void
    {
        if ($cp >= self::SBASE && $cp < self::SBASE + self::SCOUNT) {
            $index = $cp - self::SBASE;
            $out[] = [self::LBASE + \intdiv($index, self::NCOUNT), 0];
            $out[] = [self::VBASE + \intdiv($index % self::NCOUNT, self::TCOUNT), 0];
            $tail = $index % self::TCOUNT;
            if ($tail !== 0) {
                $out[] = [self::TBASE + $tail, 0];
            }

            return;
        }
        self::ensureTables();
        // NFKD 先查兼容分解，没有则用规范分解递归（UAX #15 D134）
        $offset = self::lookup(self::$compat, $cp, -1);
        $seq = NormalizationData::SEQ_K;
        if (!$compat || $offset < 0) {
            $offset = self::lookup(self::$decomp, $cp, -1);
            $seq = NormalizationData::SEQ_C;
        }
        if ($offset >= 0) {
            $len = \strlen($seq);
            $pos = $offset;
            while ($pos < $len) {
                [$codepoint, $pos] = self::readVarint($seq, $pos);
                if ($codepoint === 0) {
                    break;
                }
                self::decomposeOne($codepoint, $compat, $out);
            }

            return;
        }
        $out[] = [$cp, self::combiningClass($cp)];
    }

    /**
     * 规范合成（UAX #15 D155）：只把 starter 与紧跟的组合符合成一次。
     *
     * @param list<array{int, int}> $codes
     */
    private static function composeCodes(array $codes): string
    {
        if ($codes === []) {
            return '';
        }
        self::ensureTables();
        $out = [$codes[0]];
        $starterIndex = $codes[0][1] === 0 ? 0 : -1;
        $lastClass = $codes[0][1];
        for ($i = 1, $n = \count($codes); $i < $n; ++$i) {
            [$cp, $ccc] = $codes[$i];
            $composite = null;
            if ($starterIndex >= 0 && ($lastClass < $ccc || $lastClass === 0)) {
                $composite = self::composePair($out[$starterIndex][0], $cp);
            }
            if ($composite !== null) {
                $out[$starterIndex] = [$composite, $out[$starterIndex][1]];
            } else {
                if ($ccc === 0) {
                    $starterIndex = \count($out);
                }
                $out[] = [$cp, $ccc];
                $lastClass = $ccc;
            }
        }

        return self::encode($out);
    }

    private static function composePair(int $starter, int $combining): ?int
    {
        if (\count(self::$compose ?? []) === 0) {
            return null;
        }
        if ($starter >= self::SBASE && $starter < self::SBASE + self::SCOUNT) {
            $index = $starter - self::SBASE;
            $l = \intdiv($index, self::NCOUNT);
            $v = \intdiv($index % self::NCOUNT, self::TCOUNT);
            $t = $index % self::TCOUNT;
            if ($t === 0 && $combining >= self::TBASE && $combining < self::TBASE + self::TCOUNT) {
                return self::SBASE + $index + ($combining - self::TBASE);
            }

            return null;
        }
        if ($starter >= self::LBASE && $starter < self::LBASE + self::LCOUNT
            && $combining >= self::VBASE && $combining < self::VBASE + self::VCOUNT) {
            return self::SBASE
                + ($starter - self::LBASE) * self::NCOUNT
                + ($combining - self::VBASE) * self::TCOUNT;
        }

        return self::$compose[($starter << 21) | $combining] ?? null;
    }

    /** @param list<array{int, int}> $codes */
    private static function encode(array $codes): string
    {
        $parts = [];
        foreach ($codes as [$cp]) {
            $parts[] = \Drift\Text\Utf8::encode($cp);
        }

        return \implode('', $parts);
    }

    private static function combiningClass(int $cp): int
    {
        self::ensureTables();

        return self::lookup(self::$ccc, $cp, 0);
    }

    private static function ensureTables(): void
    {
        if (self::$ccc === null) {
            self::$ccc = UnicodeData::decodeTable(NormalizationData::CCC);
            self::$decomp = UnicodeData::decodeTable(NormalizationData::DECOMP);
            self::$compat = UnicodeData::decodeTable(NormalizationData::COMPAT);
            $data = NormalizationData::COMPOSE;
            $len = \strlen($data);
            $map = [];
            $pos = 0;
            while ($pos < $len) {
                [$a, $pos] = self::readVarint($data, $pos);
                [$b, $pos] = self::readVarint($data, $pos);
                [$c, $pos] = self::readVarint($data, $pos);
                $map[($a << 21) | $b] = $c;
            }
            self::$compose = $map;
        }
    }

    /** @param list<int> $ranges */
    private static function lookup(array $ranges, int $cp, int $default): int
    {
        $lo = 0;
        $hi = \intdiv(\count($ranges), 3) - 1;
        while ($lo <= $hi) {
            $mid = \intdiv($lo + $hi, 2);
            $base = $mid * 3;
            if ($cp < $ranges[$base]) {
                $hi = $mid - 1;
            } elseif ($cp > $ranges[$base + 1]) {
                $lo = $mid + 1;
            } else {
                return $ranges[$base + 2];
            }
        }

        return $default;
    }

    /** @return array{int, int} [值, 新位置] */
    private static function readVarint(string $data, int $pos): array
    {
        $value = 0;
        $shift = 0;
        $len = \strlen($data);
        do {
            $byte = \ord($data[$pos]);
            ++$pos;
            $value |= ($byte & 0x7F) << $shift;
            $shift += 7;
        } while (($byte & 0x80) !== 0 && $pos < $len);

        return [$value, $pos];
    }
}
