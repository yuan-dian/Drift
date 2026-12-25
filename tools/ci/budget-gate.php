<?php
declare(strict_types=1);

/**
 * 性能与包体预算门（软门，只锁机器无关量）。
 *
 * ## 为什么没有墙钟阈值
 *
 * 帧时 p95 / layout µs 跨机器、跨进程、跨 AOT 与解释器波动很大（实测 AOT ≈ 解释器
 * 2.3×、同进程全量重排两轮中位在 43–53ms 之间跳）。把它写进硬阈值只会制造 flaky，
 * 因此墙钟只留在 `tools/Bench/*` 与 `probes/frame_tax_aot` 里观测，不进本门。
 *
 * ## 本门锁什么（同一份源码在任何 CPU 上逐值相同）
 *
 * ① idle 不变量：不脏帧连续 12 帧，重建 / 布局 / 绘制 / settle 的**执行次数**增量
 *    必须为 0，跳过次数增量必须为 12 —— 咬「空闲帧空转 / 空画 / 空推语义」。
 * ② 结构规模：固定合成树各档的节点数、盒数、全量重排次数 —— 咬「树变重 / 每节点
 *    开销变大 / 布局早退或重复」。
 * ③ 体积代理：`src/` PHP 与 `cpp-src/` C++ 的字节数与文件数 —— AOT 无死码消除，
 *    exe 增长主要来自新增类与元数据，源码体积是零构建成本的单调代理；真实包体 MB
 *    由 `tools/ci/aot-package-files.php --json --max-mb / --baseline` 在 CI 打包段守。
 *
 * 三组都是**精确比对**（与 `tests/Verify/baseline/ir.txt`、`api-surface.json` 同纪律）：
 * 有意演进（含优化导致数字下降）须显式 `--update` 重录并 review 差异，避免基线悄悄
 * 落后于实现、把门熬成失明。基线住 `tests/Verify/baseline/budget.json`。
 *
 * 用法：php tools/ci/budget-gate.php [--check | --update] [--json]
 *   0 = 符合基线，1 = 回归 / 漂移，2 = 参数错或基线缺失
 */

/**
 * 基线 schema 版本：字段口径变化时递增，旧基线拒绝比对（避免拿旧键当新键静默放行）。
 */
const BUDGET_GATE_VERSION = 1;

/** 不脏帧的采样帧数（idle 不变量写死真值用） */
const BUDGET_GATE_IDLE_FRAMES = 12;

/** 合成树档位（行数）—— 树形状是历史读数的一部分，改这里等于让基线作废。 */
const BUDGET_GATE_ROWS = [10, 40];

function budgetGateRoot(): string
{
    return \dirname(__DIR__, 2);
}

function budgetGateBaselinePath(): string
{
    return budgetGateRoot() . '/tests/Verify/baseline/budget.json';
}

/**
 * 递归统计目录里指定扩展名的文件数与总字节数（确定性、与机器无关）。
 *
 * ★ 行尾归一（CRLF / CR → LF）后再计字节：`.gitattributes` 只对部分扩展名钉了
 *   `eol=lf`，Windows 上 `core.autocrlf=true` 会把其余文本检出成 CRLF，直接数
 *   `filesize()` 会让同一份源码在 Windows / Linux / macOS 上得到不同字节数 ⇒ 门必
 *   flaky。归一后三平台逐值相同，数的仍是真实源码字节（不含行尾平台差）。
 *
 * @param list<string> $extensions
 * @return array{files: int, bytes: int}
 */
function budgetGateFootprint(string $dir, array $extensions): array
{
    $files = 0;
    $bytes = 0;
    if (!\is_dir($dir)) {
        return ['files' => 0, 'bytes' => 0];
    }
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
    foreach ($it as $f) {
        if (!$f->isFile() || !\in_array($f->getExtension(), $extensions, true)) {
            continue;
        }
        $files++;
        $text = (string) \file_get_contents($f->getPathname());
        $bytes += \strlen(\str_replace(["\r\n", "\r"], "\n", $text));
    }

    return ['files' => $files, 'bytes' => $bytes];
}

/**
 * 采集全部机器无关量（纯采集，不做任何比对）。
 *
 * @return array<string, mixed>
 */
