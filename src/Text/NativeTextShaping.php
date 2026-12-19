<?php
declare(strict_types=1);

namespace Drift\Text;

use Drift\Geometry\TextDirection;

/**
 * 整形端口的 AOT 实现：调 `drift_text_shape()`（HarfBuzz 桥）。
 *
 * ★ 解释器面没有桥函数 ⇒ 返回空数组，调用方退回逐码点（`function_exists` 判一次）。
 * ★ 桥返回二进制：每字形 20 字节 `[glyphId u32][cluster u32][advance i32][offsetX i32][offsetY i32]`。
 *
 * @api
 */
final class NativeTextShaping implements TextShapingPort
{
    public function shape(
        string $fontKey,
        string $text,
        int $start,
        int $length,
        TextDirection $direction,
    ): array {
        if (!\function_exists('drift_text_shape')) {
            return [];
        }
        $raw = drift_text_shape($fontKey, $text, $start, $length, $direction->isRtl() ? 1 : 0);
        $bytes = \strlen($raw);
        if ($bytes === 0 || $bytes % 20 !== 0) {
            return [];
        }
        $count = \intdiv($bytes, 20);
        $glyphs = [];
        for ($i = 0; $i < $count; ++$i) {
            $v = \unpack('Vgid/Vcluster/ladv/loffx/loffy', \substr($raw, $i * 20, 20));
            if ($v === false) {
                return [];
            }
            $glyphs[] = new ShapedGlyph(
                (int)$v['gid'],
                (int)$v['cluster'],
                (int)$v['adv'],
                (int)$v['offx'],
                (int)$v['offy'],
            );
        }
        return $glyphs;
    }
}
