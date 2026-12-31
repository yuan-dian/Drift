<?php
declare(strict_types=1);

/**
 * 守住 workflow 的形状：真 AOT 在公开 runner 上跑，发版先构建 Skia 再编译。
 *
 * 背景：旧 ci.yml 曾有 `if: false` 的 aot job —— 表面有 AOT，实际从不执行。
 * 判据从 workflow 文本里独立核对关键环节；缺任一环就红，不靠人记得看。
 *
 * 用法：php .github/scripts/assert-workflows.php
 */

function fail(string $msg): never
{
    fwrite(STDERR, '  FAIL  ' . $msg . "\n");
    exit(1);
}

// ★ 表达式上下文是有作用域的：`runner` / `steps` / `job` / `env` 只在 **step 级**可用。
//   写进 workflow 级或 job 级 `env:`（以及 job 级 `runs-on:`）时，GitHub 会把整份
//   workflow 判为无效 —— 只留一条 "Invalid workflow file ... unrecognized named-value"，
//   run 里 0 个 job，等于这条通道静默消失。本地 YAML 语法检查对此完全无感（语法合法），
//   所以必须在结构判据里独立拦一道。
function assertNoStepOnlyContext(string $file, int $lineNo, string $line): void
{
    if (preg_match_all('/\$\{\{\s*([A-Za-z_][A-Za-z0-9_-]*)\./', $line, $m) === 0) {
        return;
    }
    foreach ($m[1] as $ctx) {
        if (in_array($ctx, ['runner', 'steps', 'job', 'env'], true)) {
            fail("{$file}:{$lineNo} 在 job/workflow 级用了 step 专有上下文 {$ctx}. —— GitHub 会判整份 workflow 无效");
        }
    }
}

function assertContextScope(string $file, string $text): void
{
    $lines = explode("\n", $text);
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $line = $lines[$i];
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        $indent = strlen($line) - strlen($trimmed);

        // 注意用 $trimmed 匹配：job 级这两行的真实文本带 4 空格缩进，
        // 拿 $line 去匹 `^env:` 会一格都匹不上（写成 $line 时判据静默失效）。
        if ($indent === 4 && preg_match('/^runs-on:/', $trimmed) === 1) {
            assertNoStepOnlyContext($file, $i + 1, $line);
            continue;
        }
        // 缩进 0 = workflow 级 env；缩进 4 = job 级 env。两者都不许出现 step 专有上下文。
        $isEnv = ($indent === 0 || $indent === 4) && preg_match('/^env:\s*$/', $trimmed) === 1;
        if (!$isEnv) {
            continue;
        }
        for ($j = $i + 1; $j < $n; $j++) {
            $inner = $lines[$j];
            $innerTrim = ltrim($inner);
            if ($innerTrim === '') {
                continue;
            }
            if (strlen($inner) - strlen($innerTrim) <= $indent) {
                break;
            }
            if (str_starts_with($innerTrim, '#')) {
                continue;
            }
            assertNoStepOnlyContext($file, $j + 1, $inner);
        }
    }
}

$root = dirname(__DIR__, 2);
$buildFile = $root . '/.github/workflows/windows-build.yml';
$verifyFile = $root . '/.github/workflows/verify.yml';
$releaseFile = $root . '/.github/workflows/release.yml';
$windowsDepsFile = $root . '/.github/workflows/windows-deps.yml';
$linuxFile = $root . '/.github/workflows/linux-build.yml';
$linuxDepsFile = $root . '/.github/workflows/linux-deps.yml';
$macosDepsFile = $root . '/.github/workflows/macos-deps.yml';
$macosBuildFile = $root . '/.github/workflows/macos-build.yml';
$crossDepsFile = $root . '/.github/workflows/deps.yml';

foreach (['windows-build.yml' => $buildFile, 'verify.yml' => $verifyFile,
          'release.yml' => $releaseFile, 'windows-deps.yml' => $windowsDepsFile,
          'linux-build.yml' => $linuxFile,
          'linux-deps.yml' => $linuxDepsFile,
          'macos-deps.yml' => $macosDepsFile,
          'macos-build.yml' => $macosBuildFile,
          'deps.yml' => $crossDepsFile] as $name => $path) {
    if (!is_file($path)) {
        fail("{$name} 不存在 —— workflow 通道缺失");
    }
}
$build = (string) file_get_contents($buildFile);
$verify = (string) file_get_contents($verifyFile);
$release = (string) file_get_contents($releaseFile);
$windowsDeps = (string) file_get_contents($windowsDepsFile);
$linux = (string) file_get_contents($linuxFile);
$linuxDeps = (string) file_get_contents($linuxDepsFile);
$macosDeps = (string) file_get_contents($macosDepsFile);
$macosBuild = (string) file_get_contents($macosBuildFile);
$crossDeps = (string) file_get_contents($crossDepsFile);

foreach (['workflow' => ['.github/workflows/windows-build.yml', $build],
          'verify' => ['.github/workflows/verify.yml', $verify],
          'release' => ['.github/workflows/release.yml', $release],
          'windows-deps' => ['.github/workflows/windows-deps.yml', $windowsDeps],
          'linux' => ['.github/workflows/linux-build.yml', $linux],
          'linux-deps' => ['.github/workflows/linux-deps.yml', $linuxDeps],
          'macos-deps' => ['.github/workflows/macos-deps.yml', $macosDeps],
          'macos-build' => ['.github/workflows/macos-build.yml', $macosBuild],
          'deps' => ['.github/workflows/deps.yml', $crossDeps]] as $file => [$path, $text]) {
    assertContextScope($path, $text);
}
fwrite(STDOUT, "  ok     表达式上下文作用域（job/workflow 级 env 不碰 runner/steps/job/env）\n");

foreach (['windows-build.yml' => $build, 'verify.yml' => $verify,
          'linux-build.yml' => $linux, 'linux-deps.yml' => $linuxDeps,
          'macos-deps.yml' => $macosDeps, 'macos-build.yml' => $macosBuild] as $name => $text) {
    if (preg_match('/^\s*if:\s*false\s*$/m', $text)) {
        fail("{$name} 存在 if: false —— job 被关掉，等于没有");
    }
}
if (preg_match('/^\s{2}aot:\s*$/m', $verify)) {
    fail('verify.yml 仍定义 aot job —— 真 AOT 只在 windows-build.yml 里，两处会漂');
}

// 每个锚点对应一个不可省的环节：只编译 C++ / 只跑 dev 壳都不算真 AOT。
$buildAnchors = [
    'runs-on: windows-2022' => '公开 runner',
    'repository: swoole/typephp' => 'TypePHP 编译器源码',
    'repository: swoole/phpx' => 'PHPX 运行时',
    'cache-primary-key' => '工具链缓存',
    'cmake --build $phpxBuild --target phpx' => 'PHPX 真编译',
    'php tools/fetch-deps.php' => 'Skia / 字体依赖',
    'php tools/drift-build.php $target --full' => '全量 AOT 编译',
    'php tools/drift-dev.php hello --write-fingerprint' => 'dev 壳指纹写入（与启动器同源）',
    "Copy-Item 'assets/cacert.pem'" => 'TLS 根证书取自受版本管理的原件',
    'MSVC runtime DLL missing' => 'VC 运行库取自 PHP 目录或 VS redist，缺了就红',
    'python tools/probe-window.py $target' => '真机五判据',
    'php tools/doctor.php --scope=build' => '编译前环境体检',
    'workflow_call:' => 'Release 可复用',
    'python tools/probe-window.py hello --dev' => 'dev 壳真机判据',
    "\$env:PATH = (Join-Path \$env:DRIFT_PHPX_HOME 'build')" => 'dev.exe 探针的 phpx.dll 搜索路径',
    'Compress-Archive -Path' => 'dev 壳打包',
    'gh release upload' => 'Release 资产上传',
    'name: Restore Skia artifact' => '发版复用前置 Skia 产物',
    'name: Pack AOT runtime' => 'AOT 分发包运行时打包',
    "php: ['8.4', '8.5']" => 'AOT/dev PHP 双矩阵',
    'php${{ matrix.php }}' => '产物名带 PHP 版本',
    'php tools/ci/aot-package-files.php @checkArgs' => 'AOT 包完整性校验',
    'with_fonts:' => '可选字体包输入',
    '- name: Probe window (system fonts)' => '系统字体真机门',
    'DRIFT_PROBE_SETTLE' => '系统字体门首帧等待',
    "--require-fonts" => '带字体包校验',
    '--max-mb=' => 'AOT 包体软门上限',
];
foreach ($buildAnchors as $needle => $label) {
    if (!str_contains($build, $needle)) {
        fail('windows-build.yml 缺环节：' . $label . '（' . $needle . '）');
    }
}

// 性能与包体预算门必须在 CI 报告断言里被钉住（真跑到，不是 skip），否则等于没有门。
if (substr_count($verify, 'assert-verify-report.php verify-report.json') < 2
    || !str_contains($verify, 'debugscope webroutes budget')
    || !str_contains($verify, 'unit feature smoke pages budget')) {
    fail('verify.yml 未在 gate-fast / gate-behavior 钉住 budget 预算门 step');
}

// ── 判据集 ↔ CI 双向对账 ────────────────────────────────────────────────
// 正向：workflow 的 verify 参数合法，assert-verify-report 点名的 step 已注册且属于该次调用的选择集；
// 反向：VerifyPlan 里非 manual 的 step 必须被某个 workflow 调用选到（fast / pr 必须被非 --full 调用覆盖）。
require_once $root . '/tests/Verify/VerifyPlan.php';
$planSteps = \Drift\Dev\Tests\Verify\VerifyPlan::steps($root);
foreach ($planSteps as $key => $step) {
    if (($step['id'] ?? '') !== $key) {
        fail("VerifyPlan step 键 {$key} 与 id 不一致");
    }
}

/** 按 verify.php 同一套规则算一次 workflow 调用的选择集 */
function verifyInvocation(string $args, array $planSteps, string $where): array
{
    $layer = 'all';
    $tierOpt = null;
    $full = false;
    $device = false;
    $stepOpt = null;
    foreach (preg_split('/\s+/', trim($args)) ?: [] as $tok) {
        if ($tok === '' || $tok === '--json') {
            continue;
        }
        if (preg_match('/^--report=[A-Za-z0-9_.-]+$/', $tok) === 1) {
            continue;
        }
        if ($tok === '--full') {
            $full = true;
            continue;
        }
        if ($tok === '--device') {
            $device = true;
            continue;
        }
        if (preg_match('/^--app=[A-Za-z0-9_-]+$/', $tok) === 1) {
            continue;
        }
        if (preg_match('/^--(layer|tier|step)=(.+)$/', $tok, $m) === 1) {
            if ($m[1] === 'layer') {
                $layer = $m[2];
            } elseif ($m[1] === 'tier') {
                $tierOpt = $m[2];
            } else {
                $stepOpt = $m[2];
            }
            continue;
        }
        fail($where . ' 的 verify 参数未纳入对账（' . $tok . '）');
    }
    if (!in_array($layer, ['all', 'static', 'behavior', 'device'], true)) {
        fail($where . ' 的 verify --layer=' . $layer . ' 不是可对账的层');
    }
    if ($tierOpt !== null && ($full || !in_array($tierOpt, ['fast', 'pr', 'full'], true))) {
        fail($where . ' 的 verify 档位组合非法（--tier=' . $tierOpt . ($full ? ' + --full' : '') . '）');
    }
    $tier = $tierOpt ?? ($full ? 'full' : 'fast');

    if ($stepOpt !== null) {
        if (!isset($planSteps[$stepOpt])) {
            fail($where . ' 的 verify --step=' . $stepOpt . ' 未在 VerifyPlan 注册');
        }

        return ['selected' => [$stepOpt => true], 'regular' => false];
    }

    $selected = [];
    $rank = \Drift\Dev\Tests\Verify\VerifyPlan::tierRank($tier);
    foreach ($planSteps as $id => $s) {
        if ($s['layer'] === 'device') {
            if ($device) {
                $selected[$id] = true;
            }
            continue;
        }
        if ($layer !== 'all' && $s['layer'] !== $layer) {
            continue;
        }
        if (\Drift\Dev\Tests\Verify\VerifyPlan::tierRank($s['tier']) <= $rank) {
            $selected[$id] = true;
        }
    }

    return ['selected' => $selected, 'regular' => !$full && $tier !== 'full'];
}

$invocations = [];
$jobInvokes = [];
$jobAsserts = [];
$assertedCount = 0;
foreach (glob($root . '/.github/workflows/*.yml') ?: [] as $wfPath) {
    $rel = substr(str_replace('\\', '/', $wfPath), strlen(str_replace('\\', '/', $root)) + 1);
    $inJobs = false;
    $jobKey = null;
    $jobName = '';
    foreach (explode("\n", (string) file_get_contents($wfPath)) as $i => $line) {
        $lineNo = $i + 1;
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]*:/', $line) === 1) {
            $inJobs = str_starts_with($line, 'jobs:');
            $jobKey = null;
            continue;
        }
        if (!$inJobs) {
            continue;
        }
        if (preg_match('/^  ([A-Za-z0-9_-]+):\s*$/', $line, $m) === 1) {
            $jobKey = $rel . '#' . $m[1];
            $jobName = $m[1];
            continue;
        }
        if ($jobKey === null) {
            continue;
        }
        $where = $rel . ':' . $lineNo . '（' . $jobName . '）';
        if (preg_match('/\bphp\s+bin\/drift\s+verify((?:\s+[^\s|;&]+)*)/', $line, $m) === 1) {
            $invocations[$where] = verifyInvocation($m[1], $planSteps, $where);
            $jobInvokes[$jobKey][] = $where;
        }
        if (preg_match('/assert-verify-report\.php\s+(\S+)((?:\s+[A-Za-z0-9_:-]+)*)/', $line, $m) === 1) {
            $ids = preg_split('/\s+/', trim($m[2])) ?: [];
            $assertedCount += count($ids);
            $jobAsserts[$jobKey][] = ['where' => $where, 'ids' => $ids];
        }
    }
}

foreach ($jobAsserts as $jobKey => $asserts) {
    $invokes = $jobInvokes[$jobKey] ?? [];
    if ($invokes === []) {
        fail($jobKey . ' 断言了 verify 报告，但同一 job 没有可对账的 verify 调用');
    }
    foreach ($asserts as $assert) {
        foreach ($assert['ids'] as $id) {
            if (!isset($planSteps[$id])) {
                fail($assert['where'] . ' 点名了未注册的 step：' . $id . '（VerifyPlan 里没有）');
            }
            $hit = false;
            foreach ($invokes as $where) {
                if (isset($invocations[$where]['selected'][$id])) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                fail($assert['where'] . ' 点名的 step ' . $id . '（' . $planSteps[$id]['layer'] . '/' . $planSteps[$id]['tier'] . '）不在该 job 的 verify 调用选择集里 —— 报告里不会有它');
            }
        }
    }
}

$coveredAny = [];
$coveredRegular = [];
foreach ($invocations as $inv) {
    foreach (array_keys($inv['selected']) as $id) {
        $coveredAny[$id] = true;
        if ($inv['regular']) {
            $coveredRegular[$id] = true;
        }
    }
}
foreach ($planSteps as $id => $s) {
    if ($s['tier'] === 'manual') {
        continue;   // 只随 --device / 平台构建通道跑，由各自 workflow 守
    }
    if (!isset($coveredAny[$id])) {
        fail("VerifyPlan step {$id}（{$s['layer']}/{$s['tier']}）没有任何 workflow 的 verify 调用会选到 —— 漏在 CI 之外");
    }
    if ($s['tier'] !== 'full' && !isset($coveredRegular[$id])) {
        fail("VerifyPlan step {$id}（{$s['layer']}/{$s['tier']}）只被 --full 调用覆盖 —— {$s['tier']} 档必须由非 --full 的常规门跑到");
    }
}
fwrite(STDOUT, '  ok     判据集 ↔ CI 双向对账：' . count($planSteps) . ' 个 step / ' . count($invocations) . ' 次 verify 调用 / 报告断言点名 ' . $assertedCount . " 个\n");

// ★ 分发可达性守卫：probe 靠 PHPRC + PATH 跑绿，不等于用户双击能跑。
// AOT / dev 两个包都必须自带 phpx 的完整传递依赖；少一个就是 0xC0000135。
// 段级断言而不是全文 contains：防止把拷贝行只加进其中一个包就骗过守卫。
function driftWorkflowSection(string $text, string $startMarker, string $endMarker): string
{
    $start = strpos($text, $startMarker);
    if ($start === false) {
        return '';
    }
    $end = strpos($text, $endMarker, $start + strlen($startMarker));
    return $end === false ? substr($text, $start) : substr($text, $start, $end - $start);
}

$transitiveDlls = [
    'gmp-10.dll', 'mpfr-6.dll', 'libmpdec-4.0.1.dll', 'libmpdec++-4.0.1.dll',
    'libcrypto-3-x64.dll', 'libssl-3-x64.dll', 'libssh2.dll', 'nghttp2.dll', 'brotlidec.dll', 'brotlicommon.dll',
];
$probeDiag = driftWorkflowSection($build, '- name: Diagnose blank window', '- name: Probe window (system fonts)');
if (!str_contains($probeDiag, 'if: failure()')) {
    fail('白窗诊断必须只在失败时跑 —— 平常不该多花一次探针');
}
if (!str_contains($probeDiag, 'DRIFT_DISABLE_BUNDLED_FONTS')) {
    fail('白窗诊断缺禁用包内字体对照 —— 分不清没画还是没抓到');
}
$packAot = driftWorkflowSection($build, '- name: Pack AOT runtime', '- name: Upload AOT artifacts');
$packDev = driftWorkflowSection($build, '- name: Pack dev shell', '- name: Upload dev shell to Release');
if ($packAot === '') {
    fail('windows-build.yml 缺 Pack AOT runtime 段 —— 产物退回裸 exe + 构建机绝对路径 php.ini，用户双击必挂');
}
if ($packDev === '') {
    fail('windows-build.yml 缺 Pack dev shell 段 —— dev 壳发布包没有运行时打包');
}
if (!str_contains($packAot, 'extension_dir = "ext/"')) {
    fail('Pack AOT runtime 没写相对 php.ini —— 分发包会绑死构建机 PHP 路径');
}
if (!str_contains($packAot, 'php tools/ci/aot-package-files.php @checkArgs')) {
    fail('Pack AOT runtime 没校验包完整性 —— 少 DLL 也会上传成绿');
}
if (!str_contains($packAot, 'if ($withFonts)')) {
    fail('Pack AOT runtime 没做可选字体分支 —— 默认包会被迫带 21MB 字体');
}
if (!str_contains($packDev, 'php tools/ci/dev-shell-files.php $stage')) {
    fail('Pack dev shell 没校验包完整性 —— 少 DLL 也会上传成绿');
}
foreach (['AOT' => $packAot, 'dev 壳' => $packDev] as $label => $section) {
    foreach ($transitiveDlls as $dll) {
        if (!str_contains($section, $dll)) {
            fail("{$label} 打包段缺 {$dll} —— phpx.dll 的传递依赖没进包，用户机器会弹 DLL_NOT_FOUND");
        }
    }
}
// 取包失败的错误提示必须指向现行发布通道 deps.yml；指回已退役的
// windows-deps.yml 会让人手动触发一个 build-only 作业，永远等不到资产。
if (!str_contains($build, '先手动触发 deps.yml（勾 publish）')) {
    fail('windows-build.yml 取包失败的提示仍没指向 deps.yml —— 照旧提示操作永远发不出包');
}
if (str_contains($build, 'windows-deps.yml 并置 publish')) {
    fail('windows-build.yml 又指回已退役的 windows-deps.yml publish —— 它是 build-only，不发布');
}