function budgetGateCollect(string $root): array
{
    require_once $root . '/tools/autoload.php';

    $tight = \Drift\Geometry\BoxConstraints::tight(new \Drift\Geometry\Size(1200.0, 800.0));

    // ① idle 不变量：固定 10 行树，attach 后连续跑 12 个不脏帧。
    $idleApp = new \Drift\Dev\Bench\FrameTaxApp(\Drift\Dev\Bench\FrameTaxMeasure::syntheticRoot(10));
    $idleSurface = new \Drift\Dev\Smoke\Frame\SurfaceProbe();
    $idleSurface->resize(1200, 800, 1.0);
    $idleApp->attach($idleSurface, $tight);
    $idlePipe = $idleApp->pipeline();
    $before = [
        'rebuilt' => $idlePipe->rebuiltCount(),
        'layout' => $idlePipe->layoutCount(),
        'paintRun' => $idlePipe->paintRunCount(),
        'settleRun' => $idlePipe->settleRunCount(),
        'paintSkip' => $idlePipe->paintSkipCount(),
        'settleSkip' => $idlePipe->settleSkipCount(),
    ];
    for ($i = 1; $i <= BUDGET_GATE_IDLE_FRAMES; $i++) {
        $idleApp->frame($i * 16.0, $tight);
    }
    $idle = [
        'frames' => BUDGET_GATE_IDLE_FRAMES,
        'rebuiltDelta' => $idlePipe->rebuiltCount() - $before['rebuilt'],
        'layoutDelta' => $idlePipe->layoutCount() - $before['layout'],
        'paintRunDelta' => $idlePipe->paintRunCount() - $before['paintRun'],
        'settleRunDelta' => $idlePipe->settleRunCount() - $before['settleRun'],
        'paintSkipDelta' => $idlePipe->paintSkipCount() - $before['paintSkip'],
        'settleSkipDelta' => $idlePipe->settleSkipCount() - $before['settleSkip'],
    ];

    // ② 结构规模：每档 attach 后数节点 / 盒，再全量重排数重排次数。
    $scenarios = [];
    foreach (BUDGET_GATE_ROWS as $rows) {
        $app = new \Drift\Dev\Bench\FrameTaxApp(\Drift\Dev\Bench\FrameTaxMeasure::syntheticRoot($rows));
        $surface = new \Drift\Dev\Smoke\Frame\SurfaceProbe();
        $surface->resize(1200, 800, 1.0);
        $app->attach($surface, $tight);
        $pipe = $app->pipeline();
        $rootEl = $app->root();
        $nodes = 0;
        $boxes = [];
        $stack = [$rootEl];
        while ($stack !== []) {
            $e = \array_pop($stack);
            $nodes++;
            $b = $e->effectiveBox();
            if ($b instanceof \Drift\Layout\RenderBox) {
                $boxes[] = $b;
            }
            $e->visitChildren(static function (\Drift\Widget\Element $c) use (&$stack): void {
                $stack[] = $c;
            });
        }
        foreach ($boxes as $b) {
            $b->markNeedsLayout();
        }
        $c0 = $pipe->layoutCount();
        $rootEl?->effectiveBox()?->layout($tight);
        $scenarios['synthetic:' . $rows] = [
            'nodes' => $nodes,
            'boxes' => \count($boxes),
            'layoutRecount' => $pipe->layoutCount() - $c0,
        ];
    }

    // ③ 体积代理。
    $php = budgetGateFootprint($root . '/src', ['php']);
    $cpp = budgetGateFootprint($root . '/cpp-src', ['cc', 'cpp', 'c', 'h', 'hpp']);

    return [
        'version' => BUDGET_GATE_VERSION,
        'idle' => $idle,
        'scenarios' => $scenarios,
        'footprint' => [
            'srcPhpFiles' => $php['files'],
            'srcPhpBytes' => $php['bytes'],
            'cppSrcFiles' => $cpp['files'],
            'cppSrcBytes' => $cpp['bytes'],
        ],
    ];
}

/**
 * 纯比对：实测 vs 基线，返回失败项列表（空数组 = 通过）。
 *
 * ★ 抽成纯函数是为了让 `BudgetGateTest` 直接注入变异值回答「这条判据有没有牙」，
 *   不靠真的往仓库塞大文件 / 改源码来触发。
 *
 * @param array<string, mixed> $actual
 * @param array<string, mixed> $baseline
 * @return list<string>
 */
function budgetGateEvaluate(array $actual, array $baseline): array
{
    $fail = [];
    $wantVersion = BUDGET_GATE_VERSION;
    if (($baseline['version'] ?? null) !== $wantVersion) {
        $fail[] = '基线版本不匹配：期望 ' . $wantVersion . '，实得 ' . \var_export($baseline['version'] ?? null, true)
            . ' —— 口径已变，须重录基线';

        return $fail;
    }

    // ① idle 不变量：期望写死真值，不从被测协议算。
    $expectIdle = [
        'frames' => BUDGET_GATE_IDLE_FRAMES,
        'rebuiltDelta' => 0,
        'layoutDelta' => 0,
        'paintRunDelta' => 0,
        'settleRunDelta' => 0,
        'paintSkipDelta' => BUDGET_GATE_IDLE_FRAMES,
        'settleSkipDelta' => BUDGET_GATE_IDLE_FRAMES,
    ];
    $aIdle = $actual['idle'] ?? [];
    foreach ($expectIdle as $key => $want) {
        $got = $aIdle[$key] ?? null;
        if ($got !== $want) {
            $fail[] = 'idle.' . $key . ' 期望 ' . $want . '，实得 ' . \var_export($got, true)
                . ' —— 空闲帧空转 / 空画 / 空推语义';
        }
    }

    // ② 结构规模：场景集合与三组计数逐值精确比对（含档位增删）。
    $aScen = $actual['scenarios'] ?? [];
    $bScen = $baseline['scenarios'] ?? [];
    $keys = \array_unique([...\array_keys($aScen), ...\array_keys($bScen)]);
    foreach ($keys as $name) {
        foreach (['nodes', 'boxes', 'layoutRecount'] as $field) {
            $got = $aScen[$name][$field] ?? null;
            $want = $bScen[$name][$field] ?? null;
            if ($got !== $want) {
                $fail[] = 'scenarios.' . $name . '.' . $field . ' 基线 ' . \var_export($want, true)
                    . '，实得 ' . \var_export($got, true)
                    . ' —— 树变重 / 布局早退或重复 / 档位漂移；有意演进须 --update 重录';
            }
        }
    }

    // ③ 体积代理：四项逐值精确比对。
    $aFoot = $actual['footprint'] ?? [];
    $bFoot = $baseline['footprint'] ?? [];
    foreach (['srcPhpFiles', 'srcPhpBytes', 'cppSrcFiles', 'cppSrcBytes'] as $field) {
        $got = $aFoot[$field] ?? null;
        $want = $bFoot[$field] ?? null;
        if ($got !== $want) {
            $fail[] = 'footprint.' . $field . ' 基线 ' . \var_export($want, true)
                . '，实得 ' . \var_export($got, true)
                . ' —— 源码体积漂移（AOT 包体单调代理）；有意演进须 --update 重录';
        }
    }

    return $fail;
}

