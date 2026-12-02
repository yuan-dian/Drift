<?php
declare(strict_types=1);

namespace Drift\Dev;

/**
 * `drift-build` —— 真机构建一个应用，出 exe。
 *
 * 只做三件事：
 *   ① **把 bash 变成 MSVC 环境** —— tpc 自己找不到 cl.exe / ini / PHPX；
 *   ② **跑 tpc**，stdout/stderr 直接接终端（不经管道 ⇒ 实时，没有缓冲坑）；
 *   ③ **判产物** —— `exit==0` **且** exe 是新写出来的，缺一不可。
 *
 * 编译决策全归 tpc：它按 `build-dir/cache` 做增量。`--full` 只透传 `--force`。
 * 这里没有输入指纹、没有 SKIP、没有清缓存 —— 那些是重复 tpc 已有的能力。
 *
 * ★ 为什么不能直接手敲 `php tpc.php --project ...`：四个实测坑，
 *   每个都表现为"看不出根因的失败"：
 *   ① tpc **不加载同目录 php.ini** ⇒ 缺 mbstring 直接 Fatal（必须 PHPRC）；
 *   ② 发行版 ini 的 `extension_dir` 相对 cwd ⇒ 抄一份改成绝对路径；
 *   ③ `PHPX_HOME` 不设 ⇒ `phpx directory not found`；
 *   ④ `cl.exe` 要 `INCLUDE`/`LIB`/`PATH`（`vcvars64.bat` 干的事），bash 里没法 `call`。
 *   ⇒ 这四条的定位与拼装都在 `Doctor\Environment`，本文件只消费。
 */

use Drift\Dev\Doctor\Environment;
use Drift\Dev\Doctor\EnvironmentException;

require_once __DIR__ . '/autoload.php';

const ROOT = __DIR__ . '/..';

function fail(string $message): never
{
    fwrite(STDERR, "[drift-build] ✗ {$message}\n");
    exit(1);
}

/** 反斜杠化：PHP 是原生 Windows 程序，不认 `/d/...` */
function win(string $path): string
{
    return str_replace('/', '\\', $path);
}

/**
 * 运行时 ini + 信任根，落在 exe 旁边。
 *
 * ★ 必需：AOT exe 靠**同目录** `php.ini` 加载扩展，缺了就是 `\mb_substr` 未定义；
 *   证书缺了 HTTPS 报 "unable to get local issuer certificate"。
 * ★ 这里写构建机 `extension_dir` 的绝对路径 —— 真机探针以仓库根为 cwd 派生临时
 *   ini，相对的 `ext/` 会解析到不存在的目录。分发包不用这份（CI 另生成）。
 */
function distributeRuntime(string $root, string $distRoot): void
{
    $ini = "{$root}/php.ini";
    $text = 'extension_dir = "' . win($distRoot) . "/ext/\"\n"
        . "extension=mbstring\nextension=openssl\nextension=curl\n";
    file_put_contents($ini, $text);
    fwrite(STDOUT, "[drift-build] ✓ 运行时 ini → {$ini}（mbstring / openssl / curl）\n");

    $bundle = "{$root}/assets/cacert.pem";
    if (is_file($bundle)) {
        copy($bundle, "{$root}/cacert.pem");
        fwrite(STDOUT, "[drift-build] ✓ TLS 信任根 → {$root}/cacert.pem\n");
    } else {
        fwrite(STDOUT, "[drift-build] ! 没有 assets/cacert.pem ⇒ HTTPS 只能靠系统证书库\n");
    }
}

function usage(): never
{
    fwrite(STDOUT, <<<TXT
    drift-build —— 真机构建一个应用，出 exe

      用法： php tools/drift-build.php [应用名或工程路径] [--full]

      应用名    ⇒ `examples/<名字>/project.yml` 或 `dev/<名字>/project.yml`
      工程路径  ⇒ 目录或 `.yml`（`probes/io_pool`；约定目录名 == `name:`）
      省略      ⇒ 当前目录有 `project.yml` 就编它，否则 `hello`

      ★ 产物落在工程所在目录；工程在本仓内时落仓库根。

      --full       给 tpc 传 `--force`，重新翻译全部源码（怀疑产物 stale 时用）
      --help       本帮助

      ★ 模式 / 优化级别 / 并发数都在 project.yml（或它 include 的 base.yml）里声明，
        本脚本不往 tpc 命令行追加 `-m` / `-O` / `-j`。

    ★ 默认走 tpc 的增量（不清缓存、不删 build）。耗时按工程 yml 的并发配置与机器决定；
      想彻底重建：`--full`，或手动删 `build/` 与工程目录下的 `build/`。

    ★ 环境变量：DRIFT_TPC_ENTRY / DRIFT_MSVC / DRIFT_KITS /
      DRIFT_SDK_VERSION / DRIFT_PHPX_HOME 换机器时覆盖。
      DRIFT_SKIA_HOME 指向 Skia 包（默认 `<框架根>/cpp/skia`），只影响 `-I` / `-L`。

    TXT);
    exit(0);
}