// 发版链路：deps 先跑；但 build-only 的临时产物不能覆盖已发布的 deps 锁。
$releaseAnchors = [
    'uses: ./.github/workflows/windows-deps.yml' => '发版先构建 Skia',
    'needs: deps' => 'verify 等依赖就绪',
    'needs: [verify, deps]' => 'dev 壳等依赖就绪',
    'uses: ./.github/workflows/windows-build.yml' => 'Release 复用构建通道',
    'target: dev' => '发布目标是 dev 壳',
    'release_tag:' => 'Release tag 传递',
    "deps_artifact: ''" => '发版显式传空 artifact（只用已发布的 deps-vN）',
];
foreach ($releaseAnchors as $needle => $label) {
    if (!str_contains($release, $needle)) {
        fail('release.yml 缺环节：' . $label . '（' . $needle . '）');
    }
}
if (str_contains($release, 'name: Restore Skia artifact')) {
    fail('release.yml 又恢复 deps 临时产物 —— 它的 lock/zip 指向未发布的包，必然覆盖已发布 deps 的锚点');
}
// workflow_call 时被调 workflow 的权限上限取 caller 的 permissions。windows-build.yml
// 的 gate job 请求 actions: read，dev-shell 必须授予同项，否则 GitHub 静态校验直接
// startup_failure（连 job 都不创建，日志 404）。这段只在 dev-shell 块内找，避免误判别处。
$devShellPos = strpos($release, '  dev-shell:');
if ($devShellPos === false) {
    fail('release.yml 缺 dev-shell job');
} else {
    // 去注释再查整行，避免注释里提到的 "actions: read" 造成假阳性/假阴性。
    $devShellBlock = (string) preg_replace('/^\s*#.*$/m', '', substr($release, $devShellPos));
    if (!preg_match('/^[ \t]+actions:[ \t]*read[ \t]*$/m', $devShellBlock)) {
        fail('release.yml 的 dev-shell 缺 actions: read —— 被调 windows-build.yml 的 gate job 要它，缺了会 startup_failure');
    }
}
$depsPos = strpos($release, '  deps:');
$verifyPos = strpos($release, '  verify:');
if ($depsPos === false || $verifyPos === false || $depsPos > $verifyPos) {
    fail('release.yml 的 deps job 必须在 verify 之前');
}

// Windows 构建通道：只产 win-x64 包，发布统一交给 deps.yml。
// 让它自己 commit/tag 会在 Linux 包还没就绪时写出半份锁（deps-v2 必须双包齐全）。
$stripComments = static fn (string $text): string => (string) preg_replace('/^\s*#.*$/m', '', $text);

// ★ 红窗守卫：提升 DEPS_VERSION 的那笔 push 不能触发 AOT —— v2 资产要等
//   deps.yml 两岸真编后才发布，提前 fetch 必然红一段。AOT 改由 deps 成功后的
//   workflow_run 补跑；只在 push 侧加 paths-ignore 而不接补跑，会让版本提升后
//   完全没有真机门，同样是静默缺口。两侧必须成对存在。
$buildLive = $stripComments($build);
if (str_contains($buildLive, 'PHP_VERSION:')) {
    fail('windows-build.yml 仍有全局 PHP_VERSION —— 双矩阵下会让 8.4/8.5 两腿都拿同一版本');
}
if (!str_contains($buildLive, 'fail-fast: false')) {
    fail('windows-build.yml 的 PHP 矩阵缺 fail-fast: false —— 一腿失败会取消另一腿，等于没测双版本');
}
if (!str_contains($buildLive, 'paths-ignore: [DEPS_VERSION]')) {
    fail('windows-build.yml 的 push / pull_request 必须 paths-ignore: [DEPS_VERSION] —— 否则版本提升会去 fetch 尚未发布的资产');
}
if (!str_contains($buildLive, 'workflows: ["Cross-platform deps"]')) {
    fail('windows-build.yml 缺 workflow_run 订阅 Cross-platform deps —— 版本提升后不会有真机门补跑');
}
if (!str_contains($buildLive, 'types: [completed]')) {
    fail('windows-build.yml 的 workflow_run 缺 types: [completed]');
}
// verify.yml 也需要在版本提升的红窗里让路：version / genversion 必须等 deps.yml
// 回写锁与派生副本后才有意义；那一窗由 deps.yml 自己的 version --check 守。
$verifyBody = $stripComments($verify);
if (substr_count($verifyBody, 'paths-ignore: [DEPS_VERSION]') !== 2) {
    fail('verify.yml 的 push / pull_request 必须 paths-ignore: [DEPS_VERSION] —— 否则 bump commit 会因旧锁与旧派生副本误红');
}
// ★ paths-ignore 只在「整笔只改 DEPS_VERSION」时生效；换包修复提交通常还改
//   build-skia.sh / 链接清单 ⇒ verify 仍会跑并在锁回填前误红。deps-state 按
//   文件内容判窗口，三个门都必须挂 needs，不能只守其中一组。
if (!str_contains($verifyBody, 'deps-state:') || substr_count($verifyBody, 'needs: deps-state') !== 3) {
    fail('verify.yml 缺 deps-state 换包红窗守卫 —— 修复提交会在锁回填前误红');
}
if (!str_contains($buildLive, "github.event.workflow_run.conclusion == 'success'")) {
    fail('windows-build.yml 的 aot job 缺 conclusion == success 条件 —— deps 失败时也会拿旧包白编');
}
// ★ deps 的 build-only 手动触发（publish 没勾）也是 success，但没发任何资产；
//   若 aot 只看 conclusion 就会跟着跑、fetch 不存在的 deps-vN 而误红（踩过一次）。
//   workflow_run 上下文读不到 inputs.publish，只能查被触发 run 的 publish job：
//   gate job 输出 published，aot 必须 needs gate 且 if 引用该 output。
if (!str_contains($buildLive, 'name: Gate deps publish')) {
    fail('windows-build.yml 缺 gate job —— 无法区分 deps 的 build-only 与真发布');
}
if (!str_contains($buildLive, 'actions: read')) {
    fail('windows-build.yml 的 gate job 缺 actions: read —— 查不了 deps run 的 jobs');
}
if (!str_contains($buildLive, 'Publish combined deps release')) {
    fail('windows-build.yml 的 gate 没查 publish job 的 conclusion —— 判不出资产是否发布');
}
if (!str_contains($buildLive, 'needs: [gate]')) {
    fail('windows-build.yml 的 aot job 没 needs gate —— publish 判据没接进触发门');
}
if (!str_contains($buildLive, "needs.gate.outputs.published == 'true'")) {
    fail('windows-build.yml 的 aot if 没引用 needs.gate.outputs.published —— build-only 触发仍会补跑误红');
}
if (!str_contains($crossDeps, 'name: Cross-platform deps')) {
    fail('deps.yml 的 name 必须是 Cross-platform deps —— workflow_run 按 name 匹配，改名会让补跑永久失联');
}
fwrite(STDOUT, "  ok     依赖发布与 AOT 红窗隔离（版本提升不提前触发、发布成功补跑）\n");
$windowsDepsAnchors = [
    'workflow_dispatch:' => '手动兜底',
    'workflow_call:' => '发布编排与产品发版可复用',
    'tools/skia/build-skia.sh --rev="$REV"' => '从固定 commit 编 Skia',
    'php tools/pack-deps.php --platform=win-x64' => '只打 Windows 包',
    'actions/upload-artifact@v4' => '产物交给发布编排',
    'dist/drift-deps-win-x64.zip' => '上传 Windows 资产',
    'Ensure fonts are present' => '构建前确认字体在树里',
];
foreach ($windowsDepsAnchors as $needle => $label) {
    if (!str_contains($windowsDeps, $needle)) {
        fail('windows-deps.yml 缺环节：' . $label . '（' . $needle . '）');
    }
}
$windowsDepsLive = $stripComments($windowsDeps);
foreach (['git tag', 'php tools/release-deps.php', 'php tools/fetch-deps.php',
          'contents: write', 'commit_lock', 'publish='] as $needle) {
    if (str_contains($windowsDepsLive, $needle)) {
        fail('windows-deps.yml 又碰发布链路 ' . $needle . ' —— 双平台包必须先合成一份锁再发');
    }
}

// 发布编排：每个平台一个构建作业各出各包，唯一一个 publish 作业写锁 / tag / Release。
$crossDepsAnchors = [
    'paths: [DEPS_VERSION]' => '依赖版本变化才触发发布',
    'uses: ./.github/workflows/windows-deps.yml' => '消费 Windows 构建通道',
    'uses: ./.github/workflows/linux-deps.yml' => '消费 Linux 构建通道',
    'uses: ./.github/workflows/macos-deps.yml' => '消费 macOS 构建通道',
    'needs: [windows, linux, macos]' => '等三个平台都构建完',
    'actions/download-artifact@v4' => '取回三个平台资产',
    'php tools/pack-deps.php --platform=win-x64' => '合成锁里的 win-x64 条目',
    'php tools/pack-deps.php --platform=linux-x64' => '合成锁里的 linux-x64 条目',
    'php tools/pack-deps.php --platform=macos-arm64' => '合成锁里的 macos-arm64 条目',
    'php tools/sync-lock-anchors.php' => '同步 README 各平台哈希',
    'php tools/gen-version.php' => '同步 DEPS_VERSION 派生产物（漏了 version --check 必红）',
    'git add deps.lock.json README.md src/Core/Version.php examples/*/project.yml dev/*/project.yml dev/project.yml' => '提交派生产物（否则 main 的 DEPS_TAG 永远停旧版）',
    'php tools/version.php --check' => '发布前版本锚点全绿',
    'git tag "$TAG"' => '唯一写 tag 的地方',
    'php tools/release-deps.php' => '统一上传三平台资产',
    '--platform=win-x64 --force' => '从已发布资产回验 Windows 包',
    '--platform=linux-x64 --force' => '从已发布资产回验 Linux 包',
    '--platform=macos-arm64 --force' => '从已发布资产回验 macOS 包',
];
foreach ($crossDepsAnchors as $needle => $label) {
    if (!str_contains($crossDeps, $needle)) {
        fail('deps.yml 缺环节：' . $label . '（' . $needle . '）');
    }
}

// ★ 构建通道必须能在托管 runner 上真跑。self-hosted 在仓库没有注册 runner 时
//   不会报错，只会静默排队到超时取消 —— 那种"YAML 里有、实际从不执行"的通道
//   是最贵的一种假绿。所以出现 self-hosted 一律红，改为托管镜像 + 自动探测工具链。
//   只看生效行：注释里讨论这件事本身是需要的，不该被自己拦住。
foreach (['windows-build.yml' => $build, 'verify.yml' => $verify,
          'release.yml' => $release, 'windows-deps.yml' => $windowsDeps,
          'linux-deps.yml' => $linuxDeps, 'macos-deps.yml' => $macosDeps,
          'deps.yml' => $crossDeps] as $name => $text) {
    if (str_contains($stripComments($text), 'self-hosted')) {
        fail("{$name} 声明了 self-hosted —— 没有注册 runner 时任务只会静默排队，不会失败");
    }
}
// ★ gn / ninja 不再走 depot_tools：它的 gn.exe 装在 CIPD 子目录里，而 bootstrap 只在
//   自己那个 cmd 进程内改 PATH，父进程拿不到；CI 上连踩三次，最后一次才确认目录布局。
//   改为 build-skia.sh 先查 PATH，再调 Skia 自带的 bin/fetch-gn / bin/fetch-ninja 取
//   官方预编译包（版本由 Skia 自己的脚本与 DEPS 钉住）。
$skiaScript = (string) @file_get_contents($root . '/tools/skia/build-skia.sh');
foreach (['bin/fetch-gn', 'bin/fetch-ninja'] as $needle) {
    if (!str_contains($skiaScript, $needle)) {
        fail('tools/skia/build-skia.sh 缺 ' . $needle . ' —— 没有 depot_tools 时要靠它取预编译 gn / ninja');
    }
}
// ★ gn 靠「当前目录或任一父目录里有 .gn」确定 source root，从仓库根调它会直接
//   "Can't find source root."，与 --args 对不对毫无关系。这一步失败时 Skia 已经
//   clone + sync 完，一次白跑十几分钟。
if (preg_match('/(?:--root="?\$skia_dir|cd\s+"\$skia_dir"\s*&&\s*"\$GN"\s+gen)/', $skiaScript) !== 1) {
    fail('build-skia.sh 调 gn gen 时没把工作目录切到 skia_dir —— gn 会报 Can\'t find source root');
}

if (str_contains($windowsDepsLive, 'depot_tools')) {
    fail('windows-deps.yml 又装回 depot_tools —— gn.exe 在 CIPD 子目录里，bootstrap 改的 PATH 传不出子进程');
}
// SDK 版本必须按 x.y.z.w 过滤：Include 下还有 wdf / um / shared 这些目录，
// 按名字排序取最后一个会拿到 "wdf"，喂给 gn 之后报的错跟 SDK 八竿子打不着。
if (!str_contains($windowsDepsLive, '^\d+\.\d+\.\d+\.\d+$')) {
    fail('windows-deps.yml 探测 Windows SDK 版本时没有按 x.y.z.w 过滤 —— 会取到 wdf 之类的目录');
}

$windowsDepsJob = substr($windowsDeps, (int) strpos($windowsDeps, 'jobs:'));
if (!str_contains($windowsDepsJob, 'runs-on: windows-2022')) {
    fail('windows-deps.yml 的 build job 必须跑在托管 windows-2022 上');
}
if (preg_match('/^\s{4}timeout-minutes:\s*(\d+)\s*$/m', $windowsDepsJob, $m) !== 1 || (int) $m[1] < 180) {
    fail('windows-deps.yml 的 timeout 至少 180 分钟 —— Skia 全量编译 + git-sync-deps 超过两小时属正常');
}
// 托管 runner 没有持久盘：字体必须在树里，否则构建前就会缺字。
$gitignore = (string) @file_get_contents($root . '/.gitignore');
foreach (['NotoSansSC-Regular.ttf', 'NotoSansSC-Bold.ttf'] as $font) {
    if (!str_contains($gitignore, '!/cpp/fonts/' . $font)) {
        fail('.gitignore 缺字体白名单 ' . $font . ' —— cpp/* 会把它挡在树外，托管 runner 就凑不齐字体');
    }
}
if (!str_contains($verify, 'assert-workflows.php')) {
    fail('verify.yml 没跑 workflow 结构判据 —— 通道退化不会被发现');
}
// 静态守门器只能从 VerifyPlan 派生：写回 YAML 就成了第二份清单，
// fast 档和缺陷题库都看不到它们。
if (preg_match('~php tools/check-[a-z-]+\.php~', $verify, $m) === 1) {
    fail('verify.yml 又手写静态守门器 ' . $m[0] . ' —— 它该登记在 VerifyPlan，由 verify 统一跑');
}

// Linux 门：工具链必须钉死到本地验证过的 commit，且必须真跑端到端脚本（不是只编一下）。
$linuxAnchors = [
    'repository: swoole/typephp' => 'TypePHP 必须取官方源，不用 fork',
    'ref: ${{ env.TPC_REF }}' => 'TypePHP 工具链必须钉 commit',
    'repository: swoole/phpx' => 'PHPX 必须取官方源，不用 fork',
    'ref: ${{ env.PHPX_REF }}' => 'PHPX 工具链必须钉 commit',
    'raw.githubusercontent.com/swoole/typephp/' => 'patch 必须取自官方源同 commit，不能夹带 fork 副本',
    'phpts: ts' => '必须装 ZTS PHP（AOT 需要 Embed SAPI）',
    'runs-on: ubuntu-24.04' => '镜像必须与本地 GCC 同代（22.04 是 GCC 11 且已弃用）',
    "- 'cpp-src/x11/**'" => 'push/PR 必须按路径过滤，不能空跑每个分支',
    "- 'cpp-src/skia/**'" => 'Skia 桥改动也必须触发 X11 门',
    "- 'examples/users/**'" => 'users 改动必须触发 X11 应用门',
    "- 'examples/showcase/**'" => 'showcase 改动必须触发 X11 应用门',
    'for app in hello users showcase; do' => 'Linux 应用门必须覆盖 hello / users / showcase（T0-3 / A306）',
    'DRIFT_APP="$app" bash probes/linux_x11/app-gate.sh' => '应用门按 DRIFT_APP 逐应用编译并跑真窗口门',
    'bash probes/linux_x11/app-gate.sh "${APP_WS}/${app}"' => '每个应用用独立工作区，互不覆盖',
    'libfontconfig1' => 'Skia 的 Fc* 外部符号需要 fontconfig 运行时库',
    'name: Restore Linux Skia' => 'X11 门必须恢复预编 Skia，不自己重编',
    'php tools/fetch-deps.php --platform=linux-x64' => '日常门取永久发布、带 sha 校验的 deps 包（artifact 只有 14 天寿命）',
    'gh run download' => '显式 run id 的发版链路仍可消费 build-only artifact',
    'DRIFT_SKIA_HOME' => '把最终 Skia 路径交给 build.sh',
    'skia_run_id' => '手动重跑可钉住具体 Skia 构建 run',
    'Xvfb :99' => '必须有 X server，否则窗口门恒假',
    'fluxbox' => '必须有窗口管理器：裸 Xvfb 不 map/expose，Qt 官方 GUI CI 同为 Xvfb + fluxbox',
    'bash probes/linux_x11/build.sh' => '必须真跑 X11 端到端脚本',
    'name: Upload X11 failure logs' => '失败必须上传现场日志（build/run/watch + X 日志）',
    'if: failure()' => '日志上传必须在失败时才触发，成功不占 artifact 配额',
    "php: ['8.4', '8.5']" => 'X11 门必须与 Windows / verify 同口径跑 PHP 双版本',
    'php-version: ${{ matrix.php }}' => 'setup-php 必须按矩阵腿取版本，不能写死单一版本',
    'extensions: mbstring, curl, openssl, zip' => 'setup-php 必须显式声明构建所需扩展（与 Windows 门同口径）',
    'extension_loaded($argv[1])' => '声明后回读扩展，缺扩展要在 composer 前报出',
    'php${{ matrix.php }}' => '产物名带 PHP 版本，双腿同时失败时不互相覆盖',
];
foreach ($linuxAnchors as $needle => $label) {
    if (!str_contains($linux, $needle)) {
        fail('linux-build.yml 缺环节：' . $label . '（' . $needle . '）');
    }
}

// 三平台工具链 pin：40 位 commit、不写死在 ref、三平台同批。升级 pin 不该改判据。
$toolchainPins = [];
foreach (['windows-build.yml' => $build, 'linux-build.yml' => $linux, 'macos-build.yml' => $macosBuild] as $name => $text) {
    foreach (['TPC_REF', 'PHPX_REF'] as $key) {
        if (preg_match('/^\s*' . $key . ':\s*([0-9a-f]{40})\s*$/m', $text, $m) !== 1) {
            fail("{$name} 的 {$key} 必须是 40 位 commit pin —— 漂移的 master 等于 CI 输入不可复现");
        }
        $toolchainPins[$key][$name] = $m[1];
        if (preg_match('/^\s*ref:\s*\$\{\{\s*env\.' . $key . '\s*\}\}\s*$/m', $text) !== 1) {
            fail("{$name} 的 {$key} 没有被 checkout ref 引用 —— pin 了但没消费等于没 pin");
        }
    }
}
foreach ($toolchainPins as $key => $byName) {
    if (count(array_unique($byName)) !== 1) {
        fail("{$key} 三平台不一致：" . json_encode($byName) . ' —— 同源码在不同编译器上验，判据不可比');
    }
}
if (!str_contains($stripComments($linux), 'raw.githubusercontent.com/swoole/typephp/${{ env.TPC_REF }}/')) {
    fail('linux-build.yml 的 patch 没跟 TPC_REF 同 commit —— patch 与工具链跨批会编译失败');
}
fwrite(STDOUT, "  ok     三平台工具链同 pin：40 位 commit + ref 引用 + patch 同批\n");

