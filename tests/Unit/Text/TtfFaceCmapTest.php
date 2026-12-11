<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Text\TtfFace;

/**
 * cmap 的两条查表路径：format 4（BMP 分段表）与 format 12（全 Unicode 区间）。
 *
 * ## 为什么要在测试里手搓一个字体
 *
 * 仓里只有 Noto Sans SC，它走 **format 12**。format 4 的分支（`idDelta` 直算 +
 * `idRangeOffset` 间接跳转）**没有任何真实字体能走到** —— 而它正是查表摊平改动里
 * 最容易算错地址的一段：`rangeOffset` 是相对**本段自己那个槽**的字节偏移，
 * 差一个 2 就整体错位，症状是"字宽全对但某个区段全错"，肉眼看不出来。
 * ⇒ 造一份最小 TTF，把两条分支都钉住。
 *
 * ## 判据必须来自 spec，不能来自实现
 *
 * 期望值按 OpenType 5.2.2 手算后写死（gid 与 advance 都是选定的常数），
 * 不是从当前实现的输出抄回来 —— 否则改错了也照绿。
 */
final class TtfFaceCmapTest extends SmokeTestCase
{
    private string $path = '';

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            unlink($this->path);
        }
        $this->path = '';

        parent::tearDown();
    }

    public function testFormat4DeltaAndRangeOffsetBranches(): void
    {
        $this->path = sys_get_temp_dir() . '/drift-cmap-f4-' . getmypid() . '.ttf';
        file_put_contents($this->path, self::minimalFont());

        $face = TtfFace::fromFile($this->path);
        check('cmap f4 · 最小字体能解析出来', $face instanceof TtfFace, $face === null ? 'null' : 'ok');
        if ($face === null) {
            $this->flushChecks();

            return;
        }

        check(
            'cmap f4 · 行度量取 hhea（0.88 / 0.12）',
            abs($face->metrics()->ascent - 0.88) < 1e-9 && abs($face->metrics()->descent - 0.12) < 1e-9,
            sprintf('%.3f / %.3f', $face->metrics()->ascent, $face->metrics()->descent),
        );

        // seg0：0x41–0x43，idDelta 直算 ⇒ gid 1..3
        $delta = '';
        foreach ([0x41 => 0.6, 0x42 => 0.5, 0x43 => 0.5] as $cp => $expect) {
            $delta .= sprintf(' U+%04X=%s', $cp, $face->hasGlyph($cp) ? '1' : '0');
            check(
                sprintf('cmap f4 · idDelta 段 U+%04X 步进 %.1fem', $cp, $expect),
                abs($face->glyphAdvance($cp) - $expect) < 1e-9,
                (string) $face->glyphAdvance($cp),
            );
        }
        check('cmap f4 · idDelta 段三字都覆盖', $delta === ' U+0041=1 U+0042=1 U+0043=1', $delta);

        // seg1：0x50–0x52，idRangeOffset 间接取 glyphIdArray ⇒ gid 7/8/9
        check(
            'cmap f4 · idRangeOffset 段间接取到 0.7 / 0.8 / 0.9em',
            abs($face->glyphAdvance(0x50) - 0.7) < 1e-9
                && abs($face->glyphAdvance(0x51) - 0.8) < 1e-9
                && abs($face->glyphAdvance(0x52) - 0.9) < 1e-9,
            sprintf('%.1f / %.1f / %.1f', $face->glyphAdvance(0x50), $face->glyphAdvance(0x51), $face->glyphAdvance(0x52)),
        );

        check(
            'cmap f4 · 段外码位不覆盖（0x44 / 0x53）',
            !$face->hasGlyph(0x44) && !$face->hasGlyph(0x53),
            sprintf('0x44=%s 0x53=%s', var_export($face->hasGlyph(0x44), true), var_export($face->hasGlyph(0x53), true)),
        );
        check(
            'cmap f4 · 终止段（0xFFFF）不算覆盖',
            !$face->hasGlyph(0xFFFF),
        );
        check(
            'cmap f4 · 超出 BMP 一律不覆盖（format 4 只覆盖 BMP）',
            !$face->hasGlyph(0x10000) && !$face->hasGlyph(0x1F600),
        );
        check(
            'cmap f4 · 非法码位不炸（负 / 超范围）',
            !$face->hasGlyph(-1) && !$face->hasGlyph(0x110000),
        );

        // 记忆只加速、不改答案：同一码位连问两次必须同值
        check(
            'cmap f4 · 记忆前后答案一致',
            $face->glyphAdvance(0x50) === $face->glyphAdvance(0x50)
                && $face->hasGlyph(0x50) === $face->hasGlyph(0x50),
        );

        $this->flushChecks();
    }

    /**
     * 最小 TTF：head / hhea / hmtx / cmap(3,1 format 4)。
     *
     * 只放 `parse()` 真正读的字段，其余按 spec 填合法值。cmap 三段：
     * `0x41–0x43` 走 idDelta、`0x50–0x52` 走 idRangeOffset、`0xFFFF` 是终止段。
     */
    private static function minimalFont(): string
    {
        $upem = 1000;
        $metrics = 16;

        $head = pack('N', 0x00010000) . pack('N', 0x00010000) . pack('N', 0)
            . pack('N', 0x5F0F3CF5) . pack('n', 0) . pack('n', $upem)
            . str_repeat("\0", 16)                       // created / modified
            . pack('n', 0) . pack('n', 0) . pack('n', $upem) . pack('n', $upem)
            . pack('n', 0) . pack('n', 8) . pack('n', 2) . pack('n', 0) . pack('n', 0);

        $hhea = pack('N', 0x00010000) . pack('n', 880) . pack('n', (-120) & 0xFFFF) . pack('n', 0)
            . pack('n', 900) . pack('n', 0) . pack('n', 0) . pack('n', 900)
            . pack('n', 1) . pack('n', 0) . pack('n', 0) . str_repeat("\0", 8)
            . pack('n', 0) . pack('n', $metrics);

        // gid 0..15 的步进：只有被 cmap 引用的几个给不同值，其余 500
        $advance = [500, 600, 500, 500, 500, 500, 500, 700, 800, 900];
        $hmtx = '';
        for ($gid = 0; $gid < $metrics; $gid++) {
            $hmtx .= pack('n', $advance[$gid] ?? 500) . pack('n', 0);
        }

        // cmap：1 张子表，偏移 12 指向 format 4
        $cmap = pack('n', 0) . pack('n', 1) . pack('n', 3) . pack('n', 1) . pack('N', 12) . self::format4();

        $tables = ['head' => $head, 'hhea' => $hhea, 'hmtx' => $hmtx, 'cmap' => $cmap];

        $count = count($tables);
        $header = pack('N', 0x00010000) . pack('n', $count) . pack('n', 64) . pack('n', 2) . pack('n', 0);

        $records = '';
        $body = '';
        $offset = 12 + 16 * $count;
        foreach ($tables as $tag => $data) {
            $records .= $tag . pack('N', 0) . pack('N', $offset) . pack('N', strlen($data));
            $pad = (4 - strlen($data) % 4) % 4;
            $body .= $data . str_repeat("\0", $pad);
            $offset += strlen($data) + $pad;
        }

        return $header . $records . $body;
    }

    /** format 4 子表：三段，覆盖 idDelta 与 idRangeOffset 两条分支。 */
    private static function format4(): string
    {
        $segCount = 3;
        $segX2 = $segCount * 2;

        $endCodes = [0x43, 0x52, 0xFFFF];
        $startCodes = [0x41, 0x50, 0xFFFF];
        $deltas = [(-64) & 0xFFFF, 0, 1];
        // seg1 的槽到 glyphIdArray 起点相差 (segCount - 1) * 2 = 4 字节
        $rangeOffsets = [0, 4, 0];
        $glyphIds = [7, 8, 9];

        $sub = pack('n', 4) . pack('n', 0) . pack('n', 0) . pack('n', $segX2)
            . pack('n', 4) . pack('n', 1) . pack('n', 2);

        foreach ($endCodes as $v) {
            $sub .= pack('n', $v);
        }
        $sub .= pack('n', 0); // reservedPad
        foreach ($startCodes as $v) {
            $sub .= pack('n', $v);
        }
        foreach ($deltas as $v) {
            $sub .= pack('n', $v);
        }
        foreach ($rangeOffsets as $v) {
            $sub .= pack('n', $v);
        }
        foreach ($glyphIds as $v) {
            $sub .= pack('n', $v);
        }

        return substr_replace($sub, pack('n', strlen($sub)), 2, 2);
    }
}