/**
 * Skia 根目录 → 追加到 tpc 命令行的 `-I` / `-L`。
 *
 * 为什么不写在 yml 里：`cxx-flags` / `ld-flags` 原样拼进命令行、不做路径解析
 * （`Translator.php:4698`）⇒ 写在那里只能相对 cwd，而 cwd 是本脚本钉的仓库根。
 * 应用住在框架仓里时一切正常，搬到别处立刻 C1083 + LNK2019。
 * `-I` / `-L` 可重复且收绝对路径（`Translator.php:630/656`），是唯一能带定位的通道。
 *
 * 缺失必须响亮失败：静默跳过会变成链接期几十条 LNK2019，或编出一个没链 Skia 的 exe。
 * 名字复用 `DRIFT_SKIA_HOME`（Linux 探针已在用），不另起 `DRIFT_SKIA_DIR`。
 *
 * @return list<string>
 */
function skiaArgs(string $root): array
{
    $configured = getenv('DRIFT_SKIA_HOME');
    $home = is_string($configured) && trim($configured) !== ''
        ? trim($configured)
        : $root . '/cpp/skia';

    $real = realpath($home);
    if ($real === false || !is_dir($real)) {
        fail("找不到 Skia 根目录：{$home}\n"
            . "  ⇒ 跑 `php tools/fetch-deps.php` 取回依赖包，或设 DRIFT_SKIA_HOME 指向已解包的目录");
    }

    $header = $real . '/include/core/SkCanvas.h';
    $lib = $real . '/out/Release-x64/skia.lib';
    if (!is_file($header)) {
        fail("Skia 目录不完整：{$real} 缺 include/core/SkCanvas.h（是不是指到了 Linux 产物？）");
    }
    if (!is_file($lib)) {
        fail("Skia 目录不完整：{$real} 缺 out/Release-x64/skia.lib（是不是指到了 Linux 产物？）");
    }

    fwrite(STDOUT, "[drift-build] Skia ：{$real}\n");

    return ['-I', $real, '-L', $real . '/out/Release-x64'];
}

// ────────────────────────────────────────────────────────────── 参数 ──

$argvRest = array_slice($argv, 1);
if (in_array('--help', $argvRest, true) || in_array('-h', $argvRest, true)) {
    usage();
}

$full = false;
$target = null;

for ($i = 0; $i < count($argvRest); $i++) {
    $arg = (string) $argvRest[$i];
    if ($arg === '--full') {
        $full = true;
        continue;
    }
    if ($arg !== '' && $arg[0] === '-') {
        fail("未知选项：{$arg}（见 --help）");
    }
    if ($target !== null) {
        fail("只收一个位置参数，多给了：{$arg}");
    }
    $target = $arg;
}

// 不给参数时优先当前目录：应用根下有 project.yml 就编它（真实应用的用法），
// 否则回落到示例 hello（在仓库根敲命令时的习惯用法）。
$cwd = (string) getcwd();
$target ??= is_file($cwd . '/project.yml') ? $cwd : 'hello';

// ──────────────────────────────────────────────────────── 工程与产物 ──
//
// ★ 为什么名字和路径合一：探针自己写一份构建脚本，就是第 4 份 MSVC 环境配方，
//   而它复制不了运行时 ini 与这套诊断格式。

$root = realpath(ROOT);
if ($root === false) {
    fail('解析仓库根失败');
}

$looksLikePath = str_contains($target, '/') || str_contains($target, '\\')
    || str_ends_with($target, '.yml') || str_ends_with($target, '.yaml');