// ★ 双矩阵反向判据（与 Windows 侧同形）：写死版本或 fail-fast 都会让"测了两个版本"变成假象。
$linuxLive = $stripComments($linux);
if (str_contains($linuxLive, "php-version: '8.4'") || str_contains($linuxLive, "php-version: '8.5'")) {
    fail('linux-build.yml 仍有写死的 php-version —— 双矩阵下会让两腿都拿同一版本');
}
if (!str_contains($linuxLive, 'fail-fast: false')) {
    fail('linux-build.yml 的 PHP 矩阵缺 fail-fast: false —— 一腿失败会取消另一腿，等于没测双版本');
}
if (str_contains($linuxLive, 'yuan-dian/typephp') || str_contains($linuxLive, 'yuan-dian/phpx')
    || str_contains($linuxLive, 'raw.githubusercontent.com/yuan-dian/')) {
    fail('linux-build.yml 仍有 fork 工具链引用 —— 必须取 swoole 官方源（本地验过的 commit 官方都有）');
}
// 同一份判据在两个 job 里跑两遍：失败信息还得跨 job 找，且第二次执行不可能有新信息。
if (str_contains($linux, 'assert-workflows.php')) {
    fail('linux-build.yml 又跑了一遍结构判据 —— 它归 verify.yml 的 gate-fast 管');
}

// ★ build-skia.sh 平台化（Linux 接 Skia 的第 1 步）：Windows 产物必须逐字不变，
//   Linux 独立分支编 .a。判据既守"两个分支都在"，也守"Windows 参数不漏进 Linux"。
$skiaPlatformAnchors = [
    '--platform=*) platform="${arg#--platform=}" ;;' => '参数解析里真读 --platform（不是在 usage 文本里写着）',
    'MINGW*|MSYS*|CYGWIN*|Windows_NT*) platform="windows"' => '自动识别 Git Bash/MSYS 为 Windows',
    'Linux) platform="linux"' => '自动识别 Linux',
    '--dry-run) dry_run=1 ;;' => '参数解析里真设 dry_run（不是在 usage 文本里写着）',
    'dry_run=0' => 'dry-run 默认关闭',
    'args="$(cat "$HERE/args.gn.tpl")"' => '两平台共用同一份平台无关策略',
    'sed \'/extra_cflags = \\[ "-MT" \\]/d\'' => 'Linux 必须摘掉 MSVC 专用的 -MT',
    'skia_enable_ganesh = false' => '两岸共用：关掉 Drift 不用的 Ganesh/GL（软件光栅零 GPU 消费者）',
    'lib_ext="lib"' => 'Windows 收 .lib',
    'lib_ext="a"' => 'Linux 收 .a',
    '*."$lib_ext"' => '收库时用平台后缀变量，不是写死 .lib',
    '--args="$gn_args"' => 'gn gen 用按平台构造的 args',
];
foreach ($skiaPlatformAnchors as $needle => $label) {
    if (!str_contains($skiaScript, $needle)) {
        fail('build-skia.sh 缺平台化环节：' . $label . '（' . $needle . '）');
    }
}
// Windows 专属 gn 参数必须在 windows 分支内，不能无条件追加（否则 Linux 的 clang 会因 clang_win/win_vc 报错）。
// ★ 必须限定在 build_gn_args() 函数体内找分支：文件前面「平台决策」那里也有一个
//   `if [[ "$platform" == "windows" ]]`（决定 lib_ext），直接 strpos 会命中它，
//   截出来的块横跨整个函数，把 Linux 注释里的关键字也算进 Windows 块（踩过一次）。
// ★ 用正则抓整个函数体（`^build_gn_args\(\) \{` 到下一行顶格的 `}`），而不是
//   strpos("\n}\n")——后者会被函数内任意插入/缩进变化打乱定位，误报"找不到函数体"。
if (preg_match('/^build_gn_args\(\) \{\n([\s\S]*?)^\}\n/m', $skiaScript, $fnMatch) !== 1) {
    fail('build-skia.sh 找不到 build_gn_args() 函数体');
}
$fnBody = $fnMatch[1];
$winBlockStart = strpos($fnBody, "\n  else\n"); // linux 分支的 else 即 windows 块起点
$linuxBlockStart = strpos($fnBody, 'if [[ "$platform" == "linux" ]]; then');
if ($winBlockStart === false || $linuxBlockStart === false) {
    fail('build-skia.sh 的 build_gn_args() 缺 linux 分支或 else（windows 块）');
}
// windows 是 linux 的 else 分支：从 else 到函数末尾即其全部内容。
$winBlock = substr($fnBody, $winBlockStart);
$between = substr($fnBody, $linuxBlockStart, $winBlockStart - $linuxBlockStart);
foreach (['clang_win = ', 'win_vc = ', 'win_sdk = ', 'win_sdk_version = '] as $needle) {
    if (!str_contains($winBlock, $needle)) {
        fail('build-skia.sh 的 Windows args 分支缺 ' . $needle . ' —— Windows 产物会变');
    }
    if (str_contains($skiaScript, $needle) && !str_contains($winBlock, $needle)) {
        fail('build-skia.sh 的 ' . $needle . ' 漏在 Windows 分支外 —— Linux clang 会吃到 Windows 参数');
    }
}
// ★ deps-v2 起 Ganesh 也进两岸共用裁剪循环：drift_skia.cc 全部走
//   SkCanvas::MakeRasterDirectN32 软件光栅，零 GrDirectContext / GL / D3D
//   上下文调用，Windows 编 src/gpu/ganesh/gl/ 纯属白编。正向判据（共用循环
//   含 Ganesh）并入下方 $sharedTrimFlags；这里守反向：平台分支不得单独再写。
foreach (['Linux' => $between, 'Windows' => $winBlock] as $branchName => $branch) {
    if (str_contains($branch, 'skia_enable_ganesh')) {
        fail('build-skia.sh 的 ' . $branchName . ' 分支单独出现 Ganesh 开关 —— 共用循环才是唯一写点');
    }
}
// ★ deps-v2 两岸共用裁剪：Drift 只链接 core 软件光栅 + 图片解码，
//   build/base.yml 明确不链 pdf / skottie / svg / sksg / skparagraph /
//   skshaper / skunicode / icu / perfetto / piex / dng_sdk，也零 GPU 后端。
//   十个开关（含 Ganesh）必须写在平台分支之前（两平台都吃到），且不能只在
//   注释里。任何一条漏出共用区 = 某平台又白编死库。
//   ★ deps-v4 起 harfbuzz 单独构建并链接：PDF/skshaper 都裁掉后 hb_* 不再
//   作为 skia.lib 的副作用出现，drift_text.cc 必须显式链 harfbuzz.lib/.a。
$sharedTrimFlags = [
    'skia_enable_pdf = false',
    'skia_enable_skottie = false',
    'skia_enable_svg = false',
    'skia_enable_skparagraph = false',
    'skia_enable_skshaper = false',
    'skia_use_icu = false',
    'skia_use_perfetto = false',
    'skia_use_piex = false',
    'skia_use_dng_sdk = false',
    'skia_enable_ganesh = false',
];
// 只认 for 循环体里的带引号字面量，注释里写字面量不算。用位置截取而不是
// 正则匹配 `; do` —— shell 的 `; do` / 换行 do 都合法，正则太脆。
$trimStart = strpos($fnBody, 'for flag in ');
$trimEnd = $trimStart === false ? false : strpos($fnBody, "\n  done", $trimStart);
if ($trimStart === false || $trimEnd === false) {
    fail('build-skia.sh 找不到共用的 for flag in 裁剪循环');
}
$trimLoopBody = substr($fnBody, $trimStart, $trimEnd - $trimStart);
$commonBlock = substr($fnBody, 0, $linuxBlockStart);
if ($trimStart >= $linuxBlockStart) {
    fail('build-skia.sh 的裁剪循环落在平台分支内 —— Windows 没吃到 deps-v2 的裁剪');
}
foreach ($sharedTrimFlags as $flag) {
    $quoted = "'" . $flag . "'";
    if (!str_contains($trimLoopBody, $quoted)) {
        fail('build-skia.sh 的共用裁剪循环缺 ' . $quoted . ' —— 该模块会被白编进 deps-v2 产物');
    }
    if (str_contains($winBlock, $flag) || str_contains($between, $flag)) {
        fail('build-skia.sh 的 ' . $flag . ' 漏进平台分支 —— 共用区才是唯一写点');
    }
}
if (!str_contains($trimLoopBody, 'args+=')) {
    fail('build-skia.sh 的裁剪循环没有把开关追加进 args —— 参数不会进 gn gen');
}
if (!str_contains($commonBlock, 'for flag in ')) {
    fail('build-skia.sh 的共用裁剪循环不在 build_gn_args() 平台分支之前');
}
// dry-run 必须在任何网络动作之前：否则"验证一下平台决策"会先 clone 1.1GB 的 Skia。
$dryRunPos = strpos($skiaScript, 'if [[ "$dry_run" -eq 1 ]]');
$clonePos = strpos($skiaScript, 'git clone --no-checkout');
if ($dryRunPos === false || $clonePos === false || $dryRunPos > $clonePos) {
    fail('build-skia.sh 的 --dry-run 没放在 clone 之前 —— 本地验证会先拉 1.1GB 源码');
}

fwrite(STDOUT, '  ok     Skia 构建平台化：' . count($skiaPlatformAnchors) . " 个环节，Windows args 参数隔离\n");
fwrite(STDOUT, '  ok     真 AOT 通道完整：' . count($buildAnchors) . " 个环节\n");
fwrite(STDOUT, '  ok     发版先构建 Skia 再编译：' . count($releaseAnchors) . " 个环节\n");
fwrite(STDOUT, '  ok     Windows 依赖构建通道：' . count($windowsDepsAnchors) . " 个环节（不发布）\n");
fwrite(STDOUT, '  ok     多平台依赖发布编排：' . count($crossDepsAnchors) . " 个环节\n");
fwrite(STDOUT, "  ok     构建通道全在托管 runner 上（无 self-hosted 静默排队）\n");
fwrite(STDOUT, "  ok     gn / ninja 走 Skia 自带预编译包（不装 depot_tools）\n");
fwrite(STDOUT, "  ok     gn gen 在 Skia 源码目录内执行（source root 靠 .gn 定位）\n");
fwrite(STDOUT, '  ok     Linux X11 端到端门：' . count($linuxAnchors) . " 个环节\n");

// 平台隔离分两种机制：C++ 桥两套 stub 同名，必须按 OS 在 sources 里选；
// PHP 平台实现类名不冲突，但 AOT 全量编译，异平台目录靠 ignore 剪掉。
// 变异测试：删掉任一 `if:` ⇒ stub 同名红；删掉任一平台 ignore ⇒ 产物混入异平台类。
function hasIgnoreEntry(string $text, string $path): bool
{
    return preg_match('/^\s*-\s+' . preg_quote($path, '/') . '\s*$/m', $text) === 1;
}
function hasConditionalSource(string $text, string $path, string $condition): bool
{
    $pattern = '/^\s*-\s*path:\s*' . preg_quote($path, '/')
        . '\s*\n\s*if:\s*' . preg_quote($condition, '/') . '\s*$/m';
    return preg_match($pattern, $text) === 1;
}

/**
 * 工程文件 + 它 include 的链：`ignore` 可能写在 base 里。
 * include 的基准是**被包含文件所在目录**，所以递归按目录推进。
 */
function withIncludes(string $root, string $relative, string $text, int $depth = 0): string
{
    if ($depth > 5 || preg_match('/^include:\s+(\S+)\s*$/m', $text, $m) !== 1) {
        return $text;
    }
    $dir = dirname($relative);
    $next = ($dir === '.' ? '' : $dir . '/') . $m[1];
    $included = (string) @file_get_contents($root . '/' . $next);
    if ($included === '') {
        return $text;
    }

    return $text . "\n" . withIncludes($root, $next, $included, $depth + 1);
}

/**
 * 框架源码在 sources 里的前缀（`../../` / `../` / `vendor/yuan-dian/drift/`）。
 * 示例走 Composer 布局、`dev/` 与 `probes/` 仍用相对路径 ⇒ 反推而非写死。
 */
function frameworkPrefix(string $text): ?string
{
    $pattern = '/^\s*-\s+((?:\.\.\/)+|vendor\/yuan-dian\/drift\/)src\s*$/m';

    return preg_match($pattern, $text, $m) === 1 ? $m[1] : null;
}

$baseYml = (string) @file_get_contents($root . '/build/base.yml');
$linuxProjYml = (string) @file_get_contents($root . '/probes/linux_x11/project.yml');
$linuxBuildSh = (string) @file_get_contents($root . '/probes/linux_x11/build.sh');

// ★ 下界必须与链接清单对账：写死数字会在 deps 裁剪后卡死发布链（踩过）。
// ★ 库名只写在 `ld-flags:` 段，必须限定段内匹配 —— `link-libs:` 还有 14 条系统库。
$ldFlagsBlock = '';
if (preg_match('/^ld-flags:\n(.*?)(?=^\S)/ms', $baseYml, $ldBlock) === 1) {
    $ldFlagsBlock = $ldBlock[1];
}
preg_match_all('/^\s+-\s+([A-Za-z0-9_]+)\.lib\s*$/m', $ldFlagsBlock, $linkedLibs);
// ★ 路径不许回到 ld-flags：写回相对路径，应用搬出框架仓就 C1083/LNK2019。
//   这条放在计数之前 —— 全路径不匹配上面的裸库名正则，先报的会是 minLibs 不一致。
if (str_contains($ldFlagsBlock, 'cpp/skia')) {
    fail('build/base.yml 的 ld-flags 又写了 Skia 路径 —— 只许写库名，目录走 drift-build 的 -L');
}
$winLinkedCount = count(array_unique($linkedLibs[1] ?? []));
$platformsPhp = (string) @file_get_contents($root . '/tools/Deps/Platforms.php');
if ($winLinkedCount < 1 || !preg_match("/'minLibs'\s*=>\s*(\d+)/", $platformsPhp, $mm)) {
    fail('无法从 base.yml / Platforms.php 读出 win 链接库数与 minLibs');
}
if ((int) $mm[1] !== $winLinkedCount) {
    fail('Platforms.php 的 win minLibs=' . $mm[1] . ' 与 build/base.yml 实际链接的 '
        . $winLinkedCount . ' 个 skia .lib 不一致 —— 写死的下界会随裁剪漂移，卡死 deps 发布');
}
// ★ deps-v2 不产出独立 jsonreader.lib（fuzz 才用）；harfbuzz.lib 自 deps-v4 起
//   随包产出并显式链接 —— PDF/skshaper 裁掉后它是 drift_text.cc 的 hb_* 唯一来源。
foreach (['jsonreader'] as $ghostLib) {
    if (in_array($ghostLib, $linkedLibs[1] ?? [], true)) {
        fail('build/base.yml 又链接了 ' . $ghostLib . '.lib —— deps-v2 不产出该独立库，会 LNK1181');
    }
}
if (!\in_array('harfbuzz', $linkedLibs[1] ?? [], true)) {
    fail('build/base.yml 缺 harfbuzz.lib —— PDF/skshaper 裁掉后 drift_text.cc 的 hb_* 没人提供');
}
if (!str_contains($skiaScript, 'harfbuzz.cc')) {
    fail('build-skia.sh 没按上游 amalgamation 编译 harfbuzz —— deps 包里不会有 harfbuzz.lib/.a');
}
if (!str_contains($skiaScript, 'HAVE_CONFIG_OVERRIDE_H')) {
    fail('build-skia.sh 编 harfbuzz 时缺 Skia 的 config-override.h 定义 —— 互斥量实现与 Skia 不一致');
}
if (str_contains($skiaScript, 'drift_harfbuzz') || str_contains($skiaScript, 'git checkout -- BUILD.gn')) {
    fail('build-skia.sh 又去改 Skia 源码树注入目标了 —— harfbuzz 应独立按 amalgamation 编译');
}
// ★ 库名与目录是两半，drift-build 必须真的把 Skia 根传下去。
$driftBuildPhp = (string) @file_get_contents($root . '/tools/drift-build.php');
foreach ([
    ["getenv('DRIFT_SKIA_HOME')", 'drift-build 必须从 DRIFT_SKIA_HOME 定位 Skia 根'],
    ["return ['-I', \$real, '-L', \$real . '/out/Release-x64'];", 'drift-build 必须把 Skia 根以 -I / -L 传给 tpc'],
    ['...skiaArgs($root),', 'drift-build 的 tpc 命令行必须带上 Skia 定位参数'],
] as [$needle, $why]) {
    if (!str_contains($driftBuildPhp, $needle)) {
        fail('tools/drift-build.php：' . $why);
    }
}

