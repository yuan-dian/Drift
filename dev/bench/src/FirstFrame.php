<?php
declare(strict_types=1);

namespace Drift\Bench;

use Drift\App\Application;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Platform\Win32\Win32Platform;
use Drift\Rendering\FrameStage;
use Drift\Rendering\SurfaceProfile;

/**
 * 首帧分解（`build/m4.first.on` 开关，与 M4 同型）：量 attach() 那一帧的各段成本。
 *
 * ★ 为什么单列一档：M4 量的是**稳态第 20 帧之后**的中位，首帧被当预热丢掉了 ——
 *   而冷启动 bench 的 C 面板问的恰恰是首帧（建整棵树 + 首次光栅 + DWM 建合成面）。
 *   两者不是同一个问题，不能拿 M4 的数冒充首帧。
 *
 * ★ 计时窗口 = `attach()` 全程（它内部跑且只跑一帧，见 AppShell::attach）。
 *   `SurfaceProfile::$on` 在 attach **之前**打开，段账本覆盖首帧的
 *   settle / layout / paint / beginFrame / present 与各泵段。
 *
 * ★ 与 M4 一致：`PAINT` 自 A315 起不含 `beginFrame` / `present`（`Frame::run` 扣除式），
 *   两者单列；泵段名单从 `FrameStage::pumpStages()` 派生（不手写，避免拼错段名）。
 *
 * ★ 不改产品代码：文件开关在量具 Runner 里分流，应用侧只开现成的 SurfaceProfile。
 * ★ 平台实现与 M4 逐字同构（直接 new Win32Platform）：量具是编译期单平台产物，
 *   不经过应用的 PlatformFactory 组合根；AOT 下只有编进桥的那一端可达。
 *
 * @internal 量具专用
 */
final class FirstFrame
{
    private const WIDTH = 1280;

    private const HEIGHT = 800;