if ($looksLikePath) {
    $project = $target;
    if (!str_starts_with($project, '/') && preg_match('#^[A-Za-z]:#', $project) !== 1) {
        $project = $root . '/' . $project;   // 相对仓库根
    }
    if (is_dir($project)) {
        $project .= '/project.yml';
    }
    $resolved = realpath($project);
    if ($resolved === false || !is_file($resolved)) {
        fail("找不到工程文件：{$target}");
    }
    $project = $resolved;
    // ★ 约定：目录名 == `name:`。tpc 把 exe 落在 cwd、文件名取自 `name:`，
    //   这里按目录名算路径 ⇒ 不一致时的症状是"构建成功但找不到产物"。
    $app = basename(dirname($project));
} else {
    $app = $target;
    if (preg_match('/^[A-Za-z0-9_-]+$/', $app) !== 1) {
        fail("应用名不合法：{$app}");
    }
    $relative = ProjectCatalog::resolve($root, $app);
    if ($relative === null) {
        fail("找不到工程文件：{$app}（examples/ 或 dev/ 下没有同名工程）");
    }
    $project = "{$root}/{$relative}/project.yml";
}

// 产物落在**工程所在目录**；工程在本仓内时落仓库根（探针与既有脚本都按这个位置找）。
// tpc 把 exe 与 `/MAP` 写在 cwd ⇒ cwd 必须跟着这个决定走。
$projectDir = dirname($project);
$outRoot = str_starts_with($projectDir, $root) ? $root : $projectDir;
$exe = "{$outRoot}/{$app}.exe";

// ───────────────────────────────────────────────────────────── 环境 ──

try {
    $prepared = Environment::prepare($root);
} catch (EnvironmentException $e) {
    fail($e->getMessage());
}

// 宿主注入的变量可能把环境块顶过 Windows 上限（32767 字节），Environment 已裁过。
// 说出来，免得有人以为自己设的变量"没生效"。
if ($prepared->envPruned !== []) {
    $names = array_keys($prepared->envPruned);
    fwrite(STDOUT, sprintf(
        "[drift-build] 环境已裁剪 %d 项（%d 字节）：%s\n",
        count($names),
        array_sum($prepared->envPruned),
        implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? ' …' : ''),
    ));
}

// ───────────────────────────────────────────────────────────── 构建 ──

// ★ `-m` / `-O` / `-j` 全部由 project.yml（或它 include 的 base.yml）决定：
//   `mode: bin`、`job: 16` 等就在那里。命令行再追加一份不是"显式"，是覆盖 ——
//   改 yml 不生效，且这里曾把并发钉成 1，让全量构建从分钟级拖到十分钟级。
//   例外是 `-I` / `-L`：它们不是编译策略，是"外部包在哪"（见 skiaArgs）。
$command = [
    PHP_BINARY,
    $prepared->tpcEntry,
    '--project', $project,
    ...skiaArgs($root),
];
if ($full) {
    $command[] = '--force';
}

// 先打印再跑：构建失败时第一问永远是"到底调了什么、用了哪套 env"。
$shown = array_map(
    static fn(string $part): string => str_contains($part, ' ') ? '"' . $part . '"' : $part,
    $command,
);
fwrite(STDOUT, '[drift-build] argv：' . implode(' ', $shown) . "\n");
fwrite(STDOUT, "[drift-build] cwd ：{$outRoot}\n");

// ★ 先删旧产物：否则"tpc 失败 + 上一轮的 exe 还在"会被下面的判据读成成功
//   （判据是 exit==0 **且** exe 存在，两个条件都必要）。
if (is_file($exe) && !@unlink($exe)) {
    fail("删不掉旧产物 {$exe} —— 可能还有进程在跑（Windows 会锁住运行中的 exe）");
}

$started = microtime(true);

// ★ stdout/stderr **直接接终端**（传 STDOUT / STDERR 资源），不经管道：
//   Windows 匿名管道设不了非阻塞（`stream_set_blocking` 返回 false），读管道会
//   阻塞到进程退出 ⇒ 构建期间零输出，"真卡"与"只是慢"在屏幕上一模一样。
// ★ 数组形态 + bypass_shell：不经 cmd.exe，父进程被截断时不会多一个孤儿层。
$process = proc_open(
    $command,
    [0 => ['file', 'nul', 'r'], 1 => STDOUT, 2 => STDERR],
    $pipes,
    $outRoot,
    $prepared->env,
    ['bypass_shell' => true],
);
if (!is_resource($process)) {
    fail('启动 tpc 失败');
}
$code = proc_close($process);

// 双判据：exit 只说明 tpc 自认为结束了，产物在才是真编出来了。
if ($code !== 0 || !is_file($exe)) {
    fail(sprintf('构建失败（exit=%d，%.1fs）', $code, microtime(true) - $started));
}

fwrite(STDOUT, sprintf(
    "[drift-build] ✓ %s（%.1f MB，%.1fs）\n",
    $exe,
    (float) filesize($exe) / 1048576.0,
    microtime(true) - $started,
));

distributeRuntime($outRoot, $prepared->distRoot);