$bridgeProjects = [
    'build/base.yml' => $baseYml,
    'examples/hello/project.yml' => (string) @file_get_contents($root . '/examples/hello/project.yml'),
    'examples/showcase/project.yml' => (string) @file_get_contents($root . '/examples/showcase/project.yml'),
    'examples/tutorial/project.yml' => (string) @file_get_contents($root . '/examples/tutorial/project.yml'),
    'examples/users/project.yml' => (string) @file_get_contents($root . '/examples/users/project.yml'),
    'examples/watermark/project.yml' => (string) @file_get_contents($root . '/examples/watermark/project.yml'),
    'dev/pacing/project.yml' => (string) @file_get_contents($root . '/dev/pacing/project.yml'),
    'dev/bench/project.yml' => (string) @file_get_contents($root . '/dev/bench/project.yml'),
    'dev/project.yml' => (string) @file_get_contents($root . '/dev/project.yml'),
    'probes/io_pool/project.yml' => (string) @file_get_contents($root . '/probes/io_pool/project.yml'),
];
foreach ($bridgeProjects as $name => $text) {
    if ($name === 'build/base.yml') {
        foreach (['../../cpp-src/x11', '../../cpp-src/win32'] as $path) {
            if (hasIgnoreEntry($text, $path)) {
                fail("{$name} 还在 ignore C++ 桥 {$path} —— 两套 stub 同名，必须在 sources 里按 OS 选");
            }
        }
        if (!hasIgnoreEntry($text, 'vendor/yuan-dian/drift/src/Platform/X11')) {
            fail('build/base.yml 未 ignore X11 PHP 平台实现 —— Windows 产物会把 X11 类全量编进去');
        }
        // base.yml 被各应用共享，路径必须相对**框架包**；写 ../.. 只在示例住在框架仓时成立。
        if (preg_match('/^\s*-\s+\.\.\/\.\.\//m', $text) === 1) {
            fail('build/base.yml 出现 ../.. 路径 —— 它被各应用共享，只能写 vendor/yuan-dian/drift/...');
        }
        continue;
    }
    if (preg_match('/^\s*-\s+\S*cpp-src\s*$/m', $text) === 1) {
        fail("{$name} 仍在 sources 里整目录扫 cpp-src —— 两套 stub 会混编");
    }
    $cppPrefix = frameworkPrefix($text) ?? ($name === 'dev/project.yml' ? '../' : '../../');
    // 示例即真实应用：框架必须从各自的 vendor/ 取，写 ../.. 只在仓库内成立。
    if (str_starts_with($name, 'examples/') && $cppPrefix !== 'vendor/yuan-dian/drift/') {
        fail("{$name} 的框架 sources 必须走 vendor/yuan-dian/drift/...（示例要能搬出仓库）");
    }
    if (!hasConditionalSource($text, $cppPrefix . 'cpp-src/win32', "PHP_OS_FAMILY == 'Windows'")) {
        fail("{$name} 缺 Windows 条件 sources（cpp-src/win32）");
    }
    if (!hasConditionalSource($text, $cppPrefix . 'cpp-src/x11', "PHP_OS_FAMILY == 'Linux'")) {
        fail("{$name} 缺 Linux 条件 sources（cpp-src/x11）");
    }
    $effective = withIncludes($root, $name, $text);
    foreach ([$cppPrefix . 'cpp-src/x11', $cppPrefix . 'cpp-src/win32'] as $path) {
        if (hasIgnoreEntry($effective, $path)) {
            fail("{$name} 还在 ignore {$path} —— C++ 桥靠条件 sources");
        }
    }
    // PHP 平台排除：`build/base.yml` 只覆盖它自己的前缀（`vendor/...`）。仓库内的工程
    // （`dev/`、`probes/`）走相对路径，必须在自己的链上排除，否则 Windows 产物混入 X11 类。
    $x11 = $cppPrefix . 'src/Platform/X11';
    if ($cppPrefix === 'vendor/yuan-dian/drift/') {
        if (hasIgnoreEntry($text, $x11)) {
            fail("{$name} 重复 ignore {$x11} —— 该条已在 build/base.yml");
        }
    } elseif (!hasIgnoreEntry($effective, $x11)) {
        fail("{$name} 未 ignore {$x11} —— Windows 产物会把 X11 类全量编进去");
    }
}
// 应用要能脱离本仓构建：① `vendor/bin/drift` 由根清单的 bin 声明产出；
// ② dev 家族没有 vendor，靠 dev/base.yml 把框架包内路径换回仓库相对路径。
$rootComposer = json_decode((string) @file_get_contents($root . '/composer.json'), true);
if (!in_array('bin/drift', (array) ($rootComposer['bin'] ?? []), true)) {
    fail('composer.json 未声明 bin/drift —— 装进应用的依赖拿不到 vendor/bin/drift');
}
$devBase = (string) @file_get_contents($root . '/dev/base.yml');
foreach (['resource:', 'icon:', 'manifest:', 'ignore:'] as $key) {
    if (!str_contains($devBase, $key)) {
        fail("dev/base.yml 未覆盖 {$key} —— dev 家族没有 vendor，会解析到不存在的框架包内路径");
    }
}
foreach (['dev/project.yml' => 'base.yml', 'dev/bench/project.yml' => '../base.yml', 'dev/pacing/project.yml' => '../base.yml'] as $name => $include) {
    if (preg_match('/^include:\s+' . preg_quote($include, '/') . '\s*$/m', (string) @file_get_contents($root . '/' . $name)) !== 1) {
        fail("{$name} 未 include {$include} —— 会绕过 dev 家族的路径覆盖");
    }
}
// 工具链（doctor / drift-build / drift-dev）经 `tools/autoload.php` 引导 `<仓库根>/vendor/autoload.php`，
// 所以调用它们的 job 必须先装**根**依赖（`third_party/typephp`、`examples/*` 那几步不算）。
// 按 job 分块判，不按整个文件 —— 一份 workflow 里常有多个 runner。
foreach (glob($root . '/.github/workflows/*.yml') ?: [] as $workflowFile) {
    $parts = preg_split('/^  ([A-Za-z0-9_-]+):\s*$/m', (string) @file_get_contents($workflowFile), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    for ($i = 1; $i + 1 < count($parts); $i += 2) {
        $job = $parts[$i];
        $body = $parts[$i + 1];
        if (preg_match('#php tools/(doctor|drift-build|drift-dev)\.php#', $body) !== 1) {
            continue;
        }
        // 根依赖 = 不带 `working-directory:` 也不带 `--working-dir=` 的那一步；
        // 后两种装的是 `third_party/typephp` 或某个示例，替不了根 vendor。
        $rootInstall = false;
        foreach (preg_split('/^      - /m', $body) ?: [] as $step) {
            if (str_contains($step, 'composer install')
                && !str_contains($step, 'working-directory:')
                && !str_contains($step, '--working-dir')
            ) {
                $rootInstall = true;
                break;
            }
        }
        if (!$rootInstall) {
            fail(basename($workflowFile) . " 的 job `{$job}` 调了工具链却没装根依赖 —— 第一步就死在「缺少 vendor/autoload.php」");
        }
        // 编译器仓不提交 composer.lock ⇒ 不缓存就是每次全量解析 + 下载（含 dev-master 包），
        // 而它的 vendor 只由钉住的 TPC_REF 决定 ⇒ 按 ref 缓存即可安全跳过重装。
        if (preg_match('/working-directory:\s+third_party\/typephp/', $body) === 1
            && preg_match('/^\s+path:\s+third_party\/typephp\/vendor\s*$/m', $body) !== 1
        ) {
            fail(basename($workflowFile) . " 的 job `{$job}` 每次重装编译器依赖 —— 按 TPC_REF 缓存 third_party/typephp/vendor");
        }
    }
}
// 组合根单份（A263：平台实现由框架 `PlatformFactory` 选）：`examples/<app>/bin/Bootstrap.php`。
// 禁止再出现 `bin/<os>/Bootstrap.php`（旧形态已迁完）—— 同名类翻译期 Duplicate class，
// 且应用不该再认识平台。
foreach (glob($root . '/examples/*/bin/*/Bootstrap.php') ?: [] as $legacy) {
    fail('组合根必须单份（examples/<app>/bin/Bootstrap.php），发现旧形态：' . substr($legacy, \strlen($root) + 1));
}
// 平台工程文件：每个示例都要有 `project.linux.yml` / `project.macos.yml`（base.yml 是
// MSVC 专属，Linux/macOS 走独立工程；app-gate 按 DRIFT_APP 选应用），`name` 与目录同名。
foreach (glob($root . '/examples/*', GLOB_ONLYDIR) ?: [] as $dir) {
    $app = basename($dir);
    foreach (['linux', 'macos'] as $plat) {
        $file = $dir . '/project.' . $plat . '.yml';
        if (!is_file($file)) {
            fail("examples/{$app} 缺 project.{$plat}.yml —— 平台工程（A263）");
            continue;
        }
        $text = (string) file_get_contents($file);
        if (preg_match('/^name:\s*(\S+)/m', $text, $m) !== 1 || $m[1] !== $app) {
            fail("examples/{$app}/project.{$plat}.yml 的 name 应为 {$app}（复制模板忘改）");
        }
    }
}
if (hasIgnoreEntry($linuxProjYml, 'src/Platform/X11')) {
    fail('probes/linux_x11/project.yml 不能 ignore X11 平台实现 —— 本平台的实现必须编进去');
}
if (!hasIgnoreEntry($linuxProjYml, 'src/Platform/Win32')) {
    fail('probes/linux_x11/project.yml 未 ignore Win32 PHP 平台实现 —— ELF 会把 Win32 类全量编进去');
}
if (!preg_match('/^cp\s+"\$probe_dir\/project\.yml"\s+"\$ws\/project\.yml"\s*$/m', $linuxBuildSh)) {
    fail('build.sh 没复制正式 project.yml —— 又退回 heredoc 临时配置，判据管不到');
}
if (!str_contains($linuxBuildSh, 'timeout --signal=TERM')) {
    fail('build.sh 的 wait 没有超时上界 —— 应用卡住会把 job 挂到 workflow 上限');
}
// 失败文本要能变成 Actions 注解，否则 [FAIL] 埋在几百行编译输出里没人看见。
if (!str_contains($linuxBuildSh, '::error title=')) {
    fail('build.sh 失败没挂 ::error 注解 —— CI 里只能翻日志找 [FAIL]');
}
// 后台进程必须走 trap 收尸：提前退出时残留的 ELF 会一直占 DISPLAY 与 CPU。
if (!str_contains($linuxBuildSh, 'trap cleanup EXIT')) {
    fail('build.sh 缺 trap cleanup EXIT —— 异常退出会留下孤儿进程');
}
if (!str_contains($linuxBuildSh, 'tail -f "$ws/run.log"')) {
    fail('build.sh 没把应用输出同步到 job 日志 —— XSendEvent 之后无法定位卡点');
}
if (!str_contains($linuxBuildSh, '${DRIFT_X11_TIMEOUT:-90}')) {
    fail('build.sh 的超时门限没有默认值 —— 无法在 CI 90s 与本地快测间切换');
}
if (!str_contains($linuxBuildSh, '/proc/$target/wchan') || !str_contains($linuxBuildSh, 'watch.log')) {
    fail('build.sh 缺内核态 watchdog —— 应用卡住时无法区分死循环/锁死锁/等事件');
}
// ★ 采样的必须是应用进程，不是 timeout 包装进程：GNU timeout 会 fork+exec，
//   `$!` 拿到的是包装进程，它的 utime 恒接近 0 ⇒ 用旧口径判"死循环"永远判不出来。
if (!str_contains($linuxBuildSh, 'app_pid_of') || !str_contains($linuxBuildSh, '/task/$1/children')) {
    fail('watchdog 没解析出应用子进程 —— 采的是 timeout 包装进程，utime 恒 0，判不出死循环');
}
if (!str_contains($linuxBuildSh, 'VmRSS')) {
    fail('watchdog 没采 VmRSS —— 区分不了「纯 CPU 空转」与「分配失控」');
}
// 栈才是归因依据：utime 只说在烧 CPU，bt 说烧在哪一行。
if (!str_contains($linuxBuildSh, 'thread apply all bt')
    || !str_contains($linuxBuildSh, 'DRIFT_X11_GDB')) {
    fail('build.sh 卡死时不抓 C++ 栈 —— 只能知道卡了，不知道为什么卡');
}
if (!str_contains($linux, 'kernel.yama.ptrace_scope=0')) {
    fail('linux-build.yml 没放开 ptrace_scope —— gdb 无法 attach 非后代进程，栈永远是空的');
}
// 24.04 镜像自带 needrestart：apt 升级到它管的包时会弹交互式对话框挂死整步。
// 同时 apt 必须有上界，否则卡住就是 45 分钟静默超时（实测踩到过 9 分钟无输出）。
if (!str_contains($linux, 'NEEDRESTART_SUSPEND')) {
    fail('linux-build.yml 的 apt 没关 needrestart —— 24.04 上会弹交互式对话框挂死');
}
if (!str_contains($linux, 'timeout 600 sudo env $APT_ENV apt-get install')) {
    fail('linux-build.yml 的 apt-get install 没有超时上界 —— 卡住会烧到 job 超时');
}
// 不加 --no-install-recommends 时 apt 会为 fluxbox 拉 ghostscript/feh/menu 等 44 个包、
// 67.3 MB，在镜像抖动时单步就能吃掉十分钟以上。
// 锚点必须带命令行前缀：只写 `--no-install-recommends` 会被上面那段注释满足（判据静态失效）。
if (!str_contains($linux, 'apt-get install --yes --no-install-recommends')) {
    fail('linux-build.yml 的 apt 没关 recommends —— fluxbox 会拖进 ghostscript 等无关包');
}
// GITHUB_ENV 只对后续 step 生效：本 step 内起的 fluxbox 必须靠 export 拿到 DISPLAY，
// 否则它 "Couldn't connect to XServer passing null display" 立刻退出，而门继续跑 ——
// 于是"加了 WM"的对照实验其实是空跑（这个坑真实发生过一轮）。
if (!str_contains($linux, 'export DISPLAY=:99')) {
    fail('linux-build.yml 的 Xvfb 步没有 export DISPLAY —— 同 step 里的 fluxbox 会连不上 X 直接退出');
}
if (!str_contains($linux, 'Acquire::Retries=5')) {
    fail('linux-build.yml 的 apt 没有重试/短超时 —— 镜像抖动时会干等');
}
$linuxMainPhp = (string) @file_get_contents($root . '/probes/linux_x11/app/main.php');
$x11ProviderPhp = (string) @file_get_contents($root . '/src/Platform/X11/X11SurfaceProvider.php');
$x11PlatformPhp = (string) @file_get_contents($root . '/src/Platform/X11/X11Platform.php');
foreach (['shown', 'viewport', 'surface ready', 'attached', '[BACKEND]', '[FONT]'] as $stage) {
    if (!str_contains($linuxMainPhp, $stage)) {
        fail("probe 缺少 {$stage} 阶段标记 —— 初始化卡住时无法定位到具体调用");
    }
}
// `[BACKEND]` 必须问**已取到的表面**，不能只凭 function_exists 猜桥。
if (!str_contains($linuxMainPhp, '$surface = $provider->surface();')) {
    fail('probe 没先取表面就问 backend —— `$surface` 未定义会直接崩在 [BACKEND] 之前');
}
// [PROBE] 细分打标已完成使命（真凶最终靠 WM 就绪检查 + 失败 artifact 定位），留着只是噪声。
if (str_contains($linuxMainPhp, '[PROBE]')) {
    fail('probe 又塞回 [PROBE] 打标 —— 已完成使命，留着只是噪声');
}
// ★ 反向锚点：probe 的"attach 前手动 resize"是绕过，会让 probe PASS 掩盖真实应用首帧空白。
//   尺寸必须由框架侧自己取，probe 只验证框架行为。
if (preg_match('/->resize\s*\(/', $linuxMainPhp)) {
    fail('probe 又在 attach 前手动 resize —— 会掩盖 CanvasSurface 初始 0×0 的真实缺陷');
}
if (!str_contains($x11ProviderPhp, 'clientSize(') || !str_contains($x11ProviderPhp, '->resize(')) {
    fail('X11SurfaceProvider 创建表面时没按客户区定尺寸 —— 真实应用首帧会是 0×0 空白');
}
if (preg_match('/new X11SurfaceProvider\(\s*\$windowHandle,\s*\$this->displayHost\(\)/', $x11PlatformPhp) !== 1) {
    fail('X11Platform 没把窗口宿主传给 surface provider —— 尺寸来源与 screen 不是单点');
}
if (!str_contains($x11PlatformPhp, '$this->renderer')) {
    fail('X11Platform 没把后端偏好传给 surface provider —— 显式 soft 会被静默吞掉');
}
fwrite(STDOUT, '  ok     C++ 桥按 OS 选 sources，PHP 平台实现双向 ignore：' . count($bridgeProjects) . " 份工程无混编\n");

// ── X11 侧真正消费 Skia 产物 ─────────────────────────────────────────
// 只编出 .a 不算接上渲染后端。这里守住四段链路：surface 用 SkiaCanvas、
// provider 有桥就切过去、C++ 桥跨平台且只收 fontKey（字体发现归 PHP）、工程真的链 13 个 .a。
$x11PresenterPhp = (string) @file_get_contents($root . '/src/Platform/X11/X11Presenter.php');
$rgbaPresenterPhp = (string) @file_get_contents($root . '/src/Rendering/RgbaPresenter.php');
$canvasSurfacePhp = (string) @file_get_contents($root . '/src/Rendering/CanvasSurface.php');
$appShellPhp = (string) @file_get_contents($root . '/src/App/AppShell.php');
$appScopePhp = (string) @file_get_contents($root . '/src/App/AppScope.php');
$fontLocatorPhp = (string) @file_get_contents($root . '/src/Text/FontLocator.php');
$renderBackendPhp = (string) @file_get_contents($root . '/src/Rendering/RenderBackend.php');
$skiaBridgeCc = (string) @file_get_contents($root . '/cpp-src/skia/drift_skia.cc');
$x11PresentCc = (string) @file_get_contents($root . '/cpp-src/x11/drift_x11.cc');
// toRgba() 给的是逐字节 RGBA，XImage 的 32bpp masks 是 R=0xff0000/G=0xff00/B=0xff。
// 打包时必须把 R 放进 bits 16-23；照抄 Win32 的 BGRA 口径会得到整体红蓝互换
// （#009688 显示成 #889600）—— 几何、字体、事件全对，只有颜色错，极难归因。
if (!str_contains($x11PresentCc, '0xff000000u | ((uint32_t)src[i*4] << 16)')) {
    fail('X11 贴屏没把 RGBA 的 R 打包进 XImage 的 bits 16-23 —— 整套配色会红蓝互换');
}
if (str_contains($x11PresentCc, '((uint32_t)src[i*4+2] << 16)')) {
    fail('X11 贴屏又按 BGRA 打包了 —— 那是 Win32 SetDIBitsToDevice 的口径，Xlib 不是');
}
$x11SkiaAnchors = [
    [$x11PresenterPhp, 'extends RgbaPresenter', 'X11 presenter 必须走共用的 RGBA 贴屏链'],
    [$x11PresenterPhp, 'drift_x11_present(', 'X11 presenter 必须走 X11 贴屏桥'],
    [$rgbaPresenterPhp, '->toRgba()', 'RGBA presenter 必须取回像素（Xlib 没有零拷贝直贴）'],
    [$canvasSurfacePhp, '->dispose()', '表面必须释放持久画布（Presenter 只贴屏，不再负责释放）'],
    [$appShellPhp, '->surface?->release()', '关窗必须经 AppShell 释放表面（画布与光栅缓存不能等进程退出）'],
    [$x11ProviderPhp, 'new CanvasSurface(', 'provider 必须造统一表面，不再各写一份生命周期'],
    [$x11ProviderPhp, 'new X11Presenter(', 'provider 必须按平台装配 presenter'],
    // 字体发现/字形身份归 PHP 后，桥只认 fontKey + glyphId；旧锚点守的是 C++ 自己
    // 平台判断 + 找字体，那套真值源已经退役，留着只会让桥长回平台分叉还判绿。
    [$skiaBridgeCc, 'String fontKey', 'Skia 桥必须按 fontKey 取字形身份（不再自行选面）'],
    [$appScopePhp, 'FontLocator::fontFiles(', '字体文件必须由 PHP 侧 FontLocator 发现并注入文本系统'],
    [$fontLocatorPhp, 'public static function fontFiles(', 'FontLocator 必须保留字体发现入口'],
    [$linuxProjYml, '- -Icpp/skia-linux', 'Linux 工程必须把 Skia artifact 根作为 include 根'],
    [$linuxProjYml, '- -lskia', 'Linux 工程必须链 libskia.a'],
    [$linuxProjYml, '- -lharfbuzz', 'Linux 工程必须链 libharfbuzz.a（drift_text.cc 的 hb_*）'],
    [$linuxProjYml, '- -lfontconfig', 'libskia.a 引用 Fc*，必须链 fontconfig'],
    [$linuxProjYml, '- -Wl,--start-group', '13 个静态库必须成组链接，避开手写顺序的反向依赖'],
    [$linuxProjYml, '- -Wl,--end-group', '静态库组必须闭合'],
    [$linuxBuildSh, 'skia_home="${DRIFT_SKIA_HOME:-$repo/cpp/skia-linux}"', 'build.sh 必须接收 artifact 路径'],
    [$linuxBuildSh, 'cpp-src/skia/drift_skia.cc', 'build.sh 必须把 Skia 桥复制进隔离工作区'],
    [$linuxBuildSh, "ldconfig -p | awk '/libfontconfig\\.so\\.1/", 'build.sh 必须从运行时库现场建 linker 软链'],
    [$linuxBuildSh, 'Linux Skia 产物缺失', '缺产物必须响亮失败，不能静默退回软光栅'],
    [$linuxBuildSh, "grep -q '\\[BACKEND\\] skia'", 'build.sh 必须断言 probe 真用了 Skia 后端'],
    [$linuxBuildSh, "grep -q '\\[FONT\\] ready=1'", 'build.sh 必须断言目录字体已就绪（否则文字静默消失）'],
    [$linuxBuildSh, '找不到目录字体', 'build.sh 必须把 Skia 的字体缺失诊断当成失败'],
    // A159：取包公开匿名、没有任何 token 路径；GH_TOKEN 只给 artifact 分支的 gh run download。
    [$linux, 'GH_TOKEN: ${{ github.token }}', 'artifact 分支用 Actions 内置 token，无需用户配置'],
    [$linux, 'gh run download "$run_id"', '发版链路仍可用显式 run id 取 build-only artifact'],
];
foreach ($x11SkiaAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('X11 接 Skia 链路断裂：' . $label . '（' . $needle . '）');
    }
}
// 共享 Skia 桥的平台/字体真值反向判据：正向锚点只保证 fontKey 入口还在，
// 反向锚点才拦得住"字体发现或 Windows 头又搬回 C++"导致的三平台分叉。
foreach (['#include <windows.h>' => 'Windows 专属头混进共享 Skia 桥',
          '/proc/self/exe' => 'C++ 桥又自行找字体（真值源应与 PHP FontLocator 单份）'] as $needle => $label) {
    if (str_contains($skiaBridgeCc, $needle)) {
        fail('X11 接 Skia 链路断裂：' . $label . '（' . $needle . '）');
    }
}
// 这些库是裁剪时被判定为零引用的；一旦有人把它们写回 Linux 链接清单，
// 就是在给不需要的模块重新付体积，且会绕开 13 个 .a 的产物契约。
foreach (['- -licu', '- -lskottie', '- -lsksg', '- -lskparagraph', '- -lskshaper'] as $needle) {
    if (str_contains($linuxProjYml, $needle)) {
        fail('Linux project.yml 又链回已裁剪的库 ' . $needle . ' —— 与 base.yml 的零引用裁决冲突');
    }
}
if (str_contains($x11PresenterPhp, 'drift_win_present')) {
    fail('X11 presenter 混进了 Win32 直贴桥 —— 两套 present ABI 不通用');
}
fwrite(STDOUT, '  ok     X11 真正消费 Skia：' . count($x11SkiaAnchors) . " 个链路环节 + 裁剪库反向判据\n");

