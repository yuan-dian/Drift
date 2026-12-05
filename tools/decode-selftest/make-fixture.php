#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 生成 `fixtures/rgb-bands.png`：一条**手写期望值**的色带图。
 *
 * 为什么需要它：`decode-selftest` 原来的 6 条判据都是"同一张图的两个尺寸互相比"，
 * 只比得出"一致 / 不一致"，比不出"颜色是谁"。所以 R/B 互换能让 6 条全绿 ——
 * 真机就是这样把蓝色当成暖白送到屏幕上的。
 *
 * 这张图的期望值是**写死的**（红色带必须是红），与任何解码器无关：
 *
 *     带 0  红色   #FF0000
 *     带 1  绿色   #00FF00
 *     带 2  蓝色   #0000FF
 *     带 3  中灰   #808080     ← 顺带钉住 16 位 -> 8 位 的取值（0x8080 -> 128）
 *
 * 几何：64x64、16 位 RGB、每条带 16 行 ⇒ 缩到 32 宽后每条带仍有 8 行，
 * 在带中央取样时**不会**被插值混到邻带的颜色。
 *
 * ```
 * php tools/decode-selftest/make-fixture.php
 * ```
 *
 * ★ 产物已入库，本脚本只在"要改期望值"时重跑；重跑后必须逐字节比对
 *   旧图 —— 变了就是 golden 变了，得连同 `selftest.cc` 的期望表一起改。
 */

const FIXTURE_W = 64;
const FIXTURE_H = 64;
const FIXTURE_BAND = 16;

/** @var list<array{0: int, 1: int, 2: int}> 16 位 R/G/B，与 `selftest.cc` 的期望表同源 */
const FIXTURE_BANDS = [
    [0xFFFF, 0x0000, 0x0000],
    [0x0000, 0xFFFF, 0x0000],
    [0x0000, 0x0000, 0xFFFF],
    [0x8080, 0x8080, 0x8080],
];

function fixture_chunk(string $type, string $body): string
{
    return \pack('N', \strlen($body)) . $type . $body . \pack('N', \crc32($type . $body));
}

function main(): int
{
    $rows = '';
    for ($y = 0; $y < FIXTURE_H; ++$y) {
        $band = FIXTURE_BANDS[\min(\intdiv($y, FIXTURE_BAND), \count(FIXTURE_BANDS) - 1)];
        $rows .= "\x00" . \str_repeat(\pack('n3', $band[0], $band[1], $band[2]), FIXTURE_W);
    }

    $png = "\x89PNG\r\n\x1a\n"
        . fixture_chunk('IHDR', \pack('NNCCCCC', FIXTURE_W, FIXTURE_H, 16, 2, 0, 0, 0))
        . fixture_chunk('IDAT', \gzcompress($rows, 9))
        . fixture_chunk('IEND', '');

    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures';
    if (!\is_dir($dir) && !\mkdir($dir, 0777, true) && !\is_dir($dir)) {
        \fwrite(STDERR, "建不出目录 {$dir}\n");

        return 1;
    }

    $out = $dir . DIRECTORY_SEPARATOR . 'rgb-bands.png';
    \file_put_contents($out, $png);
    \printf("%s  %d bytes  %dx%d 16-bit RGB\n", $out, \strlen($png), FIXTURE_W, FIXTURE_H);

    return 0;
}

exit(main());
