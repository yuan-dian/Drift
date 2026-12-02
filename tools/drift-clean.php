<?php
declare(strict_types=1);

/**
 * `drift clean` —— 收掉构建与调试产物。
 *
 * ## 默认只列不删
 *
 * 一条命令能删掉几个 G，误触的代价远大于多敲一次 `--yes`；而"哪儿胖了"本身
 * 就是要看的信息。所以无参数时只打印清单与体积，`--yes` 才动手。
 *
 * ## 两档，按"删了要不要重编"分
 *
 *   · 默认档：纯缓存与日志（`_build/` `_codegen/` `.drift/` `build/*.out`），删完
 *     下次运行自己重建，没有额外编译。
 *   · `--all`：再加 `examples/<app>/build`、`dev/<name>/build` 与根目录的 exe/lib/exp/map/obj —— 删完
 *     下次 `drift build` 是全量，几分钟起。
 *
 * ## 不碰的东西
 *
 * `build/base.yml` 与 `build/app.manifest` 是**构建输入**，不是产物；`assets/`、
 * `_legacy-docs/`、`probes/` 的源码同理。清单写死在这里，不靠通配符猜。
 *
 * 退出码：0 成功；1 有目标删不掉（多半被进程占着）。
 */

$root = \dirname(__DIR__);
$args = \array_slice($argv, 1);
$yes = \in_array('--yes', $args, true) || \in_array('-y', $args, true);
$all = \in_array('--all', $args, true);

// 换一个仓库根：多 worktree / 测试用。清单写死，指错根最多删错 `_build`。
foreach ($args as $one) {
    if (\str_starts_with($one, '--root=')) {
        $root = \rtrim(\substr($one, 7), '/\\');
    }
}

if (\in_array('--help', $args, true) || \in_array('-h', $args, true)) {
    \fwrite(\STDOUT, <<<TXT
drift clean —— 清理构建与调试产物

  drift clean            列出可清的东西与体积（不删）
  drift clean --yes      删默认档：_build/ _codegen/ .drift/ build/*.out
  drift clean --yes --all 连 examples/*/build、dev/**/build 与根目录 exe/lib/exp/map/obj 一起

  加 --root=<dir> 换仓库根（多 worktree / 测试用）。

TXT);
    exit(0);
}

/** @return array{0: int, 1: int} 文件数、字节数 */
function measure(string $path): array
{
    if (!\file_exists($path) && !\is_link($path)) {
        return [0, 0];
    }
    if (\is_file($path) || \is_link($path)) {
        return [1, (int) @\filesize($path)];
    }

    $files = 0;
    $bytes = 0;
    $walk = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($walk as $one) {
        if ($one->isFile()) {
            $files++;
            $bytes += (int) $one->getSize();
        }
    }

    return [$files, $bytes];
}

function removeTree(string $path): bool
{
    if (!\file_exists($path) && !\is_link($path)) {
        return true;
    }
    if (\is_file($path) || \is_link($path)) {
        return @\unlink($path);
    }

    $ok = true;
    $walk = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($walk as $one) {
        $ok = ($one->isDir() ? @\rmdir($one->getPathname()) : @\unlink($one->getPathname())) && $ok;
    }

    return @\rmdir($path) && $ok;
}

function human(int $bytes): string
{
    if ($bytes >= 1073741824) {
        return \sprintf('%.2f GB', $bytes / 1073741824);
    }
    if ($bytes >= 1048576) {
        return \sprintf('%.1f MB', $bytes / 1048576);
    }
    if ($bytes >= 1024) {
        return \sprintf('%.0f KB', $bytes / 1024);
    }

    return $bytes . ' B';
}

// ── 目标清单 ─────────────────────────────────────────────────────────────
/** @var list<array{0: string, 1: string}> 路径、说明 */
$targets = [
    [$root . '/_build', '工具链工作目录（私有 ini / 构建日志 / 截图）'],
    [$root . '/_codegen', 'codegen 门的工作目录'],
    [$root . '/.drift', '调试会话与黑匣子'],
];
foreach (\glob($root . '/build/*.out') ?: [] as $one) {
    $targets[] = [$one, '诊断报告'];
}

if ($all) {
    $buildDirs = array_merge(
        \glob($root . '/examples/*/build', \GLOB_ONLYDIR) ?: [],
        \glob($root . '/dev/*/build', \GLOB_ONLYDIR) ?: [],
        is_dir($root . '/dev/build') ? [$root . '/dev/build'] : [],
    );
    foreach ($buildDirs as $one) {
        $targets[] = [$one, 'AOT 增量缓存'];
    }
    // 根目录的构建产物：dev.exe / 各 app 的 exe / probes 的 exe 与中间件
    foreach (['*.exe', '*.lib', '*.exp', '*.map', '*.obj'] as $pattern) {
        foreach (\glob($root . '/' . $pattern) ?: [] as $one) {
            $targets[] = [$one, '构建产物'];
        }
    }
}

// ── 列清单 ───────────────────────────────────────────────────────────────
$rows = [];
$totalFiles = 0;
$totalBytes = 0;
foreach ($targets as [$path, $about]) {
    [$files, $bytes] = measure($path);
    if ($files === 0) {
        continue;
    }
    $totalFiles += $files;
    $totalBytes += $bytes;
    $rows[] = [$path, $about, $files, $bytes];
}

if ($rows === []) {
    \fwrite(\STDOUT, "没有可清理的东西。\n");
    exit(0);
}

\usort($rows, static fn(array $a, array $b): int => $b[3] <=> $a[3]);

\fwrite(\STDOUT, \sprintf(
    "%s：%d 项，共 %s\n\n",
    $yes ? '清理' : '可清理',
    \count($rows),
    human($totalBytes),
));

$width = 0;
foreach ($rows as [$path]) {
    $width = \max($width, \strlen($path));
}
foreach ($rows as [$path, $about, $files, $bytes]) {
    \fwrite(\STDOUT, \sprintf(
        "  %s  %8s  %6d 文件  %s\n",
        \str_pad($path, $width),
        human($bytes),
        $files,
        $about,
    ));
}

if (!$yes) {
    \fwrite(\STDOUT, "\n加 --yes 才真的删；加 --all 连构建产物一起（下次全量重编）。\n");
    exit(0);
}

// ── 执行 ─────────────────────────────────────────────────────────────────
$failed = [];
foreach ($rows as [$path]) {
    if (!removeTree($path)) {
        $failed[] = $path;
    }
}

\fwrite(\STDOUT, "\n");

if ($failed !== []) {
    \fwrite(\STDERR, "删不掉（多半被进程占着，关掉宿主 / 编辑器再试）：\n");
    foreach ($failed as $path) {
        \fwrite(\STDERR, '  ' . $path . "\n");
    }
    exit(1);
}

\fwrite(\STDOUT, "清完，共释放 " . human($totalBytes) . "。\n");
exit(0);