// ── 后端选择收口 ─────────────────────────────────────────────────────
// 三平台各有自己的 provider / Platform，历史上一个只认偏好、另一个只认探测 ——
// 两边都缺一半。收口后判据必须成对：认 `RenderBackend`、且不再内联探测。
// ★ 反向锚点比正向重要：有人把 `function_exists()` 抄回 provider 时，正向锚点
//   可能仍然通过（provider 里还留着 RenderBackend 调用），只有反向锚点会红。
$backendSelect = [
    'Win32' => [
        $root . '/src/Platform/Win32/Win32SurfaceProvider.php',
        $root . '/src/Platform/Win32/Win32Platform.php',
        '/new Win32SurfaceProvider\(\s*\$windowHandle,\s*\$this->renderer\s*\)/',
    ],
    'X11' => [
        $root . '/src/Platform/X11/X11SurfaceProvider.php',
        $root . '/src/Platform/X11/X11Platform.php',
        '/new X11SurfaceProvider\(\s*\$windowHandle,\s*\$this->displayHost\(\),\s*\$this->renderer\s*,?\s*\)/',
    ],
    'macOS' => [
        $root . '/src/Platform/Macos/MacosSurfaceProvider.php',
        $root . '/src/Platform/Macos/MacosPlatform.php',
        '/new MacosSurfaceProvider\(\s*\$windowHandle,\s*\$this->displayHost\(\),\s*\$this->renderer\s*,?\s*\)/',
    ],
];
foreach ($backendSelect as $name => [$providerPath, $platformPath, $construct]) {
    $providerPhp = (string) @file_get_contents($providerPath);
    $platformPhp = (string) @file_get_contents($platformPath);
    if (!str_contains($providerPhp, 'RenderBackend::resolve(')) {
        fail("{$name} 的 provider 没走 RenderBackend —— 三平台各写一份选后端，改漏一处就分叉");
    }
    if (str_contains($providerPhp, "function_exists('drift_skia_canvas_create')")) {
        fail("{$name} 的 provider 又内联了桥探测 —— 探测只许住在 RenderBackend（偏好与可用性两个维度不能分家）");
    }
    if (!str_contains($providerPhp, 'new CanvasSurface(')) {
        fail("{$name} 的 provider 没造统一表面 —— resize / 底色 / 清屏又会各抄一份");
    }
    if (!str_contains($providerPhp, 'Presenter(')) {
        fail("{$name} 的 provider 没装配平台 presenter —— 贴屏路径会散回表面类");
    }
    if (preg_match($construct, $platformPhp) !== 1) {
        fail("{$name}Platform 没把后端偏好真正传给 provider —— 显式 Soft 会被静默吞掉");
    }
}
if (!str_contains($renderBackendPhp, 'enum RenderBackend: string')) {
    fail('RenderBackend 不再是 enum —— 未知后端名会重新变成静默降级');
}
if (!str_contains($renderBackendPhp, "function_exists('drift_skia_canvas_create')")) {
    fail('RenderBackend 不再运行期探测 Skia 桥 —— 纯 PHP 下默认 Skia 会调不存在的函数');
}
if (!str_contains($renderBackendPhp, '$probe !== null')) {
    fail('RenderBackend 的探测不可注入 —— "有桥 / 无桥"只能靠真删桥来测');
}
fwrite(STDOUT, "  ok     后端选择收口：enum + 可注入探测，3 平台统一表面与 presenter\n");

// ── X11 输入桥：char / wheel 必须真到框架 ───────────────────────────────
// Windows 桥有 WM_CHAR → KeyEvent::character() 与 WM_MOUSEWHEEL → ScrollEvent；
// X11 桥若只吐 key/pointer，TextField 就打不了字、滚轮只会造成假点击 ——
// 这两样几何和颜色全对也看不出来，必须有端到端锚点。
$x11SendInputPy = (string) @file_get_contents($root . '/probes/linux_x11/send_input.py');
$x11InputAnchors = [
    // C++ 桥：有 XIC 走 XIM（XFilterEvent / Xutf8LookupString），无 XIC 退回 KeySym 键位表
    [$x11PresentCc, 'utf8FromKeySym', 'X11 桥缺 KeySym→UTF-8 映射'],
    [$x11PresentCc, 'g_pendingText', 'X11 桥缺 key→char 暂存（一次 XNextEvent 只吐一条事件）'],
    [$x11PresentCc, 'XFilterEvent', 'X11 桥缺 XIM 组字键过滤 —— 组字中的键会漏进输入框'],
    [$x11PresentCc, 'Xutf8LookupString', 'X11 桥缺 XIM 提交串读取 —— 输入法上屏会丢字'],
    [$x11PresentCc, '0x01000000UL', 'X11 桥缺 Unicode keysym 映射（输入法上屏会丢字）'],
    [$x11PresentCc, 'out.set("type", "char")', 'X11 桥不吐 char 事件 —— TextField 永远打不了字'],
    [$x11PresentCc, 'out.set("type", "wheel")', 'X11 桥不吐 wheel 事件 —— 滚轮退化成假点击'],
    [$x11PresentCc, 'ev.button.button >= 4 && ev.button.button <= 7', 'X11 桥没拦滚轮按钮 —— 会产生 pointer down/up'],
    [$x11PresentCc, 'case 0xffbe: return "F1"', 'keyName 缺 F1..F12 映射（功能键做不了加速键）'],
    // PHP 翻译
    [$x11PlatformPhp, "if (\$type === 'char')", 'X11Platform 没接 char 事件'],
    [$x11PlatformPhp, 'KeyEvent::character(', 'char 没翻译成可插入文本'],
    [$x11PlatformPhp, "if (\$type === 'wheel')", 'X11Platform 没接 wheel 事件'],
    [$x11PlatformPhp, 'ScrollEvent::make(', 'wheel 没翻译成 ScrollEvent'],
    [$x11PlatformPhp, 'Axis::Horizontal', 'wheel 没处理横轴'],
    // probe 与构建脚本
    [$linuxMainPhp, 'dispatchInput(InputEvent $event', 'probe 没观测派发到框架的输入'],
    [$linuxMainPhp, '[INPUT] char=', 'probe 没打印 char 标记 —— 断言没有锚点'],
    [$linuxMainPhp, '[INPUT] scroll delta=', 'probe 没打印 wheel 标记 —— 断言没有锚点'],
    [$linuxBuildSh, 'send_input.py', 'build.sh 没注入真实键鼠事件'],
    [$linuxBuildSh, "grep -q '\\[INPUT\\] char=a'", 'build.sh 没断言文本输入到框架'],
    [$linuxBuildSh, "grep -q '\\[INPUT\\] scroll delta=-1 axis=vertical'", 'build.sh 没断言竖轮前推及符号'],
    [$linuxBuildSh, "grep -q '\\[INPUT\\] scroll delta=1 axis=vertical'", 'build.sh 没断言竖轮后推及符号'],
    [$x11SendInputPy, 'XSendEvent', '注入脚本必须直接投递原生事件（XTest 会被 WM 抢走焦点）'],
    [$x11SendInputPy, 'XKeysymToKeycode', '按键注入必须用 keysym→keycode 映射'],
    [$x11SendInputPy, 'struct.pack_into', '必须按真实 XKeyEvent 布局填字段（state@80 / keycode@84）'],
];
foreach ($x11InputAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('X11 输入桥断裂：' . $label . '（' . $needle . '）');
    }
}
// 反向锚点：ButtonPress/Release 一旦合并处理，滚轮就同时产生 pointer down/up。
if (str_contains($x11PresentCc, 'case 4: case 5:')) {
    fail('X11 桥又把 ButtonPress/Release 合并处理 —— 滚轮会退化成假点击');
}
fwrite(STDOUT, '  ok     X11 输入桥 char/wheel：' . count($x11InputAnchors) . " 个链路环节 + 滚轮反向判据\n");

// ── X11 IO 池：core 池体 + 自管道唤醒 + ThreadTaskHost 端到端 ──────────
// Windows 侧 ThreadTaskHost 靠 PostMessageW 唤醒；X11 侧若只剩空实现，
// ThreadTaskHost 会静默不可用（submit 恒 false、poll 恒空）—— 界面照常渲染，
// 只有异步任务永不结算，属于"不报错、只是没效果"的静默缺口。这里从五个文件
// 交叉锚定整条链路：池体编进工程、钩子在 start 之前装、wait 吐 wake、
// PHP 翻译 wake→Woken、probe 与 build.sh 有真判据。
$x11IoWakeCc = (string) @file_get_contents($root . '/cpp-src/x11/io_wake.cc');
$x11IoWakeH = (string) @file_get_contents($root . '/cpp-src/x11/io_wake.h');
$coreIoPoolCc = (string) @file_get_contents($root . '/cpp-src/core/io_pool.cc');
$coreIoPoolH = (string) @file_get_contents($root . '/cpp-src/core/io_pool.h');
$ioPoolProjYml = (string) @file_get_contents($root . '/probes/linux_x11/project.yml');
$x11IoAnchors = [
    // 池体是平台无关的那一份（不许在 x11 里另写一套线程/队列）
    [$coreIoPoolH, 'using WakeFn = void (*)(void *ctx)', 'core 池体缺 WakeFn 钩子声明'],
    [$coreIoPoolCc, 'setWakeHook(', 'core 池体缺 setWakeHook 实现'],
    [$x11PresentCc, '../core/io_pool.h', 'drift_x11.cc 没引 core 池体头'],
    [$x11PresentCc, 'drift::io::setWakeHook', 'X11 桥没装唤醒钩子'],
    // 自管道：非阻塞 pipe，worker 写、UI drain
    [$x11IoWakeH, 'ioWakeReadFd', '自管道缺读端 fd 暴露（select 无法监听）'],
    [$x11IoWakeCc, 'O_NONBLOCK', '管道未设非阻塞 —— 满时 worker 会卡死'],
    [$x11IoWakeCc, '::pipe(fds)', '自管道没真建 pipe'],
    [$x11PresentCc, 'drift::x11::ioWakeNotify()', '唤醒钩子没写管道'],
    // wait 吐 wake + 真事件优先 + 不丢唤醒
    [$x11PresentCc, 'out.set("type", "wake")', 'wait 不吐 wake 事件 —— X11Platform 翻译分支永不被触发'],
    [$x11PresentCc, 'g_wakePending', '缺唤醒暂存 —— 被真事件抢先时那条唤醒会丢'],
    [$x11PresentCc, 'XPending(d) > 0', 'wait 没让真事件优先于 IO 唤醒'],
    [$x11PresentCc, 'FD_SET(wakeFd, &fds)', 'select 没监听唤醒管道读端'],
    // ABI 转发：不再是空实现
    [$x11PresentCc, 'drift::io::submit(', 'drift_io_submit 没转发到池体'],
    [$x11PresentCc, 'drift::io::poll()', 'drift_io_poll 没转发到池体'],
    [$x11PresentCc, 'drift::io::stop()', 'drift_io_stop 没转发到池体'],
    // 工程接线：core 编进 probe，build.sh 复制两份源
    [$ioPoolProjYml, '- core', 'probe 工程没把 core/ 列入 sources —— io_pool.cc 不会被编译'],
    [$linuxBuildSh, 'cpp-src/core/io_pool.cc', 'build.sh 没复制 core/io_pool.* —— 链接不到池体'],
    [$linuxBuildSh, 'cpp-src/x11/io_wake.cc', 'build.sh 没复制 x11/io_wake.* —— 链接不到唤醒钩子'],
    // PHP 翻译（已存在的分支，锚住不许被删）
    [$x11PlatformPhp, "if (\$type === 'wake')", 'X11Platform 没接 wake 事件'],
    [$x11PlatformPhp, 'WakeReason::Woken', 'wake 没翻译成 Woken'],
    // probe 与构建脚本的真判据
    [$linuxMainPhp, 'probeIoPool(', 'probe 没跑 IO 池判据'],
    [$linuxMainPhp, '[IO] wake woken=', 'probe 没打唤醒计数锚点'],
    [$linuxMainPhp, 'ThreadTaskHost', 'probe 没验 ThreadTaskHost 端到端'],
    [$linuxBuildSh, "grep -q '\\[IO\\] wake woken=8/8'", 'build.sh 没断言 8/8 唤醒'],
    [$linuxBuildSh, "grep -q '\\[IO\\] e2e sleep=20 echo=hi errors=none'", 'build.sh 没断言 ThreadTaskHost 结算值'],
    [$linuxBuildSh, "grep -q '\\[IO\\] threads_after_stop=0'", 'build.sh 没断言关池'],
];
foreach ($x11IoAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('X11 IO 池链路断裂：' . $label . '（' . $needle . '）');
    }
}
// 反向锚点：X11 桥里不许再现空实现（旧 submit 的 `(void)id; (void)handler;`
// 吞参 + 恒 false、旧 poll 的恒空串）。用函数体形状而非裸 `return false;`
// ——后者会命中 is_alive 的合法空指针检查。
if (str_contains($x11PresentCc, '(void)id; (void)handler;')) {
    fail('drift_x11.cc 里又有 submit 吞参恒 false 的空实现 —— ThreadTaskHost 会静默不可用');
}
if (preg_match('/php_drift_io_poll\s*\([^)]*\)\s*\{\s*return\s+String\(""\)/', $x11PresentCc)) {
    fail('drift_x11.cc 里又有 poll 恒空串的空实现 —— IO 完成结果会被吞掉');
}
fwrite(STDOUT, '  ok     X11 IO 池 + ThreadTaskHost：' . count($x11IoAnchors) . " 个链路环节 + 空实现反向判据\n");

// ── X11 图片解码：Skia codec 解 PNG/JPEG/WebP（与 win32/WIC 同契约）─────
// 缺了它 Linux 只能走纯 PHP PNG 路径：AI 出图多是 jpg ⇒ 界面显示占位图，
// 而几何/布局/事件全对，属"不报错、只是图出不来"的静默缺口。锚定整条链路：
// 解码实现用 SkCodec + RGBA 直出、ABI 包装、stub 声明、工程复制、probe 判据。
$x11DecodeCc = (string) @file_get_contents($root . '/cpp-src/x11/image_decode.cc');
$x11DecodeH = (string) @file_get_contents($root . '/cpp-src/x11/image_decode.h');
$x11StubPhp = (string) @file_get_contents($root . '/cpp-src/x11/drift_x11.stub.php');
$imageDecodeAnchors = [
    // 解码实现：Skia codec + 解码期缩放 + RGBA 直出
    [$x11DecodeH, 'decodeImageToRgba', '解码接口缺失'],
    [$x11DecodeCc, 'include/codec/SkCodec.h', '没引 Skia codec 头'],
    [$x11DecodeCc, 'SkCodec::MakeFromData', '没用 SkCodec 建解码器'],
    [$x11DecodeCc, 'std::lround(', '没自己算精确目标尺寸（依赖 codec 粒度会让 maxWidth 静默失效）'],
    [$x11DecodeCc, 'SkCodec::kInvalidScale', '缺缩放回退分支（codec 拒绝小图缩放时会静默不缩）'],
    [$x11DecodeCc, 'kRGBA_8888_SkColorType', '没用 RGBA 输出格式'],
    [$x11DecodeCc, 'kUnpremul_SkAlphaType', '用了预乘 alpha —— 颜色会偏暗'],
    [$x11DecodeCc, 'codec->getPixels(', '没取像素'],
    [$x11DecodeCc, 'outRgba.assign(', '没把字节写回输出（assign 保留 \0）'],
    // ABI 包装 + stub 声明
    [$x11PresentCc, 'php_drift_image_decode', 'drift_x11.cc 没做解码 ABI 包装'],
    [$x11PresentCc, 'drift::x11::decodeImageToRgba(', 'ABI 没转发到解码实现'],
    [$x11StubPhp, 'function drift_image_decode(', 'x11 stub 没声明解码函数 —— php 侧静态调用编不过'],
    // 工程接线
    [$linuxBuildSh, 'cpp-src/x11/image_decode.cc', 'build.sh 没复制解码实现到隔离工程'],
    // probe 判据（三格式 + 通道序 + 缩放 + 失败路径）
    [$linuxMainPhp, 'probeImageDecode(', 'probe 没跑解码判据'],
    [$linuxMainPhp, "const PNG_8X8", 'probe 没内嵌 PNG 测试图'],
    [$linuxMainPhp, "const WEBP_8X8", 'probe 没内嵌 WebP 测试图'],
    [$linuxMainPhp, "const JPG_8X8", 'probe 没内嵌 JPEG 测试图'],
    [$linuxMainPhp, 'drift_image_decode($paths[\'png\'], 4)', 'probe 没验 maxWidth 缩放'],
    [$linuxBuildSh, "grep -q '\\[DEC\\] jpg 8x8 bytes=256'", 'build.sh 没断言 JPEG 解码（核心价值）'],
    [$linuxBuildSh, "grep -q '\\[DEC\\] png red(R=255,B=0) blue(R=0,B=255)'", 'build.sh 没断言通道序'],
    [$linuxBuildSh, "grep -q '\\[DEC\\] scaled maxWidth=4 => 4x4 bytes=64'", 'build.sh 没断言缩放'],
    [$linuxBuildSh, "grep -q '\\[DEC\\] missing=empty'", 'build.sh 没断言失败路径'],
];
foreach ($imageDecodeAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('X11 图片解码链路断裂：' . $label . '（' . $needle . '）');
    }
}
fwrite(STDOUT, '  ok     X11 图片解码 Skia codec：' . count($imageDecodeAnchors) . " 个链路环节\n");

