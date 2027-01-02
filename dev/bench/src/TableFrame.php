<?php
declare(strict_types=1);

namespace Drift\Bench;

use App\Showcase\Pages\TablePage;
use Drift\App\Application;
use Drift\Platform\Win32\Win32Platform;
use Drift\Rendering\FrameStage;
use Drift\Rendering\SurfaceProfile;
use Drift\Text\FontLocator;
use Drift\Text\TextStyle;
use Drift\Text\TtfFace;
use Drift\Widget\Element;
use Drift\Widget\StatefulElement;
use Drift\Widget\Table\TableState;
use Drift\Widget\Widget;

/**
 * 真机 Table 帧时量具：回答「P1 值不值 / A287 是否触发 / 文本优化有没有省到」。
 *
 * ★ 跑在链接 Skia + HarfBuzz 桥（`drift_text_shape`）+ 真字体的 AOT 产物里；
 *   每次滚动量 TablePage 换窗 400 / 1000px 与窗内 10px 的分段（settle / layout / paint），
 *   端到端计时区间含 `scrollBy()` 输入滚动（与 M3 滚动档同口径，A320），
 *   并单量真机文本塑形 fresh / cached 每格 µs。
 *
 * ★ 无 stdout（GUI 子系统），结果写 `build/table-frame.txt`；由 `build/table-frame.on`
 *   文件开关触发，与 M4 同构、互斥。
 *
 * @internal 量具专用，不进公共 API
 */
final class TableFrameApplication extends Application
{
    public function buildRoot(): Widget
    {
        return (new TablePage())->host();
    }

    public function title(): string
    {
        return 'Drift bench TableFrame';
    }
}

final class TableFrame
{
    private const WIDTH = 1200;

    private const HEIGHT = 800;

    /** 与 P1 探针 / TablePage 口径一致 */
    private const WARMUP = 10;

