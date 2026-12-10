<?php
declare(strict_types=1);

namespace Probe\FrameTaxAot {

use Drift\Dev\Bench\Fingerprint;
use Drift\Dev\Bench\FrameTaxApp;
use Drift\Dev\Bench\FrameTaxMeasure;
use Drift\Dev\Bench\ShowcasePages;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\PointerEvent;
use Drift\Layout\RenderButton;
use Drift\Widget\Button;
use Drift\Widget\ButtonVariant;
use Drift\Widget\Column;
use Drift\Widget\Widget;

/**
 * 第 2 道门 —— **帧税三数在 tpc AOT(`-m bin`) 产物里的复量**。
 *
 * ## 它回答的那个问题
 *
 * `DEBT` §28.2 用「12k 全量重排 51ms / 8ms 线 = 6.2×」判「增量布局暂不立项」，
 * 而 §28.7 的诚实边界自己写着：**那是 PHP 解释器 + 软光栅，不是 AOT 生产**。
 * 于是这条裁决的分量取决于一个从未测过的比值 —— **AOT 比解释器快多少**。
 *
 * 实测（DEBT §34）：**AOT 反而慢 1.7–2.7×**。本探针现在跑两档：
 *
 * | 档 | 分母 | 回答什么 |
 * |---|---|---|
 * | **页面档**（27 个真实页） | `examples/showcase` 的 27 页 | 「真实页面还有多少余量」—— 裁决的另一根柱子 |
 * | **合成档**（12k 节点） | 500 / 3000 行的合成树 | 「大树的全量重排到底多贵」 |
 *
 * ## 为什么它是唯一那把尺子
 *
 * 编排在 `Drift\Dev\Bench\FrameTaxMeasure`、页面清单在 `Drift\Dev\Bench\ShowcasePages`。
 * 解释器侧的同名入口（`frame-tax-probe.php`）在 V1 编排层清理时删了 —— 这是**对的**：
 * 帧预算判的是生产产物，而 AOT 比解释器慢 1.7–2.7×（DEBT §34），
 * 拿慢的那一侧判「有没有掉帧」才是保守口径。
 *
 * ★★ 页面档**必须跑在合成段之前**：12k 档内存峰值 >128MB，先跑它会把 PHP 内存池
 *   撑大并打碎，页面段的数字就不再是"进程干净时"的数字。
 *
 * ## 判据
 *
 * | 判据 | 内容 | 能红的真实事故 |
 * |---|---|---|
 * | P① | 扫到 ≥20 页 | 清单被改小，分母缩水 |
 * | P② | 最重页全量重排 ≤ 16.7ms | 真实页面掉出帧预算 |
 * | P③ | 每页暖态全量重排 ≤ 页面打开 | 缓存没生效 |
 * | ~~P④~~ | ~~重建 layout ≥ 全量重排 / 2~~ —— 2026-12-10 **退役**，见下 | — |
 * | P⑤ | 每页 ≥3 节点、合计 ≥1000 | **页面渲染成空**（②是上界，抓不住） |
 * | S① | 大档节点数 ≥ 10000 | 档位没建起来 |
 * | S② | 五数齐全且非零 | 计时没接上 |
 * | S③ | 大档/小档 `us/节点` ∈ [0.5, 2.0] | 某档被污染 |
 * | S④ | 稳态帧 ≤ 8000µs | 固定税失控 |
 * | S⑤ | `layoutRecount ≥ 节点数/2` 且 `walkRecount ≥ 1` | **量具退化成量早退** |
 *
 * ★ **P④ 退役**（2026-12-10）：它守的是「layout 还没变增量」，而 `9abcea88`
 *   （盒按配置判等复用）之后**已经变了** —— 27 页里 8 页重建不重排、其余照旧，
 *   两个方向都不成立。问题由裁决 A6 的改写作答，判据不留装饰。
 *
 * ★ **S⑤ 用次数不用 us**：`us/节点` 是机器相关的，跨档比值又是自归一化的 ——
 *   两边一起退化就恒绿，2026-11-21～12-10 那次正是这么漏掉的（`RenderBox::layout()`
 *   加了「未标脏 + 约束相同 ⇒ O(1)」，`layoutUs` 从 10ms 掉到 0.2µs，S③ 照绿）。
 *   `Pipeline::layoutCount()` 增量是绝对次数，与机器无关，早退时**就是 0**。
 *
 * ★ **故意缺一条**：解释器的 `--pages` ⑤（清单 == 磁盘）这边**做不了** ——
 *   它要 `ReflectionClass` 造任意类，而 AOT 是静态编译。那一侧有、这一侧没有，
 *   是分工不是遗漏：清单是本探针的**输入**，它的正确性只能在能反射的那一侧验。
 */

final class Fit
{
    public static int $pass = 0;
    public static int $fail = 0;
}

function say(string $msg): void
{
    echo $msg . "\n";
    \flush();
}

function ok(string $tag, string $msg): void
{
    Fit::$pass++;
    say('[PASS] ' . $tag . ' ' . $msg);
}

function bad(string $tag, string $msg): void
{
    Fit::$fail++;
    say('[FAIL] ' . $tag . ' ' . $msg);
}

/**
 * 按下态段：**同一段指针序列在 AOT 与解释器下各跑一遍，逐帧对状态位与像素**。
 *
 * ★ 为什么需要它：`tools/probe-press.py` 在真机上抓到的现象是「第一次按下正常，
 *   第二次按下之后按钮永久不再响应」—— 而同一段序列在解释器里（单测）完全正常。
 *   ⇒ 要么是 AOT 的语义差异，要么是探针的操作序列问题。两边必须能**逐帧对表**，
 *   才能说清是哪一种。
 *
 * ★ 判据只有一条：**状态下标**（`pressed/hover` + 画布像素亮度）在两侧逐行相同。
 *   峰值/布局数字一概不判 —— 这一段不量性能。
 */
function pressSection(): void
{
    $tight = BoxConstraints::tight(new Size(240.0, 120.0));
    $app = new FrameTaxApp(static function (): Widget {
        return Column::make()->paddingAll(20.0)->children([
            Button::make('按下我')->variant(ButtonVariant::Default),
        ]);
    });
    $probe = new SurfaceProbe();
    $probe->resize(240, 120, 1.0);
    $app->attach($probe, $tight);
    $app->frame(0.0, $tight);

    $box = $app->root()?->findBoxOf(RenderButton::class);
    if (!$box instanceof RenderButton) {
        bad('R①', '按钮盒没找到');

        return;
    }

    // 采样点在按钮内部靠上（避开中间文字）：padding 20 + 按钮高 ~36 ⇒ (60, 30) 附近
    $clock = 1000.0;
    $row = static function (string $label) use ($app, $probe, $box, $tight, &$clock): void {
        // 收口：40 帧 × 16ms，任何斜坡都走完
        for ($i = 1; $i <= 40; $i++) {
            $app->frame($clock + $i * 16.0, $tight);
        }
        $clock += 640.0;

        $raster = $probe->raster();
        $c = $raster?->pixelAt(60, 30);
        $rgb = $c === null ? 'null' : ((string) $c->r) . ',' . ((string) $c->g) . ',' . ((string) $c->b);

        say(\sprintf(
            '%-10s pressed=%d hover=%d press=%.3f hoverP=%.3f rgb=%s',
            $label,
            $box->pressed() ? 1 : 0,
            $box->hovered() ? 1 : 0,
            $box->pressProgress(),
            $box->hoverProgress(),
            $rgb,
        ));
    };

    say('=== 按下态序列（与 `php tools/press-sequence.php` 应逐行相同）===');
    $row('init');
    $app->dispatchInput(PointerEvent::move(40.0, 30.0));
    $row('move');
    $app->dispatchInput(PointerEvent::down(40.0, 30.0));
    $row('down1');
    $app->dispatchInput(PointerEvent::up(40.0, 30.0));
    $row('up1');
    $app->dispatchInput(PointerEvent::down(40.0, 30.0));
    $row('down2');
    $app->dispatchInput(PointerEvent::up(40.0, 30.0));
    $row('up2');
    $app->dispatchInput(PointerEvent::move(200.0, 100.0));
    $row('away');
    $app->dispatchInput(PointerEvent::move(40.0, 30.0));
    $row('back');
}

/**
 * 页面档：27 个真实 showcase 页，逐页量「打开 / 稳态 / 全量重排 / 走查 / 重建帧」。
 */
function pagesSection(): void
{
    /**
     * 帧预算（60fps）。判据 P② 的唯一阈值 —— 它不是"机器速度"，是**产品要求**。
     */
    $budgetUs = 16700.0;
    /** 50 帧：与历史读数同口径，横向对比才对得上 */
    $frames = 50;

    say('=== 页面档：27 个真实 showcase 页（清单 ShowcasePages）===');

    $names = ShowcasePages::names();
    $rows = [];
    foreach ($names as $name) {
        $rows[] = FrameTaxMeasure::run(
            $name,
            static function () use ($name): Widget {
                return ShowcasePages::make($name);
            },
            1200.0,
            800.0,
            $frames,
        );
    }

    // 按全量重排降序 —— 最重的排最前，P② 只看第一行。
    // ★ 用插入排序而不是 `usort`：27 个元素，零依赖；闭包作比较器在 AOT 下没先例。
    $n = \count($rows);
    for ($i = 1; $i < $n; $i++) {
        $cur = $rows[$i];
        $j = $i - 1;
        while ($j >= 0 && (float) $rows[$j]['layoutUs'] < (float) $cur['layoutUs']) {
            $rows[$j + 1] = $rows[$j];
            $j--;
        }
        $rows[$j + 1] = $cur;
    }

    \printf(
        "%-18s %5s %11s %22s %11s %11s\n",
        'page',
        '节点',
        '打开(us)',
        '重建帧 settle/layout/paint',
        '稳态(us)',
        '全量重排(us)',
    );
    foreach ($rows as $r) {
        \printf(
            "%-18s %5d %11.1f %22s %11.1f %11.1f\n",
            (string) $r['label'],
            (int) $r['nodes'],
            (float) $r['coldUs'],
            \sprintf(
                '%d/%d/%d',
                (int) $r['rebuild']['settle'],
                (int) $r['rebuild']['layout'],
                (int) $r['rebuild']['paint'],
            ),
            (float) $r['perFrameUs'],
            (float) $r['layoutUs'],
        );
    }

    $worst = $n > 0 ? $rows[0] : null;
    if ($worst !== null) {
        say('');
        \printf(
            "最重页（按全量重排）：%s —— %.1fus，占 16.7ms 预算的 %.1f%%\n",
            (string) $worst['label'],
            (float) $worst['layoutUs'],
            100.0 * (float) $worst['layoutUs'] / $budgetUs,
        );
        // ★ 误差棒：AOT 与解释器两边都印同一格式（`Samples::text()`），
        //   否则"两边数字对不上"里有一半是格式差（§37.5 ② 的老账）。
        \printf("  它的重排: %s\n", (string) ($worst['layoutText'] ?? ''));
    }
    say('');

    // P① 页数（分母没缩水）
    if ($n >= 20) {
        ok('P①', '扫到 ' . (string) $n . ' 页（≥20）');
    } else {
        bad('P①', '只有 ' . (string) $n . ' 页 —— 分母缩水了');
    }

    // P② 最重页 ≤ 帧预算（产品要求，不是机器速度）
    if ($worst !== null) {
        $layout = (float) $worst['layoutUs'];
        if ($layout <= $budgetUs) {
            ok('P②', '最重页全量重排 ' . \sprintf('%.1f', $layout) . 'us ≤ 16.7ms 预算（余量 '
                . \sprintf('%.1f', $budgetUs / $layout) . '×）');
        } else {
            bad('P②', '最重页全量重排 ' . \sprintf('%.1f', $layout) . 'us > 16.7ms 预算 —— 真实页掉帧');
        }
    } else {
        bad('P②', '没有可判的页');
    }

    // P③ 暖 ≤ 冷 / P⑤ 节点自证 —— 一趟遍历收齐
    $warmBad = '';
    $empty = '';
    $sumNodes = 0;
    foreach ($rows as $r) {
        $label = (string) $r['label'];
        $layout = (float) $r['layoutUs'];
        $cold = (float) $r['coldUs'];
        $nodes = (int) $r['nodes'];
        $sumNodes += $nodes;

        if ($layout > $cold) {
            $warmBad .= ' ' . $label . '(暖' . \sprintf('%.1f', $layout) . ' > 冷' . \sprintf('%.1f', $cold) . ')';
        }
        if ($nodes < 3) {
            $empty .= ' ' . $label . '(' . (string) $nodes . ')';
        }
    }

    if ($warmBad === '') {
        ok('P③', '每页全量重排 ≤ 页面打开（暖缓存生效）');
    } else {
        bad('P③', '暖比冷还贵：' . $warmBad);
    }

    // P⑤ 页面真的建起来了。★ 其余判据没有一条管这个：页面渲染成空 ⇒ 节点少
    //   ⇒ P② 反而**更绿**（上界判据）、P③ 是比值照绿。下界取「合计 1000」：当前
    //   2208，留 55% 余量 —— 抓得住"大面积变空"，容得下单页改版。
    if ($empty === '' && $sumNodes >= 1000) {
        ok('P⑤', '每页 ≥3 节点、合计 ' . (string) $sumNodes . ' 节点（≥1000）—— 页面真的建起来了');
    } else {
        bad('P⑤', '页面没建起来：合计 ' . (string) $sumNodes . ' 节点（<1000）' . $empty);
    }

    say('  （解释器侧的 ⑤「清单==磁盘」这一侧做不了：要 ReflectionClass，AOT 是静态编译）');
    say('');
}

/**
 * 合成档：500 / 3000 行 ≡ 2k / 12k 节点。
 */
function syntheticSection(): void
{
    say('=== 合成档：2k / 12k 节点（400×300 视口）===');

    $sizes = [500, 3000];
    $frames = 30;

    /** @var array<int, array<string, mixed>> */
    $got = [];
    foreach ($sizes as $rows) {
        $got[$rows] = FrameTaxMeasure::run(
            (string) $rows,
            FrameTaxMeasure::syntheticRoot($rows),
            400.0,
            300.0,
            $frames,
        );
    }

    \printf(
        "%6s %8s %12s %13s %13s %13s %10s %6s %5s\n",
        'rows',
        'nodes',
        'cold(us)',
        'perFrame(us)',
        'layout(us)',
        'walk(us)',
        'us/node',
        'paint',
        'skip',
    );
    foreach ($sizes as $rows) {
        $r = $got[$rows];
        \printf(
            "%6d %8d %12.1f %13.1f %13.1f %13.1f %10.3f %6d %5d\n",
            $rows,
            (int) $r['nodes'],
            (float) $r['coldUs'],
            (float) $r['perFrameUs'],
            (float) $r['layoutUs'],
            (float) $r['walkUs'],
            (float) $r['perNodeUs'],
            (int) $r['paint'],
            (int) $r['skip'],
        );
        \printf("       全量重排: %s（重算 %d 盒）\n", (string) ($r['layoutText'] ?? ''), (int) $r['layoutRecount']);
        \printf("       走查: %s（重算 %d 盒）\n", (string) ($r['walkText'] ?? ''), (int) $r['walkRecount']);
        // ★ 稳态帧的分布是**双峰**的（GC 批量发生 ⇒ 连着好几帧都慢），
        //   只印中位会让人以为"每帧就是 20µs"。见 `FrameTaxMeasure` ② 的注。
        \printf("       稳态: %s\n", (string) ($r['perFrameText'] ?? ''));
        \printf(
            "       重建帧: settle %d / layout %d / paint %d us（合计 %s us）\n",
            (int) $r['rebuild']['settle'],
            (int) $r['rebuild']['layout'],
            (int) $r['rebuild']['paint'],
            (string) $r['rebuildUs'],
        );
        \printf("       版本: %s\n", (string) $r['delta']);
    }

    $small = $got[500];
    $big = $got[3000];

    if ((float) $small['perNodeUs'] > 0.0) {
        \printf(
            "       ↗ 每行: layout +%.3f us/行, 归一化 %.3f×\n",
            ((float) $big['perNodeUs'] - (float) $small['perNodeUs']),
            (float) $big['perNodeUs'] / (float) $small['perNodeUs'],
        );
    }
    say('');

    // S① 大档真的建起来了
    if ((int) $big['nodes'] >= 10000) {
        ok('S①', '大档真建起来了：' . (string) $big['nodes'] . ' 节点（≥10000）');
    } else {
        bad('S①', '大档只有 ' . (string) $big['nodes'] . ' 节点 —— 档位没建起来');
    }

    // S② 五数齐全且非零
    $cold = (float) $big['coldUs'];
    $steady = (float) $big['perFrameUs'];
    $full = (float) $big['layoutUs'];
    $walk = (float) $big['walkUs'];
    $rebuildLayout = (float) $big['rebuild']['layout'];
    if ($cold > 0.0 && $steady > 0.0 && $full > 0.0 && $walk > 0.0 && $rebuildLayout > 0.0) {
        ok('S②', '五数齐全且非零：冷 ' . (string) $cold . ' / 稳态 ' . (string) $steady
            . ' / 全量 ' . (string) $full . ' / 走查 ' . (string) $walk
            . ' / 重建 layout ' . (string) $rebuildLayout . ' us');
    } else {
        bad('S②', '有数为零：冷=' . (string) $cold . ' 稳态=' . (string) $steady
            . ' 全量=' . (string) $full . ' 走查=' . (string) $walk . ' 重建=' . (string) $rebuildLayout);
    }

    // S③ 归一化自洽
    $ratio = (float) $small['perNodeUs'] > 0.0
        ? (float) $big['perNodeUs'] / (float) $small['perNodeUs']
        : 0.0;
    if ($ratio >= 0.5 && $ratio <= 2.0) {
        ok('S③', '归一化自洽：' . \sprintf('%.3f', (float) $big['perNodeUs']) . ' / '
            . \sprintf('%.3f', (float) $small['perNodeUs']) . ' us每节点 = '
            . \sprintf('%.2f', $ratio) . '×（容许 0.5–2.0）');
    } else {
        bad('S③', '归一化不自洽：' . \sprintf('%.2f', $ratio) . '× —— 某档被污染了');
    }

    // S④ 稳态帧（产品要求，不是机器速度）
    if ($steady <= 8000.0) {
        ok('S④', '稳态帧 ' . \sprintf('%.1f', $steady) . 'us ≤ 8000us（8ms 产品要求）');
    } else {
        bad('S④', '稳态帧 ' . \sprintf('%.1f', $steady) . 'us > 8000us —— 固定税失控');
    }

    // S⑤ 量具真的在量重排。**2026-11-21～12-10 那次回归正是这条缺位**：
    //   `RenderBox::layout()` 加了「未标脏 + 约束相同 ⇒ O(1)」，而 ② 段还在干净树上量，
    //   `layoutUs` 掉到 0.2µs，S③ 的比值判据两边一起绿，谁都没红。
    //   次数是精确的、与机器无关：早退时是 0，全量重排应≈盒数（实测 12002/12003）。
    $fullRecount = (int) $big['layoutRecount'];
    $walkRecount = (int) $big['walkRecount'];
    $needRecount = \intdiv((int) $big['nodes'], 2);
    if ($fullRecount >= $needRecount && $walkRecount >= 1) {
        ok('S⑤', '重排真的跑了：全量重算 ' . (string) $fullRecount . ' 盒（≥' . (string) $needRecount
            . '）、走查重算 ' . (string) $walkRecount . ' 盒');
    } else {
        bad('S⑤', '量的是早退不是重排：全量重算 ' . (string) $fullRecount . ' 盒（应 ≥'
            . (string) $needRecount . '）、走查重算 ' . (string) $walkRecount . ' 盒（应 ≥1）');
    }

    say('');
}

/**
 * 指纹段：27 页 × **两个通道**（几何 / 绘制），与解释器侧逐行相同。
 *
 * ★ 为什么这一段比性能段更重要：2026-11-04 的微基准顺带撞到 tpc 的语义 bug ——
 *   **`int / int` 被编译成整数除法**（`7 / 2 === 3`）。截断是**静默**的：
 *   不崩、不报错，只是数值偏一点。性能慢 2× 是"可接受"，算错数值是"不可用"。
 *   ⇒ AOT 能不能上线的第一条件是**数值等价**，不是快。
 *
 * ★ 两个通道补的是不同的盲区（2026-11-05）：
 *   - `geom`：`RenderBox` 的宽/高/位置 —— 布局算对了吗
 *   - `paint`：命令流的 op 与每个操作数 —— 画对了吗（颜色 / 画笔 / 裁剪 / 文字排版内部）
 *   几何看不见颜色与文字内部，而 `int/int` 落在那里时几何树一个字节都不会变。
 *
 * ★ 输出带 tab，但**别手工 diff** —— 判据在 `tools/aot-equivalence.php`：
 *   它跑两侧、逐页比、红了自动归因 + 定位，退出码说话（`DEBT` §37/§38）。
 *   `bash build.sh` 末尾已经自动接上。这里的原始输出只给人和脚本取数用。
 */
function fingerprintSection(): void
{
    // ★ 单页明细（定位用）：`FP_PAGE=AspectPage FP_CHANNEL=paint PROBE_SECTION=fingerprint ...`
    //   指纹说"这页不一样"，明细才说"从哪一条/哪一层开始不一样"。
    //   `GEOM_PAGE` 是旧名，留着不删：文档里到处是它，改名的收益抵不过一次误读。
    $page = \getenv('FP_PAGE');
    if ($page === false || $page === '') {
        $page = \getenv('GEOM_PAGE');
    }
    if ($page !== false && $page !== '') {
        $ch = \getenv('FP_CHANNEL');
        $ch = $ch === Fingerprint::PAINT ? Fingerprint::PAINT : Fingerprint::GEOM;

        $lines = Fingerprint::detail($ch, $page);
        if ($lines === []) {
            say('这一页没建出内容：' . $page . '（通道 ' . $ch . '，或页面名拼错）');
            \exit(2);
        }
        foreach ($lines as $line) {
            say($line);
        }

        return;
    }

    $snap = Fingerprint::snapshot();
    $geom = $snap[Fingerprint::GEOM];
    $paint = $snap[Fingerprint::PAINT];

    say('=== 指纹：27 页 × 2 通道（与 tools/fingerprint.php 应逐行相同）===');
    foreach ($geom as $r) {
        say(Fingerprint::row(Fingerprint::GEOM, $r));
    }
    foreach ($paint as $r) {
        say(Fingerprint::row(Fingerprint::PAINT, $r));
    }
    say('--- geom ' . (string) \count($geom) . ' 页 / paint ' . (string) \count($paint) . ' 页 ---');
    say('');

    // ★ 三条都是**下界/覆盖**判据，不是精确值：硬编码精确数会让"正常改一页"
    //   天天红，红久了就没人看（§36.8 的教训）。
    //   ★ 不用 `[$a,$b,$c] = ...` 解构：数组解构在 tpc 下没有先例，而这段要进 AOT。
    $b = Fingerprint::bound(Fingerprint::GEOM);
    $geomTotal = 0;
    foreach ($geom as $r) {
        $geomTotal += (int) $r[$b[0]];
    }
    if ($geomTotal >= $b[1]) {
        ok('G①', 'RenderBox ' . $b[2] . '合计 ' . (string) $geomTotal . '（≥' . (string) $b[1] . '，页面真建起来了）');
    } else {
        bad('G①', 'RenderBox ' . $b[2] . '合计 ' . (string) $geomTotal . ' < ' . (string) $b[1] . '（页面渲染成空或清单缩水）');
    }

    $b = Fingerprint::bound(Fingerprint::PAINT);
    $paintTotal = 0;
    foreach ($paint as $r) {
        $paintTotal += (int) $r[$b[0]];
    }
    if ($paintTotal >= $b[1]) {
        ok('G②', $b[2] . '合计 ' . (string) $paintTotal . '（≥' . (string) $b[1] . '，真画了东西）');
    } else {
        bad('G②', $b[2] . '合计 ' . (string) $paintTotal . ' < ' . (string) $b[1] . '（命令流是空的或有命令没落笔）');
    }

    // ★ 覆盖自证：未知槽类型时两侧都会序列化成 `?类名`，指纹**仍然相等**——
    //   判据静默地少覆盖一类命令，而报告全绿。这是"绿了其实没验"，比红更难发现。
    $unknown = Fingerprint::unknownTypes();
    if ($unknown === []) {
        ok('G③', '槽类型全部已知（7 类值对象 + 标量，无静默降级）');
    } else {
        bad('G③', '有槽类型没序列化：' . \implode('、', $unknown) . ' —— 指纹对它们是瞎的，去补 PaintFingerprint::arg()');
    }
}

function main(): void
{
    // ★ AOT 产物的默认 `memory_limit` 是 128MB，而解释器那边跑 `--scale` 时是 `-1`
    //   （无限制）—— **不把它对齐，两把尺子量的就不是同一件事**：
    //   12k 档在 AOT 下会直接 OOM（软光栅的 DisplayList + 12k 个 `php::Var` 装箱）。
    //   这个数不是"框架要 1GB"，是"12k 节点 + 软光栅要 >128MB"，本身就是个数据点。
    @\ini_set('memory_limit', '1024M');

    // ★★ 段选择（`PROBE_SECTION=pages|synthetic|fingerprint`，或第一个命令行参数）。
    //   **不带 = 两段都跑，页面段在前** —— 那是"自洽判据"模式。
    //   要拿**能与历史对表的绝对值**，必须**一段一进程**：
    //   实测同一进程里先跑页面档，合成档 layout 从 88.4ms 涨到 104.1ms（**+18%**），
    //   原因是前一段把 PHP 内存池撑大/打碎了。这不是 AOT 的特性，是"进程历史"的污染。
    //   ⇒ 量具版的 fork：解释器那边本来就是两条命令、两个进程，这边也必须是。
    $mode = 'all';
    $env = \getenv('PROBE_SECTION');
    if ($env === 'pages' || $env === 'synthetic' || $env === 'fingerprint' || $env === 'geom' || $env === 'press') {
        // `geom` 是旧名（那时指纹只有几何一个通道）—— 映射到同一段，不让旧命令失效
        $mode = $env === 'geom' ? 'fingerprint' : $env;
    }

    say('=== 第 2 道门：帧税三数 on tpc AOT (-m bin) ===');
    say('php=' . \PHP_VERSION . '  口径=tpc AOT + 软光栅（SurfaceProbe / DisplayList）');
    say('memory_limit=' . (string) \ini_get('memory_limit'));
    say('mode=' . $mode);
    say('');

    // ★ 两段都跑时顺序不能反：页面档要"进程干净"，12k 档的内存峰值会污染它。
    //   （要绝对值的场合用 `PROBE_SECTION` 分开跑，别依赖这个顺序。）
    // ★ `fingerprint` 段不进 `all`：它不出性能数字，只出一份可 diff 的指纹表。
    if ($mode === 'fingerprint') {
        fingerprintSection();
        \exit(Fit::$fail > 0 ? 1 : 0);
    }
    if ($mode === 'press') {
        pressSection();
        \exit(Fit::$fail > 0 ? 1 : 0);
    }
    if ($mode === 'all' || $mode === 'pages') {
        pagesSection();
    }
    if ($mode === 'all' || $mode === 'synthetic') {
        syntheticSection();
    }

    say('--- 汇总：PASS ' . (string) Fit::$pass . ' / FAIL ' . (string) Fit::$fail . ' ---');

    if (Fit::$fail > 0) {
        \exit(1);
    }
}

}

/**
 * ★ Embed SAPI 要求**全局** `main()`（`probes/fiber_scope` 踩过同一条）：
 *   把实现放在命名空间里、只在这里开一个全局入口 —— 否则 tpc 报
 *   `The Embed SAPI requires a global main() function`。
 */
namespace {
    /**
     * 壳函数替身。真实实现在 `cpp-src/drift_win32.cc`，而本探针**不链接 `cpp-src`**
     * （只要布局/渲染，不要窗口）。解释器侧同一个 stub 在 `tools/autoload.php`，
     * 返回值也一致：**`1` 而不是 `0`** —— `0` 表示"未挂载"，`Application` 拿它当
     * "还没 attach" 的哨兵，用它顶替会让 UI 线程断言静默失效。
     *
     * ★ 探针是单线程的，"UI 线程"就是当前线程 ⇒ 固定非零值即可。
     */
    function drift_thread_id(): int
    {
        return 1;
    }

    function main(): void
    {
        \Probe\FrameTaxAot\main();
    }
}