// ── X11 窗口管理：ICCCM 最小尺寸 / EWMH 最大化 / ICCCM 最小化 ──────────
// 这三项此前在 X11WindowHost 是空实现/常量 false —— 应用读回永远"不支持"，
// 属静默缺口。锚定整条读写闭环：桥函数 + 读回 + stub + WindowHost 去 no-op +
// probe 判据 + build.sh grep。反向锚点禁止空实现回潮。
$x11HostPhp = (string) @file_get_contents($root . '/src/Platform/X11/X11WindowHost.php');
$x11WmAnchors = [
    // 桥：写侧 ICCCM/EWMH + 读侧属性
    [$x11PresentCc, 'XSetWMNormalHints(', 'setMinSize 没写 XSizeHints'],
    [$x11PresentCc, 'XMoveResizeWindow(', 'place 没调 XMoveResizeWindow'],
    [$x11PresentCc, '_NET_WM_STATE_MAXIMIZED_VERT', '最大化没用 EWMH 状态'],
    [$x11PresentCc, 'CLIENT_MESSAGE', '最大化/最小化没发 ClientMessage 给 WM'],
    [$x11PresentCc, 'XIconifyWindow(', 'minimize 没调 XIconifyWindow'],
    [$x11PresentCc, 'php_drift_x11_window_state', '缺读回函数 —— probe 无法验真实 X 属性'],
    [$x11PresentCc, 'XGetWindowProperty(', '读回没从 X server 取属性'],
    [$x11PresentCc, 'WM_STATE', '读回没验最小化状态'],
    [$x11PresentCc, 'X11_SUBSTRUCTURE_REDIRECT', 'ClientMessage 没发对事件掩码（WM 收不到）'],
    // stub 声明（AOT 静态调用要声明）
    [$x11StubPhp, 'function drift_x11_set_min_size(', 'stub 缺 set_min_size'],
    [$x11StubPhp, 'function drift_x11_place_window(', 'stub 缺 place_window'],
    [$x11StubPhp, 'function drift_x11_maximize_toggle(', 'stub 缺 maximize_toggle'],
    [$x11StubPhp, 'function drift_x11_minimize(', 'stub 缺 minimize'],
    [$x11StubPhp, 'function drift_x11_window_state(', 'stub 缺 window_state'],
    // WindowHost 去 no-op
    [$x11HostPhp, 'drift_x11_set_min_size(', 'setMinSize 还是 no-op'],
    [$x11HostPhp, 'drift_x11_place_window(', 'place 还是 no-op'],
    [$x11HostPhp, 'drift_x11_maximize_toggle(', 'maximizeToggle 还是 no-op'],
    [$x11HostPhp, 'drift_x11_minimize(', 'minimize 还是 no-op'],
    [$x11HostPhp, 'drift_x11_window_position(', 'position 还是恒 null'],
    [$x11HostPhp, "state['max_v'] ?? false", 'isMaximized 没读真实状态'],
    // probe + build.sh
    [$linuxMainPhp, 'probeWindowManagement(', 'probe 没跑窗口管理判据'],
    [$linuxMainPhp, 'createWindow(\'WM Probe\'', '判据没用独立临时窗口（会干扰主窗口关窗）'],
    [$linuxMainPhp, "\$win->setMinSize(\$tmp, 400, 300)", 'probe 没设最小尺寸'],
    [$linuxMainPhp, 'drift_x11_window_state($tmp)', 'probe 没读回 X 属性'],
    [$linuxBuildSh, "grep -q '\\[WM\\] min 400x300'", 'build.sh 没断言最小尺寸'],
    [$linuxBuildSh, "grep -q '\\[WM\\] max_v=1 max_h=1 isMaximized=1'", 'build.sh 没断言 EWMH 最大化'],
    [$linuxBuildSh, "grep -q '\\[WM\\] iconic=1'", 'build.sh 没断言最小化'],
    [$linuxBuildSh, "grep -q '\\[WM\\] RESULT: PASS'", 'build.sh 没断言窗口管理整体通过'],
];
foreach ($x11WmAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('X11 窗口管理链路断裂：' . $label . '（' . $needle . '）');
    }
}
// 反向锚点：WindowHost 里不许再有 position 恒 null / isMaximized 恒 false。
if (preg_match('/function position\([^)]*\): \?Point\s*\{\s*return null;/s', $x11HostPhp)) {
    fail('X11WindowHost::position() 又变回恒 null —— 窗口位置持久化会静默失效');
}
if (preg_match('/function isMaximized\([^)]*\): bool\s*\{\s*return false;/s', $x11HostPhp)) {
    fail('X11WindowHost::isMaximized() 又变回恒 false —— 最大化状态永远读不到');
}
fwrite(STDOUT, '  ok     X11 窗口管理 ICCCM/EWMH：' . count($x11WmAnchors) . " 个链路环节 + 空实现反向判据\n");

// ── X11 窗口失活：FocusOut → deactivate → WindowDeactivatedEvent ──────
// 这个类 + 消费者在框架层早已就绪（Win32 WM_ACTIVATE 已通），但 X11 桥此前
// 既没订阅 FocusChangeMask 也不处理 FocusOut ⇒ 用户 Alt+Tab 切走时
// capture/gesture/drag 手势收口信号全断（拖到一半切走 ⇒ 控件永久卡在拖动中）。
// 锚定整条链：桥订阅 + case + detail 过滤 + translate + probe 注入 + build.sh grep。
$x11DeactivateAnchors = [
    // 桥：订阅 FocusChangeMask（不订阅 ⇒ 收不到 FocusOut，整条链空转）
    [$x11PresentCc, 'FOCUS_CHANGE_MASK', '建窗没订阅 FocusChangeMask —— 桥收不到 FocusOut'],
    [$x11PresentCc, '| FOCUS_CHANGE_MASK', 'FocusChangeMask 没加进 XSelectInput 掩码'],
    // 桥：case + "真的切走"过滤（mode=Normal && detail!=Inferior）
    [$x11PresentCc, 'case FOCUS_OUT:', '桥没处理 FocusOut 事件'],
    [$x11PresentCc, '"deactivate"', 'FocusOut 没翻译成 deactivate 事件类型'],
    [$x11PresentCc, 'ev.focus.mode == NOTIFY_NORMAL', '没过滤 Grab/Ungrab 临时失焦'],
    [$x11PresentCc, 'ev.focus.detail != NOTIFY_INFERIOR', '没过滤窗口内部焦点移动（会误收口手势）'],
    [$x11PresentCc, 'NOTIFY_INFERIOR', '缺 NotifyInferior 常量（内部移动判据）'],
    // PHP：translate 分支 + 事件类型
    [$x11PlatformPhp, "if (\$type === 'deactivate')", 'X11Platform 没接 deactivate 事件'],
    [$x11PlatformPhp, 'WindowDeactivatedEvent', 'deactivate 没翻译成 WindowDeactivatedEvent'],
    // probe：打标 + 注入脚本 + 调用
    [$linuxMainPhp, 'WindowDeactivatedEvent', 'probe 没识别 WindowDeactivatedEvent'],
    [$linuxMainPhp, '[EVENT] deactivate received', 'probe 没打失活事件标 —— build.sh 无从断言'],
    [$linuxBuildSh, 'send_focus.py', 'build.sh 没复制/调用焦点注入脚本'],
    [$linuxBuildSh, "python3 \"\$ws/app/send_focus.py\"", 'build.sh 没注入 FocusOut'],
    [$linuxBuildSh, "grep -q '\\[EVENT\\] deactivate received'", 'build.sh 没断言失活事件到框架'],
];
foreach ($x11DeactivateAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('X11 窗口失活链路断裂：' . $label . '（' . $needle . '）');
    }
}
// 反向锚点 1：deactivate 分支不许退化成 no-op（push 事件被删）。
// 用 strpos 切片（不用正则，避开引号/反斜杠转义陷阱）：从分支起点到下一个同缩进闭合 }。
$dBeg = strpos($x11PlatformPhp, "if (\$type === 'deactivate') {");
$dEnd = $dBeg === false ? false : strpos($x11PlatformPhp, "\n        }", $dBeg);
$dBody = ($dBeg !== false && $dEnd !== false)
    ? substr($x11PlatformPhp, $dBeg, $dEnd - $dBeg)
    : '';
if (!str_contains($dBody, 'push(new WindowDeactivatedEvent())')
    || !str_contains($dBody, 'return 1;')) {
    fail('X11Platform deactivate 分支没 push WindowDeactivatedEvent —— 手势收口信号断');
}
// 反向锚点 2：桥不许把 FocusOut 无脑吐 deactivate（删掉 detail 过滤 = 内部控件焦点移动误收口）。
if (!str_contains($x11PresentCc, 'ev.focus.detail != NOTIFY_INFERIOR')) {
    fail('桥的 FocusOut detail 过滤被删 —— 窗口内部焦点移动会误触发失活');
}
// 反向锚点 3：失活是窗口级事件，EventLoop 在 dispatchInput 之前就分流了
// （handleSystemEvent 返回 true ⇒ continue）。打标若挂在 dispatchInput 里就永远调不到，
// 而"字符串存在"那两条锚点仍全绿 —— CI 上表现为 FocusOut 注入成功却判"链断"。
$hBeg = strpos($linuxMainPhp, 'function handleSystemEvent(');
$hEnd = $hBeg === false ? false : strpos($linuxMainPhp, "\n    }", $hBeg);
$hBody = ($hBeg !== false && $hEnd !== false)
    ? substr($linuxMainPhp, $hBeg, $hEnd - $hBeg)
    : '';
if (!str_contains($hBody, 'WindowDeactivatedEvent')
    || !str_contains($hBody, '[EVENT] deactivate received')) {
    fail('probe 的失活打标不在 handleSystemEvent —— 窗口级事件被 EventLoop 提前分流，dispatchInput 收不到');
}
fwrite(STDOUT, '  ok     X11 窗口失活 deactivate：' . count($x11DeactivateAnchors) . " 个链路环节 + 3 个反向判据\n");

// ── X11 剪贴板：xclip 子进程 + UTF8_STRING + 有界超时 + 多格式读 / 纯文本写 ────
// 剪贴板是 X11 上最容易"看起来有、实际读不到"的壳服务：owner 异步 selection
// 往返 + headless 无 manager + STRING/Latin-1 默认 target 让中文变问号。
// 这里从实现 TU / ABI / stub / PHP 实现 / 接线 / probe / build.sh / CI 装包
// 八处交叉锚定整条链，任一环断就红。
$x11ClipboardCc = (string) @file_get_contents($root . '/cpp-src/x11/clipboard.cc');
$x11ClipboardH = (string) @file_get_contents($root . '/cpp-src/x11/clipboard.h');
$x11ClipboardPhp = (string) @file_get_contents($root . '/src/Platform/X11/X11Clipboard.php');
$x11ClipAnchors = [
    // 实现 TU：独立进程隔离异步 + 三条硬纪律
    [$x11ClipboardCc, 'execvp("xclip", argv)', '剪贴板没用 xclip 子进程 —— 桥内自实现会撞同 connection 自死锁'],
    [$x11ClipboardCc, 'fork()', '没有 fork ⇒ 不是独立进程，同步读会自死锁'],
    [$x11ClipboardCc, 'const_cast<char *>("UTF8_STRING")', '没显式指定 UTF8_STRING target —— 中文会按 Latin-1 变问号'],
    [$x11ClipboardCc, 'kClipTimeoutMs', '缺读取超时预算 —— owner 不回通知会永久 hang（Chromium 571343363）'],
    [$x11ClipboardCc, 'kill(pid, SIGKILL)', '超时没 kill 子进程 —— 挂死的 xclip 会留着'],
    [$x11ClipboardCc, 'waitpid(pid, &status, 0)', '没回收子进程 —— 每次 Ctrl+V 留一个僵尸'],
    [$x11ClipboardCc, 'signal(SIGPIPE, SIG_IGN)', '没忽略 SIGPIPE —— xclip 提前退出会杀掉宿主'],
    [$x11ClipboardCc, 'const_cast<char *>("TARGETS")', 'formats/read 没先问 TARGETS —— 无 owner 与空串被混成一态'],
    [$x11ClipboardCc, 'kTextTargets', '文本 target 白名单缺失 —— TARGETS 探测变成永远 false'],
    [$x11ClipboardCc, 'targetListed(targets, "text/html")', 'X11 读多格式缺 text/html target'],
    [$x11ClipboardCc, 'std::chrono::steady_clock', '超时用了会被系统调时的时钟 —— 与 now() 单调纪律冲突'],
    [$x11ClipboardH, 'clipboardReadText', '剪贴板 TU 缺读接口声明'],
    // ABI + stub
    [$x11PresentCc, 'php_drift_x11_clipboard_formats', 'drift_x11.cc 没做剪贴板 ABI 包装'],
    [$x11PresentCc, 'drift::x11::clipboardFormats()', 'ABI 没转发到剪贴板实现'],
    [$x11StubPhp, 'function drift_x11_clipboard_formats(): array', 'x11 stub 没声明格式枚举'],
    [$x11StubPhp, 'function drift_x11_clipboard_read_format(string $format): string', 'x11 stub 没声明按格式读'],
    [$x11StubPhp, 'function drift_x11_clipboard_write_formats(array $formats): bool', 'x11 stub 没声明多格式写'],
    // PHP 实现 + 接线（不许再恒 null）
    [$x11ClipboardPhp, 'implements Clipboard', 'X11Clipboard 没实现 Clipboard 端口'],
    [$x11ClipboardPhp, 'drift_x11_clipboard_write_formats', 'X11Clipboard 没接写桥'],
    [$x11PlatformPhp, 'function_exists(\'drift_x11_clipboard_formats\')', '平台没做桥函数探测 —— 纯 PHP 单测会调不存在的函数'],
    [$x11PlatformPhp, 'new X11Clipboard()', 'X11Platform::clipboard() 没返回真实现'],
    // probe + build.sh + CI 装包
    [$linuxMainPhp, 'probeClipboard($platform)', 'probe 没跑剪贴板判据'],
    [$linuxMainPhp, 'external-剪贴板-X11', 'probe 没用外部写入的跨进程文本'],
    [$linuxBuildSh, 'printf \'%s\' \'external-剪贴板-X11\'', 'build.sh 没在应用启动前用外部 xclip 写剪贴板'],
    [$linuxBuildSh, "grep -q '\\[CLIP\\] roundtrip got=drift-剪贴板-中文-ok'", 'build.sh 没断言中文往返'],
    [$linuxMainPhp, "echo '[CLIP] has='", 'probe 没输出 has 判定'],
    [$linuxBuildSh, "grep -q '\\[CLIP\\] has=1'", 'build.sh 没断言 has(text/plain) 可用性门控'],
    [$linuxBuildSh, "grep -q '\\[CLIP\\] formats=.*text/plain'", 'build.sh 没断言 formats 列出 text/plain'],
    [$linuxBuildSh, 'XCLIP_BIN', 'build.sh 没提供本地免 root xclip 路径开关'],
    [$linuxBuildSh, 'cpp-src/x11/clipboard.cc', 'build.sh 没复制剪贴板 TU —— AOT 会链接失败'],
    [$linux, 'gdb xclip', 'CI 没 apt 装 xclip —— 真机门必然失败'],
];
foreach ($x11ClipAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('X11 剪贴板链路断裂：' . $label . '（' . $needle . '）');
    }
}
// 反向锚点 1：X11Platform::clipboard() 不许退回恒 null（那是本轮要闭合的缺口）。
$cBeg = strpos($x11PlatformPhp, 'public function clipboard(): ?Clipboard');
$cEnd = $cBeg === false ? false : strpos($x11PlatformPhp, "\n    }", $cBeg);
$cBody = ($cBeg !== false && $cEnd !== false)
    ? substr($x11PlatformPhp, $cBeg, $cEnd - $cBeg)
    : '';
if (!str_contains($cBody, 'new X11Clipboard()')) {
    fail('X11Platform::clipboard() 又退回恒 null —— Ctrl+C/V/X 在 Linux 上静默失效');
}
// 反向锚点 2：不许用裸 popen/system 拼命令（注入风险 + 无法设超时 + 无法可靠回收）。
if (preg_match('/\b(popen|system)\s*\(/', $x11ClipboardCc) === 1) {
    fail('剪贴板 TU 用了裸 popen/system —— 无法设超时 / 回收子进程，且 xclip 路径注命令');
}
// 反向锚点 3：读写两端都必须显式 target（缺任一个 ⇒ 中文按 Latin-1 变问号）。
if (substr_count($x11ClipboardCc, '"UTF8_STRING"') < 2) {
    fail('剪贴板读写两端没都显式 UTF8_STRING target —— 中文会变问号');
}
fwrite(STDOUT, '  ok     X11 剪贴板 xclip/UTF8/超时/TARGETS：' . count($x11ClipAnchors) . " 个链路环节 + 3 条反向判据\n");

