#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 把 PNG 解成字面 RGB 并抽样打印 —— 用来当 WIC 解码的对照物。
 *
 * 只做本次排障需要的最小实现：16/8 位、非隔行、colortype 0/2/4/6。
 * 不做缩放、不做 gamma、不做色彩管理 —— 它给出的是**文件里字面的字节**，
 * 这正是"颜色对不对"该比的基准。
 *
 * ```
 * php tools/png-ref-dump.php shot.png --probe
 * php tools/png-ref-dump.php shot.png 12,20 40,60
 * ```
 *
 * ★ 为什么用 PHP 而不是带压缩库的第三方：解 zlib 只要 `gzuncompress`，
 *   拼字节只要 `pack` / `ord`。少一门语言就少一份环境依赖（另见 `make-fixture.php`）。
 */

const PNG_CHANNELS = [0 => 1, 2 => 3, 4 => 2, 6 => 4];

/**
 * @return array{0: int, 1: int, 2: Closure(int, int): array{0: int, 1: int, 2: int}}
 */
function png_load(string $path): array
{
    $data = \file_get_contents($path);
    if ($data === false) {
        throw new RuntimeException("读不到 {$path}");
    }

    $raw = '';
    $ihdr = null;
    $pos = 8;
    $len = \strlen($data);
    while ($pos < $len) {
        $size = \unpack('N', \substr($data, $pos, 4))[1];
        $type = \substr($data, $pos + 4, 4);
        $body = \substr($data, $pos + 8, $size);
        if ($type === 'IHDR') {
            $ihdr = \unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccomp/Cfilter/Cinterlace', $body);
        } elseif ($type === 'IDAT') {
            $raw .= $body;
        }
        $pos += 12 + $size;
        if ($type === 'IEND') {
            break;
        }
    }

    if ($ihdr === null) {
        throw new RuntimeException('没有 IHDR');
    }
    if ($ihdr['interlace'] !== 0) {
        throw new RuntimeException('interlaced not supported');
    }
    if ($ihdr['depth'] !== 8 && $ihdr['depth'] !== 16) {
        throw new RuntimeException('bitdepth ' . $ihdr['depth'] . ' not supported');
    }

    $w = $ihdr['width'];
    $h = $ihdr['height'];
    $depth = $ihdr['depth'];
    $ch = PNG_CHANNELS[$ihdr['color']] ?? throw new RuntimeException('colortype ' . $ihdr['color'] . ' not supported');
    $bpp = \intdiv($ch * $depth, 8);      // 每像素字节（滤波用）
    $stride = $w * $bpp;

    $inflated = \gzuncompress($raw);
    if ($inflated === false) {
        throw new RuntimeException('IDAT 解压失败');
    }
    $wanted = ($stride + 1) * $h;
    if (\strlen($inflated) !== $wanted) {
        throw new RuntimeException('size mismatch ' . \strlen($inflated) . ' != ' . $wanted);
    }

    $rows = '';
    $prev = \array_fill(0, $stride, 0);
    $off = 0;
    for ($y = 0; $y < $h; ++$y) {
        $ft = \ord($inflated[$off]);
        $line = \array_values(\unpack('C*', \substr($inflated, $off + 1, $stride)));
        $off += 1 + $stride;

        if ($ft === 1) {                    // Sub
            for ($i = $bpp; $i < $stride; ++$i) {
                $line[$i] = ($line[$i] + $line[$i - $bpp]) & 0xFF;
            }
        } elseif ($ft === 2) {              // Up
            for ($i = 0; $i < $stride; ++$i) {
                $line[$i] = ($line[$i] + $prev[$i]) & 0xFF;
            }
        } elseif ($ft === 3) {              // Average
            for ($i = 0; $i < $stride; ++$i) {
                $left = $i >= $bpp ? $line[$i - $bpp] : 0;
                $line[$i] = ($line[$i] + (($left + $prev[$i]) >> 1)) & 0xFF;
            }
        } elseif ($ft === 4) {              // Paeth
            for ($i = 0; $i < $stride; ++$i) {
                $a = $i >= $bpp ? $line[$i - $bpp] : 0;
                $b = $prev[$i];
                $c = $i >= $bpp ? $prev[$i - $bpp] : 0;
                $p = $a + $b - $c;
                $pa = \abs($p - $a);
                $pb = \abs($p - $b);
                $pc = \abs($p - $c);
                $pr = ($pa <= $pb && $pa <= $pc) ? $a : ($pb <= $pc ? $b : $c);
                $line[$i] = ($line[$i] + $pr) & 0xFF;
            }
        } elseif ($ft !== 0) {
            throw new RuntimeException('bad filter ' . $ft . ' at row ' . $y);
        }

        $rows .= \pack('C*', ...$line);
        $prev = $line;
    }

    // 16 位取高字节（与"肉眼看到 8 位结果"一致）
    $step = $depth === 16 ? 2 : 1;
    $rgb = static function (int $x, int $y) use ($rows, $stride, $ch, $step): array {
        $base = $y * $stride + $x * $ch * $step;
        if ($ch >= 3) {
            return [\ord($rows[$base]), \ord($rows[$base + $step]), \ord($rows[$base + 2 * $step])];
        }
        $g = \ord($rows[$base]);

        return [$g, $g, $g];
    };

    return [$w, $h, $rgb];
}

/**
 * @param list<string> $argv
 */
function main(array $argv): int
{
    if (\count($argv) < 2) {
        \fwrite(STDERR, "usage: php tools/png-ref-dump.php <png> [--probe | x,y ...]\n");

        return 2;
    }

    $path = $argv[1];
    try {
        [$w, $h, $rgb] = png_load($path);
    } catch (RuntimeException $e) {
        \fwrite(STDERR, $e->getMessage() . "\n");

        return 1;
    }

    \printf("%s  %dx%d\n", $path, $w, $h);

    $points = [];
    if (isset($argv[2]) && $argv[2] === '--probe') {
        for ($j = 1; $j < 10; ++$j) {
            for ($i = 1; $i < 10; ++$i) {
                $points[] = [\intdiv($w * $i, 10), \intdiv($h * $j, 10)];
            }
        }
    } else {
        for ($k = 2; $k < \count($argv); ++$k) {
            [$x, $y] = \explode(',', $argv[$k]);
            $points[] = [(int) $x, (int) $y];
        }
    }

    foreach ($points as [$x, $y]) {
        [$r, $g, $b] = $rgb($x, $y);
        \printf("%4d,%4d  #%02X%02X%02X  (%3d %3d %3d)\n", $x, $y, $r, $g, $b, $r, $g, $b);
    }

    return 0;
}

exit(main($argv));
