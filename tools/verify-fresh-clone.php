<?php
declare(strict_types=1);

/**
 * 1.0「构建可达」门槛的可重跑验证：陌生人的干净 checkout → hello。
 *
 * 与手敲一串命令的差别：子进程隔离 HOME / COMPOSER_HOME、清空 token（取包本来就
 * 没有 token 路径，这是给 clone / composer 的双保险）；任何一步失败都报出停在哪里，
 * 并把"网络/渠道"与"产品/工具链"分开，别把代理断流记成产品缺陷。
 *
 *   php tools/verify-fresh-clone.php [--dir=_build/fresh-checkout] [--app=hello]
 *                                    [--skip-clone] [--keep]
 */
$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$dir = $root . '/_build/fresh-checkout';
$app = 'hello';
$skipClone = in_array('--skip-clone', $args, true);
$keep = in_array('--keep', $args, true);
foreach ($args as $arg) {
    if (str_starts_with($arg, '--dir=')) {
        $dir = substr($arg, 6);
    } elseif (str_starts_with($arg, '--app=')) {
        $app = substr($arg, 6);
    }
}
$dir = rtrim($dir, '/\\');

$sandbox = $root . '/_build/fresh-env';
if (!is_dir($sandbox)) {
    mkdir($sandbox, 0700, true);
}

/** 子进程环境：没有任何 token 来源，也没有复用本机 vendor/cpp 的捷径。 */
function cleanEnv(string $sandbox, string $root): array
{
    $env = getenv();
    foreach (['GITHUB_TOKEN', 'GH_TOKEN', 'DRIFT_DEPS_URL'] as $name) {
        unset($env[$name]);
    }
    $env['HOME'] = $sandbox;
    $env['USERPROFILE'] = $sandbox;
    $env['COMPOSER_HOME'] = $sandbox . '/composer';
    $env['COMPOSER_NO_INTERACTION'] = '1';
    $env['GIT_TERMINAL_PROMPT'] = '0';
    // 编译器/SDK 是用户该装的档 B 工具链，从宿主继承；Skia 必须从公开包取，不继承。
    unset($env['DRIFT_SKIA_HOME']);
    if (!isset($env['DRIFT_TPC_ENTRY']) && is_file(dirname($root) . '/typephp/bin/tpc.php')) {
        $env['DRIFT_TPC_ENTRY'] = dirname($root) . '/typephp/bin/tpc.php';
    }

    return $env;
}

/** @return array{0:int,1:list<string>} */
function run(string $label, string $cmd, string $cwd, array $env, bool $network): array
{
    printf("\n=== %s ===\n%s\n", $label, $cmd);
    $proc = proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes, $cwd, $env);
    if (!is_resource($proc)) {
        return [1, ['无法启动子进程']];
    }
    $code = proc_close($proc);
    printf("--- %s：%s（exit=%d）---\n", $label, $code === 0 ? 'PASS' : 'FAIL', $code);

    return [$code, $network ? ['网络/公开渠道'] : ['产品/工具链']];
}

$env = cleanEnv($sandbox, $root);
$php = escapeshellarg(PHP_BINARY);
$results = [];

if (!$skipClone) {
    $originLines = [];
    $originCode = 0;
    exec('git -C ' . escapeshellarg($root) . ' remote get-url origin', $originLines, $originCode);
    $origin = trim($originLines[0] ?? '');
    if ($originCode !== 0 || (!str_starts_with($origin, 'https://') && !str_starts_with($origin, 'http://'))) {
        fwrite(STDERR, "origin 不是公开 http(s) 地址（{$origin}）：门槛要验的是公开渠道，不能用本地路径冒充。\n");
        exit(2);
    }
    if (is_dir($dir)) {
        fwrite(STDERR, "目标目录已存在：{$dir}（换 --dir 或先手工移走，本脚本不替你删）。\n");
        exit(2);
    }
    $results[] = ['匿名 clone', ...run('匿名 clone', 'git clone --depth=1 ' . escapeshellarg($origin) . ' ' . escapeshellarg($dir), $root, $env, true)];
} elseif (!is_dir($dir)) {
    fwrite(STDERR, "--skip-clone 要求 {$dir} 已存在。\n");
    exit(2);
}

$clean = is_dir($dir);
if (!$clean) {
    fwrite(STDERR, "没有干净的 checkout，后续步骤不跑。\n");
}
if ($clean) {
    foreach (['vendor', 'cpp/skia', 'cpp/skia-linux'] as $path) {
        if (is_dir($dir . '/' . $path)) {
            fwrite(STDERR, "不是干净 checkout：{$path} 已存在 —— 门槛不许借用本机预置的 vendor/cpp。\n");
            $clean = false;
        }
    }
}
if ($clean) {
    $results[] = ['匿名取依赖包', ...run('匿名取依赖包', $php . ' tools/fetch-deps.php', $dir, $env, true)];
    $results[] = ['composer install', ...run('composer install', 'composer install --prefer-dist --no-progress --no-dev', $dir, $env, true)];
    $results[] = ['doctor(build)', ...run('doctor(build)', $php . ' tools/doctor.php --scope=build --quiet', $dir, $env, false)];
    $results[] = ['全量 AOT', ...run('全量 AOT', $php . ' tools/drift-build.php ' . escapeshellarg($app) . ' --full', $dir, $env, false)];
    $results[] = ['真机探针', ...run('真机探针', 'python tools/probe-window.py ' . escapeshellarg($app), $dir, $env, false)];
}

printf("\n=== 门槛汇总 ===\n");
$failed = $clean || $results !== [] ? 0 : 1;
foreach ($results as [$label, $code, $class]) {
    printf("  %s %-16s exit=%d [%s]\n", $code === 0 ? '✓' : '✗', $label, $code, implode('', $class));
    if ($code !== 0) {
        ++$failed;
    }
}
printf("=== %s ===\n", $failed === 0 ? '构建可达：PASS' : "构建可达：FAIL（{$failed} 步未过）");
exit($failed === 0 ? 0 : 1);