// ── Linux 平台能力补全：系统外观 / dialog / tray / XIM 插入符 ──────────
// 这四条链都属于"没有原生 API 就接桌面工具或 X 扩展"的形态，最容易被
// 某次清理改回 null / no-op 而测试仍绿。这里从 C++/stub/PHP/probe/CI 交叉钉住。
$x11AppearanceCc = (string) @file_get_contents($root . '/cpp-src/x11/system_appearance.cc');
$x11AppearanceH = (string) @file_get_contents($root . '/cpp-src/x11/system_appearance.h');
$x11AppearancePhp = (string) @file_get_contents($root . '/src/Platform/X11/X11Appearance.php');
$x11DialogPhp = (string) @file_get_contents($root . '/src/Platform/X11/X11Dialog.php');
$modalTimingPhp = (string) @file_get_contents($root . '/src/Platform/ModalTiming.php');
$x11TrayPhp = (string) @file_get_contents($root . '/src/Platform/X11/X11Tray.php');
$abiContractPhp = (string) @file_get_contents($root . '/tools/Abi/Contract.php');
$linuxFakeServices = (string) @file_get_contents($root . '/probes/linux_x11/fake_shell_services.sh');
$x11CapAnchors = [
    // XSettings → 亮/暗 + HC：不引入新库，只读 owner 属性 + 环境兜底
    [$x11AppearanceCc, '"_XSETTINGS_S0"', '没读 XSettings manager selection —— 主题跟随无真相源'],
    [$x11AppearanceCc, 'XGetSelectionOwner(d, selection)', '没解析 XSettings owner —— 读的是根窗口旧假设'],
    [$x11AppearanceCc, '"_XSETTINGS_SETTINGS"', '没读 XSettings 属性 —— 主题值拿不到'],
    [$x11AppearanceCc, 'pollSystemAppearanceChanged', '没有变化时轮询 —— 主题改了不会到达框架'],
    [$x11AppearanceCc, 'getenv("GTK_THEME")', '没有裸 WM 环境兜底 —— Xvfb 门无法确定性验主题'],
    [$x11AppearanceH, 'bool highContrast = false;', '快照没有高对比度轴 —— HC 会退化成普通暗色'],
    [$x11PresentCc, 'php_drift_x11_system_appearance', 'drift_x11.cc 没做系统外观 ABI 包装'],
    [$x11StubPhp, 'function drift_x11_system_appearance(): array', 'x11 stub 没声明系统外观函数'],
    [$x11AppearancePhp, 'fromBridge(array $raw)', 'PHP 侧没有纯函数归一化 —— 桥数组无法单测'],
    [$x11PlatformPhp, "if (\$type === 'theme')", '平台没消费 theme 事件 —— 缓存永不失效'],
    [$x11PlatformPhp, 'X11Appearance::invalidate()', 'theme 事件没丢缓存 —— 切换主题要等重启'],
    [$linuxBuildSh, 'cpp-src/x11/system_appearance.cc', 'build.sh 没复制系统外观 TU —— AOT 链接失败'],
    [$linuxBuildSh, 'cpp-src/x11/a11y.cc', 'build.sh 没复制 AT-SPI 桥 TU —— AOT 链接失败'],
    [$linuxBuildSh, 'GTK_THEME=Adwaita-dark', '门里没有确定性主题输入'],
    [$linuxBuildSh, "grep -q '\\[THEME\\] dark=1 high=0'", 'build.sh 没断言主题跟随'],
    [$linuxMainPhp, 'probeAppearance($platform)', 'probe 没跑系统外观判据'],
    // dialog：外部 GUI 进程 + 参数转义 + 模态计时
    [$x11DialogPhp, 'final class X11Dialog implements Dialog', '没有 X11 Dialog 实现'],
    [$x11DialogPhp, 'proc_open(', '对话框没进程隔离 —— 宿主消息泵会被模态卡住'],
    [$x11DialogPhp, 'escapeshellarg', '对话框参数没转义 —— 用户文案可注入 shell'],
    [$x11DialogPhp, 'use ModalTiming;', '对话框没接共享计时 trait —— FrameClock 会把真卡顿洗绿'],
    [$modalTimingPhp, 'consumeModalBlockedMs', '共享计时 trait 没实现读后即清的模态账本'],
    [$x11DialogPhp, "'--multiple'", '多选文件没给助手 --multiple —— 永远只能选一个'],
    [$x11DialogPhp, 'normalizeSinglePath', '单选路径没剥行尾 —— 助手换行会混进路径'],
    [$x11PlatformPhp, 'X11Dialog::available()', '平台没探测对话框助手就返回实现'],
    [$x11PlatformPhp, '$this->dialog?->consumeModalBlockedMs()', '平台没汇总对话框模态时长'],
    [$linuxMainPhp, 'probeShellServices($platform)', 'probe 没跑壳服务判据'],
    [$linuxFakeServices, '--file-selection', '假助手没实现文件对话框契约 —— 门会假绿'],
    [$linuxFakeServices, '--notification', '假助手没实现托盘契约 —— 门会假绿'],
    [$linuxBuildSh, 'DRIFT_X11_DIALOG_BIN', 'build.sh 没注入确定性对话框助手'],
    [$linux, 'gdb xclip yad', 'CI 没 apt 装 yad —— 真桌面 dialog/tray 无助手'],
    // tray：单图标 + 前台进程 + 可回收
    [$x11TrayPhp, 'final class X11Tray implements Tray', '没有 X11 Tray 实现'],
    [$x11TrayPhp, "'--notification'", '托盘没用 yad notification 契约'],
    [$x11TrayPhp, 'proc_terminate($process, 15)', 'remove 没先发 SIGTERM —— 图标进程会被硬杀'],
    [$x11PlatformPhp, 'X11Tray::available()', '平台没探测托盘助手就返回实现'],
    [$linuxBuildSh, 'DRIFT_X11_TRAY_PID_FILE', 'build.sh 没给托盘假助手留 PID 文件'],
    // IME：只承诺候选窗定位，不冒充组合输入已实现
    [$x11PresentCc, 'php_drift_x11_ime_set_caret', 'drift_x11.cc 没做 IME 插入符 ABI 包装'],
    [$x11PresentCc, 'XIM_PREEDIT_POSITION', '没用 XIM position 风格 —— 候选窗拿不到坐标'],
    [$x11PresentCc, 'XNSpotLocation', '没设置 spotLocation —— 候选窗仍贴原点'],
    [$x11StubPhp, 'function drift_x11_ime_set_caret', 'x11 stub 没声明 IME 插入符桥'],
    [$x11PlatformPhp, "function_exists('drift_x11_ime_set_caret')", 'imeCaret 没探测桥 —— 纯 PHP 单测会调不存在的函数'],
    [$linuxMainPhp, '$platform->imeCaret($handle', 'probe 没跑插入符定位判据'],
    [$linuxBuildSh, "grep -q '\\[IME\\] caret=1'", 'build.sh 没断言插入符桥接线'],
    // ABI：函数名允许数字，否则所有 drift_x11_* 都逃过校验
    [$abiContractPhp, 'drift_[a-z0-9_]+', 'ABI 正则不收数字 —— X11 桥再次逃过契约'],
];
foreach ($x11CapAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('Linux 能力链断裂：' . $label . '（' . $needle . '）');
    }
}
// 反向锚点 1：dialog/tray 不许再恒 null（那正是本轮闭合的缺口）。
foreach ([
    ['public function dialog(): ?Dialog', 'new X11Dialog()', 'dialog 又退回恒 null'],
    ['public function tray(): ?Tray', 'new X11Tray()', 'tray 又退回恒 null'],
] as [$begin, $needle, $label]) {
    $beg = strpos($x11PlatformPhp, $begin);
    $end = $beg === false ? false : strpos($x11PlatformPhp, "\n    }", $beg);
    $body = ($beg !== false && $end !== false) ? substr($x11PlatformPhp, $beg, $end - $beg) : '';
    if (!str_contains($body, $needle)) {
        fail('X11Platform ' . $label);
    }
}
// 反向锚点 2：IME 不许把"XIM 回调风格已接"写成"完整 IME 已接"。
if (!str_contains($x11PlatformPhp, 'surrounding/选区替换未接')) {
    fail('X11Platform::imeCaret 丢了能力边界说明 —— 会被误读成完整 IME 已实现');
}
// 反向锚点 3：假助手必须先全扫描 argv 再分派。真 yad 把 --file-selection
// 放在 --multiple 之前；边遍历边响应会在看到 --multiple 前就返回单文件。
$multiPos = strpos($linuxFakeServices, 'want_multi=1');
$filePos = strpos($linuxFakeServices, '--file-selection)');
if ($multiPos === false || $filePos === false || $multiPos > $filePos) {
    fail('假助手没先扫完 --multiple 就处理 --file-selection —— 多选对话框永远只回一个路径');
}
fwrite(STDOUT, '  ok     Linux 能力补全：外观/dialog/tray/IME：' . count($x11CapAnchors) . " 个链路环节 + 4 条反向判据\n");

// ── Linux Skia 构建通道（build-only，不发布）────────────────────────────
// 目的：在公开 runner 上真编 Linux .a，并产出 linux-x64 包交给 deps.yml。
// 它不提交锁、不打 tag、不发 Release —— 发布统一由双平台编排作业完成。
$linuxDepsAnchors = [
    'runs-on: ubuntu-24.04' => '托管 Linux runner（不用会静默排队的 self-hosted）',
    'workflow_dispatch:' => '手动兜底',
    'workflow_call:' => '发布编排可复用',
    'clang --version' => '显式验 clang 并留版本在日志里',
    'libfontconfig1-dev' => 'Linux 独有：SkFontConfigInterface_direct 需要 fontconfig 头',
    "test -f /usr/include/fontconfig/fontconfig.h || {" => '装完必须复核头文件真的在（否则 apt 报成功但头缺失时仍会编译失败）',
    'apt-get install --yes --no-install-recommends' => 'apt 关 recommends（24.04 的加固配方）',
    '--platform=linux' => '显式钉 Linux 分支（不靠 uname 猜）',
    'tools/skia/build-skia.sh' => '复用同一份 Skia 构建配方',
    'out/Release-x64/*.a' => '产物是 Linux 静态库',
    'cpp/skia-linux/include' => '公共头必须随 .a 一起交（消费侧按 include/core/... 引用）',
    'cpp/skia-linux/modules' => '私有头必须随 .a 一起交（SkGradient.h 引用 modules/skcms/skcms.h）',
    'cpp/skia-linux/src' => 'src/ 私有头也在 headers.txt 里，漏传会在编译中途才炸',
    'php tools/pack-deps.php --platform=linux-x64' => '打包 Linux 资产',
    'dist/drift-deps-linux-x64.zip' => '上传 Linux 资产',
    'actions/upload-artifact@v4' => '产物交给发布编排与 X11 门',
    "grep -q -- '-MT'" => '拦截 MSVC 静态 CRT 标志泄漏到 Linux 构建',
];
foreach ($linuxDepsAnchors as $needle => $label) {
    if (!str_contains($linuxDeps, $needle)) {
        fail('linux-deps.yml 缺环节：' . $label . '（' . $needle . '）');
    }
}
// 反向锚点只查生效行：注释里解释"为什么不发布"是必要的，不该被自己拦住。
$linuxDepsLive = $stripComments($linuxDeps);
foreach ([
    'php tools/release-deps.php' => '发布依赖资产',
    'php tools/fetch-deps.php' => '发布后回验（本通道没有发布）',
    'git tag' => '打 tag（deps 版本是不可变的）',
    'git commit' => '提交锁（发布编排是唯一写者）',
    'git push' => '推提交（发布编排是唯一写者）',
    'publish:' => '发布开关（build-only 通道不该有）',
    'contents: write' => '写权限（build-only 只需 contents: read）',
] as $needle => $label) {
    if (str_contains($linuxDepsLive, $needle)) {
        fail('linux-deps.yml 出现 ' . $label . ' —— 这是 build-only 通道，不许碰发布链路（' . $needle . '）');
    }
}
fwrite(STDOUT, '  ok     Linux Skia 构建通道：' . count($linuxDepsAnchors) . " 个 build-only 环节\n");

// ── macOS Skia 构建通道（build-only，不发布）────────────────────────────
// 与 Linux 同形，差异只有三处：runner 是 arm64 托管镜像、没有 fontconfig、
// args.gn 里必须钉住 arm64 + mac（目录名 out/Release-x64 三平台共用，不声明架构）。
$macosDepsAnchors = [
    'runs-on: macos-15' => '固定 Apple Silicon 托管镜像（macos-latest 会跟着镜像升级漂）',
    'workflow_dispatch:' => '手动兜底',
    'workflow_call:' => '发布编排可复用',
    'xcrun --sdk macosx --show-sdk-path' => '显式验 SDK 并留路径在日志里',
    '--platform=macos' => '显式钉 macOS 分支（不靠 uname 猜）',
    'tools/skia/build-skia.sh' => '复用同一份 Skia 构建配方',
    'out/Release-x64/*.a' => '产物是 macOS 静态库',
    'grep -q \'^target_cpu = "arm64"$\'' => 'args.gn 必须钉住 arm64（目录名不声明架构）',
    'grep -q \'^target_os = "mac"$\'' => 'args.gn 必须声明目标系统',
    "grep -q -- '-MT'" => '拦截 MSVC 静态 CRT 标志泄漏到 macOS 构建',
    'cpp/skia-macos/include' => '公共头必须随 .a 一起交',
    'cpp/skia-macos/modules' => '私有头必须随 .a 一起交（SkGradient.h 引用 modules/skcms/skcms.h）',
    'cpp/skia-macos/src' => 'src/ 私有头也在 headers.txt 里，漏传会在编译中途才炸',
    'php tools/pack-deps.php --platform=macos-arm64' => '打包 macOS 资产',
    'dist/drift-deps-macos-arm64.zip' => '上传 macOS 资产',
    'actions/upload-artifact@v4' => '产物交给发布编排与 macOS 门',
];
foreach ($macosDepsAnchors as $needle => $label) {
    if (!str_contains($macosDeps, $needle)) {
        fail('macos-deps.yml 缺环节：' . $label . '（' . $needle . '）');
    }
}
$macosDepsLive = $stripComments($macosDeps);
foreach ([
    'php tools/release-deps.php' => '发布依赖资产',
    'php tools/fetch-deps.php' => '发布后回验（本通道没有发布）',
    'git tag' => '打 tag（deps 版本是不可变的）',
    'git commit' => '提交锁（发布编排是唯一写者）',
    'git push' => '推提交（发布编排是唯一写者）',
    'publish:' => '发布开关（build-only 通道不该有）',
    'contents: write' => '写权限（build-only 只需 contents: read）',
] as $needle => $label) {
    if (str_contains($macosDepsLive, $needle)) {
        fail('macos-deps.yml 出现 ' . $label . ' —— 这是 build-only 通道，不许碰发布链路（' . $needle . '）');
    }
}
fwrite(STDOUT, '  ok     macOS Skia 构建通道：' . count($macosDepsAnchors) . " 个 build-only 环节\n");

// ── macOS 端到端门（编真 Mach-O → 真 AppKit 窗口 → 消息泵）──────────────
// 这条门的两处输入最容易"统一成别的平台的样子"而悄悄退化：
//   ① setup-php 退回 `@v2`：2.40 之前的 macOS installer 不提供缓存的 ZTS 构建，
//      也不会传播安装错误 ⇒ 要么从源码编（40 分钟超时）要么静默装错版本；
//   ② 删掉 brew 依赖：tpc 在非 Windows 上无条件链 gmp/gmpxx/mpfr，
//      而 macOS 的 -L 只含 Homebrew 前缀 ⇒ 链接期 `library not found for -lgmp`。
// 两者都不会让 Windows/Linux 两条门变红，所以只能在这里钉。
$macosGateAnchors = [
    'runs-on: macos-15' => '固定 Apple Silicon 托管镜像（macos-latest 会跟着镜像升级漂）',
    'shivammathur/setup-php@bc12f5cef4c73a871331e196ff380d38232ba293' => 'pin 到 2.40.0-beta（macOS ZTS 缓存 + 错误传播）',
    'brew install cmake gmp mpfr pkg-config' => 'tpc 无条件链 gmp/gmpxx/mpfr，Homebrew 前缀是唯一 -L',
    'extensions: mbstring, curl, openssl, zip' => 'setup-php 必须显式声明构建所需扩展（与 Windows 门同口径）',
    'extension_loaded($argv[1])' => '声明后回读扩展，缺扩展要在 composer 前报出',
    'php tools/fetch-deps.php --platform=macos-arm64' => '取已发布的 deps-v3 macOS 包（缺包当场停）',
    "- 'examples/users/**'" => 'users 改动必须触发 macOS 应用门',
    "- 'examples/showcase/**'" => 'showcase 改动必须触发 macOS 应用门',
    'for app in hello users showcase; do' => 'macOS 应用门必须覆盖 hello / users / showcase（T0-3 / A306）',
    'DRIFT_APP="$app" bash probes/macos_apple/app-gate.sh "${APP_WS}/${app}"' => 'macOS 应用门逐应用编译、独立工作区',
    'skia_home="${GITHUB_WORKSPACE}/cpp/skia-macos"' => 'Restore 解到仓库根的 cpp/skia-macos',
    'out/Release-x64/libskia.a' => 'Restore 后必须验到静态库，不许退回软光栅',
    'probes/macos_apple/app-gate.sh' => '应用门（examples/hello）',
    'probes/macos_apple/build.sh' => '平台桥门（真窗口 + 消息泵）',
    'if: failure()' => '失败现场必须留档',
];
foreach ($macosGateAnchors as $needle => $label) {
    if (!str_contains($macosBuild, $needle)) {
        fail('macos-build.yml 缺环节：' . $label . '（' . $needle . '）');
    }
}
// 退回 `@v2` 由上面那条 pin 锚点直接拦下（pin 的 SHA 不在就等于丢了缓存与错误传播），
// 不另设反向判据 —— 两条判据守同一件事时，其中一条必然不可达。
// 看门狗单独钉三件事，缺一就是静默挂死：
//   ① GNU timeout 不在 macOS 上，换回它得到 127 + 空 run.log（十条判据全红）；
//   ② `alarm shift; exec @ARGV` 的 SIGALRM 可捕获，AppKit/AOT 装了 handler 就
//     杀不掉卡住的应用（run 48086506933 挂了 18 分钟），必须走 SIGKILL；
//   ③ 编译与运行两段都要有界，只守一段时另一段静默卡到 40 分钟 job 超时。
$macosProbeBuild = (string) @file_get_contents($root . '/probes/macos_apple/build.sh');
if (!str_contains($macosProbeBuild, 'kill 9, $pid')) {
    fail('probes/macos_apple/build.sh 的看门狗不是 SIGKILL —— SIGALRM 可被应用吞掉');
}
$watchdogs = substr_count($macosProbeBuild, 'run_bounded "${');
if ($watchdogs !== 2) {
    fail('probes/macos_apple/build.sh 的 run_bounded 应有 2 处（编译 + 运行），实际 ' . $watchdogs . ' 处');
}
fwrite(STDOUT, '  ok     macOS 端到端门：' . count($macosGateAnchors) . " 个链路环节 + 3 条看门狗判据\n");

// 键名白名单在 unit（`BridgeKeyNamesTest`）：三个桥的 return "..." 必须 ∈
// `KeyChord::knownKeyNames()`；这里只守修饰位，避免两条判据守同一件事。
// 键盘的 ctrl 是命令位（⌘）；⌃ 并进来会让 ⌃A 误触发全选。
// 指针侧保持合并（⌃+点击 = 右键），别一起改。
$macosBridgeKeys = (string) @file_get_contents($root . '/cpp-src/macos/drift_macos.mm');
if (str_contains(
    $macosBridgeKeys,
    'const bool ctrl = (flags & (NSEventModifierFlagCommand | NSEventModifierFlagControl)) != 0;',
)) {
    fail('drift_macos.mm 的 keyDown 把 ⌃ 并进了 ctrl —— ⌃A 会误触发全选');
}
// ⌥ 是输入修饰键（`⌥8` = •），不能像 ⌘ 那样吞掉文本。
if (\preg_match('/if \(ctrl \|\| alt\) \{/', $macosBridgeKeys) === 1) {
    fail('drift_macos.mm 的 keyDown 把 ⌥ 也当命令键 —— ⌥8 特殊字符输入会被吞');
}
fwrite(STDOUT, "  ok     macOS 键位：键盘 ctrl 只认 ⌘，⌥ 仍产生文本（键名白名单见 unit）\n");

// 原生等待的丢唤醒死循环：distantFuture 会让 IO 唤醒早于 nextEvent 等待时
// 永久空转（run 48086506933 / 48202471447 的 IO 段卡死）。有限轮询片是解药。
$macosBridgeMm = (string) @file_get_contents($root . '/cpp-src/macos/drift_macos.mm');
// C++ 注释用 // 和 /* */，上面那个 $stripComments 只去 YAML 的 #，别复用。
$macosBridgeLive = (string) preg_replace('~/\*.*?\*/|//[^\r\n]*~s', '', $macosBridgeMm);
if (str_contains($macosBridgeLive, 'distantFuture')) {
    fail('drift_macos.mm 的 wait() 又用 distantFuture —— IO 唤醒早于等待发出就永久空转');
}
if (!str_contains($macosBridgeLive, 'ms < 0.0 ? pollSliceMs : ms')) {
    fail('drift_macos.mm 的 wait() 没把无界等待切成有限轮询片 —— 丢唤醒无法自愈');
}
fwrite(STDOUT, "  ok     macOS 桥等待：有限轮询片，无 distantFuture 死循环\n");