    /**
     * @return list<string> 报告行
     */
    public static function run(): array
    {
        $lines = [];
        $lines[] = '## TableFrame  真机 Table 帧时（AOT + Skia + HarfBuzz + 真字体）';
        $lines[] = '   ' . \sprintf('drift_text_shape=%s  php=%s',
            \function_exists('drift_text_shape') ? 'yes(HarfBuzz)' : 'no(确定性shaper)',
            \PHP_VERSION);
        $lines[] = '';

        $platform = new Win32Platform();
        $window = $platform->window();
        $handle = $window->createWindow('Drift bench TableFrame', self::WIDTH, self::HEIGHT);
        $window->show($handle);

        $provider = $platform->surface($handle);
        if ($provider === null) {
            $lines[] = '   ✗ 平台没给出渲染表面';

            return $lines;
        }

        $screen = $platform->screen($handle);
        $scale = $screen->scale();
        $surface = $provider->surface();
        $surface->resize(
            (int) \round((float) self::WIDTH * $scale),
            (int) \round((float) self::HEIGHT * $scale),
            $scale,
        );

        $app = new TableFrameApplication();
        $constraints = $screen->viewport();
        $app->attach($surface, $constraints);

        for ($i = 0; $i < self::WARMUP; $i++) {
            $app->frame((float) $i * 16.6667, $constraints);
        }

        $state = self::findTableState($app->root());
        if ($state === null) {
            $lines[] = '   ✗ 没找到 TableState';

            return $lines;
        }

        $lines[] = \sprintf('   dpr %.2f · 物理 %dx%d · 预热 %d 帧',
            $scale,
            (int) \round((float) self::WIDTH * $scale),
            (int) \round((float) self::HEIGHT * $scale),
            self::WARMUP);
        $lines[] = '';

        // ── ① 换窗 / 窗内帧时（真机全链路：settle + layout + paint + present）──
        $lines[] = '   ① 真机换窗帧时（端到端含 scrollBy；每档 3 次滚动取中位，单位 µs）';
        $lines[] = \sprintf('   %-12s %9s %9s %9s %9s %9s %9s',
            '档', '端到端', 'settle', 'layout', 'paint', 'beginFrame', 'present');
        $lines[] = '   ' . \str_repeat('-', 70);

        $clock = 1000.0;
        foreach ([10.0, 400.0, 1000.0, -400.0] as $delta) {
            $end = [];
            $seg = [FrameStage::SETTLE => [], FrameStage::LAYOUT => [],
                FrameStage::PAINT => [], FrameStage::BEGIN_FRAME => [], FrameStage::PRESENT => []];
            for ($k = 0; $k < 3; $k++) {
                $clock += 16.6667;
                SurfaceProfile::$on = true;
                SurfaceProfile::reset();
                $t0 = \hrtime(true);
                // 滚动输入必须在计时区内：生产里它发生在输入派发之后、帧末 settle 之前
                // （与 M3 滚动档同口径；放外面会把每次换窗的滚动成本藏掉）
                $state->scrollBy($delta);
                $app->frame($clock, $constraints);
                $end[] = \hrtime(true) - $t0;
                foreach ($seg as $name => $_) {
                    $seg[$name][] = (int) (SurfaceProfile::$ns[$name] ?? 0);
                }
                SurfaceProfile::$on = false;
            }
            $lines[] = \sprintf('   %-12s %9s %9s %9s %9s %9s %9s',
                \sprintf('%+.0fpx', $delta),
                Stats::us(Stats::median($end)),
                Stats::us(Stats::median($seg[FrameStage::SETTLE])),
                Stats::us(Stats::median($seg[FrameStage::LAYOUT])),
                Stats::us(Stats::median($seg[FrameStage::PAINT])),
                Stats::us(Stats::median($seg[FrameStage::BEGIN_FRAME])),
                Stats::us(Stats::median($seg[FrameStage::PRESENT])),
            );
        }
        // paint 段原语拆分（最近一帧）：看光栅成本落在阴影 / 字形 / 形状
        $lines[] = '   paint 原语（最近一帧，ns / 次数）：' . \json_encode(SurfaceProfile::$ops) . ' ' . \json_encode(SurfaceProfile::$opCalls);
        $lines[] = '';

        // ── ② 真机文本塑形成本（同 P1 探针口径，真实 TablePage 数据）──
        $lines[] = '   ② 真机文本塑形（真实表格 5 列文案，14px，有界宽 200px）';
        $metrics = $app->metrics();
        $style = TextStyle::of(14.0);
        $texts = self::cellTexts();
        $lines[] = \sprintf('   metrics=%s  样本 %d 格',
            \get_class($metrics), \count($texts));

        $fresh = [];
        for ($rep = 0; $rep < 3; $rep++) {
            $metrics->clearCache();
            $t0 = \hrtime(true);
            foreach ($texts as $text) {
                $metrics->layout($text, $style, 200.0);
            }
            $fresh[] = \hrtime(true) - $t0;
        }
        $freshUs = (float) Stats::median($fresh) / 1000.0;

        $cached = [];
        for ($rep = 0; $rep < 3; $rep++) {
            $t0 = \hrtime(true);
            foreach ($texts as $text) {
                $metrics->layout($text, $style, 200.0);
            }
            $cached[] = \hrtime(true) - $t0;
        }
        $cachedUs = (float) Stats::median($cached) / 1000.0;
        $n = \count($texts);

        $lines[] = \sprintf('   fresh   %8.1fus / %d 格 = %6.2fus/格（换窗新行不可省）',
            $freshUs, $n, $freshUs / $n);
        $lines[] = \sprintf('   cached  %8.1fus / %d 格 = %6.2fus/格',
            $cachedUs, $n, $cachedUs / $n);

        // 自证：直调 HarfBuzz 桥，确认返回非空（非回退逐码点）并量单次跨界成本
        $faces = FontLocator::faceFiles();
        if ($faces !== []) {
            $face = TtfFace::fromFile($faces[0][0], [], null, $faces[0][1]);
            if ($face !== null) {
                $key = $face->fontKey();
                $raw = \function_exists('drift_text_shape')
                    ? \drift_text_shape($key, '用户 1', 0, 5, 0, '', '')
                    : '';
                $bytes = \strlen($raw);
                $glyphs = $bytes > 0 ? \intdiv($bytes, 20) : 0;
                $calls = [];
                if ($bytes > 0) {
                    for ($rep = 0; $rep < 3; $rep++) {
                        $t0 = \hrtime(true);
                        \drift_text_shape($key, '用户 1', 0, 5, 0, '', '');
                        $calls[] = \hrtime(true) - $t0;
                    }
                }
                $lines[] = \sprintf(
                    '   桥自证  font=%s  glyphs=%d（%d bytes）  单次桥调用 %s us',
                    \basename($faces[0][0]),
                    $glyphs,
                    $bytes,
                    $calls === [] ? 'n/a' : Stats::us(Stats::median($calls)),
                );
            }
        }
        $lines[] = '';
        $lines[] = '   ★ 优化前基线（解释器 60.2µs/格；真机 60-76µs/格）—— 桥只占 ~1µs，大头在 PHP 侧。';
        $lines[] = '   ★ 60Hz 预算 16700µs / 120Hz 预算 8333µs；A287 触发条件①看换窗是否持续超预算。';

        return $lines;
    }

    /** 遍历元素树找 TableState（公开 API，不用反射） */
    private static function findTableState(?Element $root): ?TableState
    {
        if ($root === null) {
            return null;
        }
        $stack = [$root];
        while ($stack !== []) {
            $el = \array_pop($stack);
            if ($el instanceof StatefulElement && $el->state() instanceof TableState) {
                return $el->state();
            }
            $el->visitChildren(static function (Element $child) use (&$stack): void {
                $stack[] = $child;
            });
        }

        return null;
    }

    /** 造 10 行 × 5 列的真实单元格文案（与 TablePage 的 field/cell 一致） */
    private static function cellTexts(): array
    {
        $rows = \App\Showcase\Models\UserDirectory::seed(10000)->rows();
        $texts = [];
        for ($i = 200; $i < 210; $i++) {
            $row = $rows[$i];
            $texts[] = (string) $row['id'];
            $texts[] = (string) $row['name'];
            $texts[] = (string) $row['email'];
            $texts[] = (string) $row['city'];
            $texts[] = \App\Showcase\Models\UserDirectory::isDisabled((int) $row['id']) ? '停用' : '正常';
        }

        return $texts;
    }
}