/** 人读摘要（stdout 输出用，稳定排序不依赖机器信息）。 */
function budgetGateSummary(array $data): string
{
    $idle = $data['idle'] ?? [];
    $lines = [\sprintf(
        '  idle(%d 帧): rebuiltΔ=%d layoutΔ=%d paintRunΔ=%d settleRunΔ=%d paintSkipΔ=%d settleSkipΔ=%d',
        $idle['frames'] ?? 0,
        $idle['rebuiltDelta'] ?? -1,
        $idle['layoutDelta'] ?? -1,
        $idle['paintRunDelta'] ?? -1,
        $idle['settleRunDelta'] ?? -1,
        $idle['paintSkipDelta'] ?? -1,
        $idle['settleSkipDelta'] ?? -1,
    )];
    foreach ($data['scenarios'] ?? [] as $name => $row) {
        $lines[] = \sprintf(
            '  %-16s nodes=%d boxes=%d layoutRecount=%d',
            $name,
            $row['nodes'] ?? 0,
            $row['boxes'] ?? 0,
            $row['layoutRecount'] ?? 0,
        );
    }
    $foot = $data['footprint'] ?? [];
    $lines[] = \sprintf(
        '  footprint: src %d php / %d B, cpp-src %d 文件 / %d B',
        $foot['srcPhpFiles'] ?? 0,
        $foot['srcPhpBytes'] ?? 0,
        $foot['cppSrcFiles'] ?? 0,
        $foot['cppSrcBytes'] ?? 0,
    );

    return \implode("\n", $lines);
}

// ── CLI ────────────────────────────────────────────────────────────
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && \realpath($_SERVER['argv'][0]) === __FILE__) {
    $args = \array_slice($_SERVER['argv'], 1);
    $update = \in_array('--update', $args, true);
    $json = \in_array('--json', $args, true);
    foreach ($args as $a) {
        if ($a !== '--check' && $a !== '--update' && $a !== '--json') {
            \fwrite(STDERR, "未知参数：{$a}\n用法：php tools/ci/budget-gate.php [--check | --update] [--json]\n");
            exit(2);
        }
    }

    $root = budgetGateRoot();
    $path = budgetGateBaselinePath();
    $actual = budgetGateCollect($root);

    if ($update) {
        $encoded = \json_encode($actual, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n";
        \file_put_contents($path, $encoded);
        fwrite(STDOUT, budgetGateSummary($actual) . "\n基线已重录：{$path}\n");
        exit(0);
    }

    if (!\is_file($path)) {
        fwrite(STDERR, "基线缺失：{$path}（先跑 php tools/ci/budget-gate.php --update）\n");
        exit(2);
    }
    try {
        $baseline = \json_decode((string) \file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
    } catch (\JsonException $e) {
        fwrite(STDERR, '基线不是合法 JSON：' . $e->getMessage() . "\n");
        exit(2);
    }
    $fail = budgetGateEvaluate($actual, \is_array($baseline) ? $baseline : []);

    if ($json) {
        echo \json_encode([
            'ok' => $fail === [],
            'actual' => $actual,
            'failures' => $fail,
        ], \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR) . "\n";
    } else {
        echo budgetGateSummary($actual) . "\n";
        foreach ($fail as $item) {
            fwrite(STDERR, "  ✗ {$item}\n");
        }
        if ($fail === []) {
            echo "性能与包体预算门：符合基线（机器无关量）\n";
        } else {
            fwrite(STDERR, '性能与包体预算门：' . \count($fail) . " 项漂移 —— 回归请回退，有意演进跑 --update 重录\n");
        }
    }
    exit($fail === [] ? 0 : 1);
}