// AppKit 的 zoom/miniaturize 带动画（实测阻塞 717ms ⇒ 首帧 FrameClock
// RECOVERABLE ⇒ 真机 abort 3）。判据必须说清临时窗口 + 沉降，不能只在主窗口上验。
$macosProbeMain = (string) @file_get_contents($root . '/probes/macos_apple/app/main.php');
if (!str_contains($macosProbeMain, 'maximizeToggle($tmp)')
    || !str_contains($macosProbeMain, 'minimize($tmp)')) {
    fail('macOS 探针的 AppKit 动画判据不在临时窗口 —— 主窗口首帧会被动画阻塞 abort');
}
if (!str_contains($macosProbeMain, '$settle = $platform->now() + 800.0')) {
    fail('macOS 探针的动画判据后没有沉降等待 —— 动画尾帧会落进首帧时钟');
}
fwrite(STDOUT, "  ok     macOS 探针：动画在临时窗口 + 沉降，首帧时钟干净\n");

// ── 路由架构（值对象路由 → Router 栈 → 静态清单 → reducer 可选 → 命名解耦）──
// 这一层最容易"悄悄退化"的地方：
//   ① 退回 #[Route] 注解 + 启动期反射 / new $class()（tree shaking 不友好、不能带参数）；
//   ② 导航元数据又写回生成清单（标题/图标双写）；
//   ③ 路由参数退回 array 字符串包（丢掉类型与序列化契约）；
//   ④ reducer 的事件主路被绕过（按钮里直接改状态 / 直接调服务）；
//   ⑤ 导航与状态机又并回一个命名空间；
//   ⑥ 反射滑进热路径（每帧 newInstance，帧税爆掉）。
$routeInterfacePhp = (string) @file_get_contents($root . '/src/Routing/Route.php');
$namedRoutePhp = (string) @file_get_contents($root . '/src/Routing/NamedRoute.php');
$navItemPhp = (string) @file_get_contents($root . '/src/Routing/NavItem.php');
$routerPhp = (string) @file_get_contents($root . '/src/Routing/Router.php');
$routeTablePhp = (string) @file_get_contents($root . '/src/Routing/RouteTable.php');
$pageHostPhp = (string) @file_get_contents($root . '/src/Routing/PageHost.php');
$pageTransitionPhp = (string) @file_get_contents($root . '/src/Routing/PageTransition.php');
$pageHostStatePhp = (string) @file_get_contents($root . '/src/Routing/PageHostState.php');
$reducerStatePhp = (string) @file_get_contents($root . '/src/Reducer/ReducerState.php');
$reducerViewPhp = (string) @file_get_contents($root . '/src/Reducer/ReducerView.php');
$snackbarReducerPhp = (string) @file_get_contents($root . '/examples/showcase/src/Routes/SnackbarReducer.php');
$showcaseRoutesPhp = (string) @file_get_contents($root . '/examples/showcase/src/Routes/ShowcaseRoutes.php');
$routeManifestPhp = (string) @file_get_contents($root . '/examples/showcase/src/Routes/RouteManifest.php');
$showcaseRootPhp = (string) @file_get_contents($root . '/examples/showcase/src/ShowcaseRoot.php');
$snackbarPagePhp = (string) @file_get_contents($root . '/examples/showcase/src/Pages/SnackbarPage.php');
$routerTest = (string) @file_get_contents($root . '/tests/Unit/Routing/RouterTest.php');
$snackbarReducerTest = (string) @file_get_contents($root . '/tests/Unit/App/SnackbarReducerTest.php');
$snackbarReducerPageTest = (string) @file_get_contents($root . '/tests/Feature/Widget/SnackbarReducerPageTest.php');
$depDirectionPhp = (string) @file_get_contents($root . '/tools/Lint/Rules/DependencyDirection.php');
$genManifestPhp = (string) @file_get_contents($root . '/tools/gen-route-manifest.php');
$pagePhp = (string) @file_get_contents($root . '/src/Widget/Page.php');
$pageShellPhp = (string) @file_get_contents($root . '/src/Widget/PageShell.php');

$routeAnchors = [
    // 路由身份：值对象契约（含参数与存档），不依赖注解
    [$routeInterfacePhp, 'public function key(): string;', 'Route 丢掉稳定身份 key'],
    [$routeInterfacePhp, 'public function toArray(): array;', 'Route 丢掉序列化契约 —— 导航栈无法存档恢复'],
    [$routeInterfacePhp, 'public static function fromArray(array $data): static;', 'Route 丢掉反序列化契约'],
    [$namedRoutePhp, 'final readonly class NamedRoute implements Route', '无参数页名不再是不可变路由值对象'],
    // 导航条目：id/title/icon/pageClass 全归页面自身，枚举参数保留编译期校验
    [$navItemPhp, 'public IconName $icon,', '导航项 icon 退回字符串 —— 拼错不再编译期报错'],
    [$navItemPhp, 'public string $pageClass,', '导航项丢掉 pageClass —— tree shaking 看不到静态页面类'],
    [$navItemPhp, 'public function route(): NamedRoute', '导航项丢掉 route() —— 与路由身份脱钩'],
    // Router：值对象栈 + 守卫 + 订阅 + 存档，热路径零反射
    [$routerPhp, 'final class Router implements Readable', 'Router 不再是可订阅的导航状态源'],
    [$routerPhp, 'public function push(Route $route): bool', 'Router 退回字符串页名 —— 带参数路由无从表达'],
    [$routerPhp, 'public function pop(): bool', 'Router 丢掉返回栈'],
    [$routerPhp, 'public function guard(\Closure $guard): self', 'Router 丢掉守卫'],
    [$routerPhp, 'public static function fromArray(', 'Router 丢掉冷启动恢复'],
    [$routeTablePhp, 'public function route(string $routeClass, callable $factory): self', 'RouteTable 丢掉带参数路由登记'],
    [$routeTablePhp, 'public function named(string $id, callable $factory): self', 'RouteTable 丢掉无参数页名登记'],
    [$routerPhp, 'public function lastAction(): ?NavigationAction', 'Router 丢掉最近导航动作（转场方向）'],
    [$pageHostPhp, 'public function transitionEffect(PageTransition $effect): self', 'PageHost 丢掉转场效果入口'],
    [$pageTransitionPhp, 'final readonly class PageTransition', 'PageTransition 值对象丢失'],
    [$pageTransitionPhp, 'public static function slide(float $fraction = 0.25): self', 'PageTransition 丢掉滑动转场'],
    [$pageHostStatePhp, '$page->scale(', 'PageHostState 转场未叠加缩放'],
    [$pageHostStatePhp, '$page->translate(', 'PageHostState 转场未叠加平移'],
    [$pageHostStatePhp, '$this->visited[$key] = true;', 'PageHostState 退回预建全部页 —— 懒挂载失效'],
    // 装配收口：页面只有 host() 一条路，宿主只有 Page::host() 一个调用方
    [$pagePhp, 'final public function host(): Widget', '页面装配入口被覆写或改名 —— 挂载语义会分叉'],
    [$pageShellPhp, '@internal', 'PageShell 没标 @internal —— 业务会绕过 host() 直接 new 宿主'],
    // 四段式契约：可选实现，但一旦用就守四段
    [$reducerViewPhp, 'public function init(): ReducerModel;', '契约少了 init'],
    [$reducerViewPhp, 'public function update(ReducerModel $model, ReducerEvent $event): ReducerUpdate;', '契约少了 update'],
    [$reducerViewPhp, 'public function apply(ReducerEffect $effect, \Closure $dispatch): void;', '契约少了 effect 落点'],
    // 泛型壳：事件主路
    [$reducerStatePhp, '$update = $this->view->update(', '壳没走 update —— 状态改动绕过纯函数'],
    [$reducerStatePhp, '$this->view->apply($effect, $this->dispatch)', '壳没执行 effect —— 通知永远不会弹'],
    // 样板页：静态 route(): NavItem 在 Page 上 + 动作回调回主路
    [$snackbarPagePhp, 'public static function route(): NavItem', '样板页没有静态导航声明'],
    [$snackbarPagePhp, 'new SnackbarReducer(new SnackbarServices($this->env))', 'Page 没把环境门面投影成服务'],
    [$snackbarReducerPhp, 'return match ($event->intent) {', 'update 不再是穷尽分派'],
    [$snackbarReducerPhp, 'fn () => $dispatch(new SnackbarEvent(SnackbarIntent::UndoClicked))', '动作回调没回主路 —— 计数会卡住'],
    // 应用侧：生成清单只调静态 route() + 导航从清单派生（不手写 PAGES）
    [$genManifestPhp, 'public static function route(): NavItem', '生成器不再按静态 route() 扫描页面'],
    [$showcaseRoutesPhp, 'RouteManifest::entries()', '应用没装静态导航清单'],
    [$routeManifestPhp, 'Pages\SnackbarPage::route(),', '生成清单里少了样板页'],
    [$showcaseRootPhp, 'ShowcaseRoutes::entries()', '导航没从清单派生 —— 又回到手写清单'],
    [$showcaseRootPhp, 'NavItem $entry', '导航项没从 NavItem 构造'],
    [$showcaseRootPhp, '$this->router->replace(', '顶级导航没走 Router 栈'],
    // 判据存在性：改了实现就该有对应判据
    [$routerTest, '守卫收到目标 / 来源 / 动作', '没有守卫上下文判据'],
    [$routerPhp, 'NavigationAction $action', '守卫丢掉来源 / 动作上下文'],
    [$snackbarReducerTest, 'assertSame($model, $update->model', '没有"无变化不造新 model"判据'],
    [$snackbarReducerPageTest, '已撤销 1 次', '没有"动作回调回主路"的挂载判据'],
    [$depDirectionPhp, "'Routing'   => ['Routing', 'Widget', 'State', 'Core']", '导航层没登记依赖方向'],
    [$depDirectionPhp, "'Reducer'   => ['Reducer', 'Widget']", 'Reducer 层没登记依赖方向 —— 命名解耦 A14 的分层守卫丢了'],
];
foreach ($routeAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('路由架构链断裂：' . $label . '（' . $needle . '）');
    }
}
// 反向判据 1：热路径不许出现反射或动态类名构造。
$hotPathPhp = $routerPhp . $routeTablePhp . $pageHostPhp . $pageTransitionPhp . $pageHostStatePhp . $reducerStatePhp;
if (preg_match('/Reflection|getAttributes\(|new\s+\$/', $hotPathPhp)) {
    fail('路由热路径出现反射 / 动态构造 —— 每帧都要走 zendvm 且 tree shaking 失效');
}
// 反向判据 2：导航清单不许双写 —— 只放类名与静态 route() 调用，id/icon/title 归页面自身。
if (preg_match('/(?:IconName::|[\'"]id[\'"]\s*=>|[\'"]title[\'"]\s*=>|new\s+NavItem\()/', $routeManifestPhp)) {
    fail('RouteManifest 又长出导航元数据 —— id/icon/title 只能来自页面自身的 route(): NavItem');
}
// 反向判据 3：四段式样板页不许退回 Page 里写 build()/State。
if (str_contains($snackbarPagePhp, 'function build(') || str_contains($snackbarPagePhp, 'extends State ')) {
    fail('SnackbarPage 又长出页面逻辑 —— 它只该投影服务并交给 ReducerState');
}
// 反向判据 4：命名解耦（A14）—— Routing 与 Reducer 两层不许互相 import。
// 两侧只扫真实 use 行（忽略注释里的历史叙述）。
$routingDirUses = '';
foreach (glob($root . '/src/Routing/*.php') ?: [] as $f) {
    $routingDirUses .= preg_replace('/^\s*\/\/.*$/m', '', (string) file_get_contents($f));
}
$reducerDirUses = '';
foreach (glob($root . '/src/Reducer/*.php') ?: [] as $f) {
    $reducerDirUses .= preg_replace('/^\s*\/\/.*$/m', '', (string) file_get_contents($f));
}
if (preg_match('/use\s+Drift\\\\Reducer\\\\/', $routingDirUses)) {
    fail('src/Routing/ 里出现 use Drift\Reducer\ —— 导航层不许依赖状态机（命名解耦 A14）');
}
if (preg_match('/use\s+Drift\\\\Routing\\\\/', $reducerDirUses)) {
    fail('src/Reducer/ 里 import 了 Drift\Routing\ —— 状态机不许反向依赖导航（A14）');
}
// 反向判据 5：页面身份不许退回 #[Route] 注解，也不许留旧注解类。
if (is_dir($root . '/src/Route')
    || count(glob($root . '/examples/showcase/src/Pages/*.php') ?: []) > 0
        && preg_match('/#\[Route\(/', implode('', array_map(
            static fn(string $f): string => (string) file_get_contents($f),
            glob($root . '/examples/showcase/src/Pages/*.php') ?: [],
        )))) {
    fail('页面又退回 #[Route] 注解 —— 导航身份应由页面自身的 route(): NavItem 声明');
}
// 反向判据 6：路由参数必须走值对象契约，不许退回 array 参数包。
if (preg_match('/function\s+(?:push|replace|reset|route)\s*\(\s*(?:string\s+\$\w+\s*,\s*)?array\s+\$/', $routerPhp . $routeTablePhp)) {
    fail('Router / RouteTable 退回 array 参数包 —— 丢失类型与序列化契约');
}
fwrite(STDOUT, '  ok     路由架构：值对象/栈/静态清单/reducer 可选/命名解耦：' . count($routeAnchors) . " 个链路环节 + 6 条反向判据\n");

// ── 应用真机门：两岸同编 examples/hello、同一份判据 ──────────────────────
// 应用门回答"应用能不能真跑"，桥门回答"平台能力有没有断"——两件事不能互相
// 替代，所以 Linux 门两道都要有。只守字符串不够：判据必须真的从共享契约来，
// 否则又会出现打标漂移那类"锚点在、入口错"的假绿。
$appContract = (string) @file_get_contents($root . '/tools/probe_app_contract.py');
$probeWindow = (string) @file_get_contents($root . '/tools/probe-window.py');
$probeX11 = (string) @file_get_contents($root . '/tools/probe-x11.py');
$appGateSh = (string) @file_get_contents($root . '/probes/linux_x11/app-gate.sh');
$macosAppGate = (string) @file_get_contents($root . '/probes/macos_apple/app-gate.sh');
$helloX11Project = (string) @file_get_contents($root . '/examples/hello/project.linux.yml');
$helloBootstrap = (string) @file_get_contents($root . '/examples/hello/bin/Bootstrap.php');
$platformFactory = (string) @file_get_contents($root . '/src/Platform/PlatformFactory.php');
$appGateAnchors = [
    // 共享契约：公共判据只有一份，平台项按观测字段动态编号
    [$appContract, 'def judge(observed: dict, check)', '共享契约没有 judge() —— 两岸判据会各自漂移'],
    [$appContract, '关窗后退出码 == 0', '共享契约丢了退出码判据 —— shutdown 段崩了也全绿'],
    [$appContract, 'if "backend" in observed', '共享契约没接平台特有项 —— 加平台时又得复制判据'],
    // Windows 侧：接入共享契约（而不是自己再写五条）
    [$probeWindow, 'from probe_app_contract import judge', 'Windows 门没调共享契约 —— 两岸判据分家'],
    [$probeWindow, 'judge(observed, check)', 'Windows 门采集了观测却没判'],
    [$build, 'python tools/probe-window.py', 'Windows 门没跑应用探针'],
    // Linux 侧：编真实示例应用，不是探针夹具
    [$helloBootstrap, 'PlatformFactory::create()', 'hello 组合根没走平台工厂 —— 又回到按平台写根（A263）'],
    [$platformFactory, 'new Win32Platform(', '平台工厂没接 Win32 实现'],
    [$platformFactory, 'new X11Platform(', '平台工厂没接 X11 实现'],
    [$platformFactory, 'new MacosPlatform(', '平台工厂没接 macOS 实现'],
    [$helloX11Project, 'src/Platform/Win32', 'Linux 工程没排除 Win32 平台实现'],
    [$appGateSh, 'project.linux.yml', '应用门没编 hello 的 Linux 工程'],
    [$appGateSh, 'cpp-src/x11/a11y.cc', '应用门没复制 AT-SPI 桥 TU —— AOT 链接失败'],
    [$appGateSh, 'DRIFT_APP', 'Linux 应用门没接 DRIFT_APP —— 4 个应用的平台工程没人跑'],
    [$macosAppGate, 'DRIFT_APP', 'macOS 应用门没接 DRIFT_APP —— 4 个应用的平台工程没人跑'],
    [$macosAppGate, 'examples/$app/bin', 'macOS 应用门没拷单份 bin（A263）'],
    [$appGateSh, 'tools/probe-x11.py', '应用门没跑判据'],
    [$probeX11, 'from probe_app_contract import judge', 'X11 探针没调共享契约 —— 两岸判据分家'],
    [$probeX11, 'judge(observed, check)', 'X11 探针采集了观测却没判'],
    [$linux, 'bash probes/linux_x11/app-gate.sh', 'Linux 门没跑应用门 —— 仍是只验桥、不验交付物'],
    [$linux, 'bash probes/linux_x11/build.sh', 'Linux 门丢了桥门 —— 应用能跑不等于平台能力没断'],
    // 应用门的源码改动必须能触发对应门
    [$linux, "- 'examples/hello/**'", 'Linux 门没监听 examples/hello —— 改应用不触发门'],
    [$linux, "- 'tools/probe_app_contract.py'", 'Linux 门没监听共享契约 —— 改判据不触发门'],
];
foreach ($appGateAnchors as [$text, $needle, $label]) {
    if (!str_contains($text, $needle)) {
        fail('应用门同构断裂：' . $label . '（' . $needle . '）');
    }
}
// 反向锚点 0（A263）：所有示例组合根不得出现平台实现类名 —— 应用不认识平台。
foreach (glob($root . '/examples/*/bin/Bootstrap.php') ?: [] as $bootstrapFile) {
    $bootstrapText = (string) file_get_contents($bootstrapFile);
    foreach (['Win32Platform', 'X11Platform', 'MacosPlatform'] as $platformClass) {
        if (str_contains($bootstrapText, $platformClass)) {
            fail(basename(dirname($bootstrapFile, 2)) . " 组合根出现了 {$platformClass} —— 应用不该认识平台实现（A263）");
        }
    }
}
// 反向锚点 1：判据不许退化成硬编码五条 —— 平台项必须按观测字段来。
if (preg_match('/check\([\'"]①[^)]*\)[\s\S]{0,400}check\([\'"]②[^)]*\)[\s\S]{0,400}check\([\'"]③[^)]*\)[\s\S]{0,400}check\([\'"]⑤/', $probeWindow)) {
    fail('Windows 门又长出自己的硬编码判据 —— 平台特有项应交给共享契约动态编号');
}
// 反向锚点 2：Skia 后端不许只观测不判 —— 软光栅兜底会让"Skia 门"恒绿。
$judgeBeg = strpos($appContract, 'def judge(');
$judgeBody = $judgeBeg === false ? '' : substr($appContract, $judgeBeg);
if (!str_contains($judgeBody, 'observed["backend"] == "skia"')) {
    fail('共享契约没判 backend == skia —— 产物退回软光栅时应用照样画，门却全绿');
}
// 反向锚点 3：抓图通道不许再交换一次 R/B —— XImage 的小端布局已是 probe_pixels
// 吃的 DIB BGRA 序。历史上桥把 B 写进 R 位段造成色偏；抓图若跟着交换会两次取反，
// 让"内容判据"读到的颜色与真实画面相反。
if (!str_contains($probeX11, 'r_mask == 0xFF0000 and b_mask == 0xFF')) {
    fail('X11 抓图脚本缺 masks 自证 —— 通道口径一漂移，像素判据会读到假颜色');
}
if (preg_match('/bytes\(\(b2, b1, b0/', $probeX11)) {
    fail('X11 抓图又交换 R/B —— 已按 masks 自证过是 BGRA，再交换等于两次取反');
}
fwrite(STDOUT, '  ok     应用真机门同构：' . count($appGateAnchors) . " 个链路环节 + 3 个反向判据\n");