    /** @return list<string> 报告行 */
    public static function run(): array
    {
        // 启动分段：相对 run 入口的墙钟（ms）。入口绝对时刻写进报告，
        // 外部按进程创建 FILETIME 换算即可得到"进程创建 → run 入口"的运行时初始化段。
        $tEntry = \microtime(true);
        $marks = [];
        $lines = [];
        $lines[] = '## 首帧分解（冷启动 bench · C 面板）';
        $lines[] = '   窗口 ' . self::WIDTH . 'x' . self::HEIGHT . ' 逻辑 · 真实 showcase 根 · attach() 单帧';
        $lines[] = '';

        $platform = new Win32Platform();
        $marks[] = ['new Win32Platform', \microtime(true)];
        $window = $platform->window();
        $handle = $window->createWindow('Drift bench first frame', self::WIDTH, self::HEIGHT);
        $marks[] = ['createWindow', \microtime(true)];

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
        $marks[] = ['surface+resize', \microtime(true)];

        $constraints = $screen->viewport();

        $app = new BenchApplication();
        $marks[] = ['new BenchApplication', \microtime(true)];
        // 首次度量初始化（进程级一次性：字体面解析；系统字体面已懒加载，命名家族 /
        // 缺字回退时才枚举）单独计时，不计入 attach —— 此前它藏在 attach 的未归属里
        // 被误当成"建树"（A322）。
        $tm = \hrtime(true);
        $app->metrics();
        $metricsNs = \hrtime(true) - $tm;
        $marks[] = ['metrics', \microtime(true)];
        SurfaceProfile::$on = true;
        SurfaceProfile::reset();
        $t0 = \hrtime(true);
        try {
            $app->attach($surface, $constraints);
        } finally {
            $total = \hrtime(true) - $t0;
            SurfaceProfile::$on = false;
        }
        $marks[] = ['attach', \microtime(true)];

        // 与生产 WindowSet::open() 同序：attach 跑完首帧才 show，避免把 OS 建窗成本算进 attach。
        $window->show($handle);
        $marks[] = ['show', \microtime(true)];

        // 建树诊断：节点总数 + buildRoot 单独耗时 + 静态导航清单耗时。
        //   建树（buildRoot/createElement/mount）不在任何 FrameStage 里 ⇒ 落在"未归属"。
        $nodes = 0;
        $rootEl = $app->root();
        if ($rootEl !== null) {
            $nodes = M3::countElements($rootEl);
        }
        $probe = new BenchApplication();
        $tb = \hrtime(true);
        $probe->buildRoot();
        $buildRootNs = \hrtime(true) - $tb;
        $tr = \hrtime(true);
        \App\Showcase\Routes\RouteManifest::entries();
        $routeNs = \hrtime(true) - $tr;

        $per = SurfaceProfile::perCall();
        $begin = (int) ($per[FrameStage::BEGIN_FRAME] ?? 0);
        $present = (int) ($per[FrameStage::PRESENT] ?? 0);
        $surfaceSum = $begin + $present;
        // `Frame` 的 PAINT 自 A315 起不含 beginFrame / present ⇒ 这里就是「画」自己，不再二次扣减
        $paintOwn = (int) ($per[FrameStage::PAINT] ?? 0);
        $layout = (int) ($per[FrameStage::LAYOUT] ?? 0);
        $settle = (int) ($per[FrameStage::SETTLE] ?? 0);
        $pumpSum = 0;
        foreach (FrameStage::pumpStages() as $k) {
            $pumpSum += (int) ($per[$k] ?? 0);
        }
        $known = $surfaceSum + $paintOwn + $layout + $settle + $pumpSum;
        $unattributed = \max(0, $total - $known);

        $lines[] = \sprintf('   dpr %.2f · 物理 %dx%d · **首帧（无预热）**',
            $scale,
            (int) \round((float) self::WIDTH * $scale),
            (int) \round((float) self::HEIGHT * $scale));
        // 启动分段：入口墙钟给外部换算"进程创建 → run 入口"（运行时初始化段）用。
        $seg = [];
        $prev = $tEntry;
        foreach ($marks as [$name, $t]) {
            $seg[] = \sprintf('%s %+.1f', $name, ($t - $prev) * 1000.0);
            $prev = $t;
        }
        $lines[] = \sprintf('   入口墙钟 %.3f · 分段(ms，相对上一段): %s',
            $tEntry, \implode(' · ', $seg));
        $lines[] = \sprintf('   节点 %d 个 · buildRoot 单独 %s ms · 路由反射(36 页) %s ms',
            $nodes, Stats::ms($buildRootNs), Stats::ms($routeNs));
        $lines[] = \sprintf('   度量初始化（首次 metrics，进程级）%s ms · 冷启动合计（metrics+attach）%s ms',
            Stats::ms($metricsNs), Stats::ms($metricsNs + $total));
        $lines[] = '';
        $rows = [
            ['端到端(attach)', $total],
            ['  settle', $settle],
            ['  layout', $layout],
            ['  paint(记录+光栅)', $paintOwn],
            ['  beginFrame', $begin],
            ['  present(直贴)', $present],
            ['  各泵+语义', $pumpSum],
            ['  未归属(建树/挂载+帧头尾)', $unattributed],
        ];
        foreach ($rows as [$name, $ns]) {
            $lines[] = \sprintf('   %-22s %10s ms  %6s%%',
                $name, Stats::ms($ns), self::pct($ns, $total));
        }
        $lines[] = '';
        $lines[] = '   paint 段内部（op:* 为跨界+C++光栅，残差为 PHP 遍历/命令构造）';
        $lines[] = '   ' . \str_repeat('-', 56);
        $opSum = 0;
        $opRows = [];
        foreach (SurfaceProfile::$ops as $k => $ns) {
            $opSum += $ns;
            $opRows[] = [(string) $k, $ns];
        }
        \usort($opRows, static fn(array $a, array $b): int => $b[1] <=> $a[1]);
        foreach ($opRows as [$k, $ns]) {
            $lines[] = \sprintf('   %-22s %10s ms  %6s%%',
                '  ' . $k, Stats::ms($ns), self::pct($ns, \max(1, $paintOwn)));
        }
        $lines[] = \sprintf('   %-22s %10s ms  %6s%%',
            '  残差(PHP)', Stats::ms(\max(0, $paintOwn - $opSum)),
            self::pct(\max(0, $paintOwn - $opSum), \max(1, $paintOwn)));
        $lines[] = '   ★ beginFrame / present 自 A315 起由 `Frame::run()` 计时（首帧同样计入，';
        $lines[] = '     与稳态 M4 同口径）；此前恒 0 的旧数据不可比。';
        $lines[] = '   ★ 未归属 = attach 的建树/挂载（buildRoot/createElement/mount + 焦点链等，';
        $lines[] = '     不在任何 FrameStage 段里）；首次度量初始化已单列（含字体面解析，';
        $lines[] = '     系统字体面懒加载：命名家族 / 缺字回退时才枚举）。稳态帧没有它（M4 未归属 <1%）。';
        $lines[] = '';

        return $lines;
    }

    private static function pct(int $part, int $total): string
    {
        if ($total <= 0) {
            return 'n/a';
        }

        return \number_format((float) $part * 100.0 / (float) $total, 1, '.', '');
    }
}
