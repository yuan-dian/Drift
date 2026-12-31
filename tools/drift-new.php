#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * `drift-new` —— 生成一个新的 Drift 应用工程（仓库外独立目录）。
 *
 *   php bin/drift new <目录> [--name=<名字>] [--template=hello]
 *   php bin/drift new ../my-app
 *   php bin/drift new ../my-app --name my-app
 *
 * ★ 模板在 tools/Scaffold/templates/<模板>/，生成逻辑在 Drift\Dev\Scaffold\NewProject。
 * ★ 目标目录必须不存在；拒绝生成在框架仓库内（新工程要独立 vendor 与 composer.json）。
 * ★ 相对目录按调用者 cwd 解析（`bin/drift` 转发前已转成绝对路径）。
 */
require __DIR__ . '/autoload.php';

use Drift\Dev\Scaffold\NewProject;

function usage(): void
{
    fwrite(STDOUT, <<<TXT
    drift-new —— 生成一个新的 Drift 应用工程

      用法： php bin/drift new <目录> [--name=<名字>] [--template=hello]

      <目录>         目标目录（必须不存在，且不能在框架仓库内）
      --name=<名字>  应用名；缺省取目录名（小写字母开头，只含 a-z / 0-9 / -，最长 32）
      --template=... 模板，默认 hello（可选：hello）
      --help         本帮助

    TXT);
}

$root = \dirname(__DIR__);
$raw = \array_slice($argv ?? [], 1);
$target = '';
$name = null;
$template = 'hello';
$help = false;
for ($i = 0; $i < \count($raw); $i++) {
    $arg = $raw[$i];
    if ($arg === '--help' || $arg === '-h') {
        $help = true;
    } elseif (\str_starts_with($arg, '--name=')) {
        $name = \substr($arg, 7);
    } elseif ($arg === '--name') {
        $name = $raw[++$i] ?? '';
    } elseif (\str_starts_with($arg, '--template=')) {
        $template = \substr($arg, 11);
    } elseif ($arg === '--template') {
        $template = $raw[++$i] ?? '';
    } elseif (\str_starts_with($arg, '-')) {
        \fwrite(STDERR, "未知参数：{$arg}\n\n");
        usage();
        exit(2);
    } elseif ($target !== '') {
        \fwrite(STDERR, "只能给一个目标目录，收到多余的：{$arg}\n\n");
        usage();
        exit(2);
    } else {
        $target = $arg;
    }
}
if ($help) {
    usage();
    exit(0);
}
if ($target === '') {
    usage();
    exit(2);
}

try {
    $files = NewProject::create($root, $target, $name, $template);
} catch (\InvalidArgumentException | \RuntimeException $error) {
    \fwrite(STDERR, '[drift-new] ✗ ' . $error->getMessage() . "\n");
    exit(2);
}

$shown = \str_replace('\\', '/', (string) (\realpath($target) ?: $target));
\fwrite(STDOUT, "已创建 Drift 应用：{$shown}（" . \count($files) . " 个文件）\n");
foreach ($files as $file) {
    \fwrite(STDOUT, "  {$file}\n");
}
\fwrite(STDOUT, "\n下一步：\n");
\fwrite(STDOUT, "  cd {$shown}\n");
\fwrite(STDOUT, "  composer install\n");
\fwrite(STDOUT, "  php vendor/bin/drift dev      # 开发态（改 PHP 重启窗口）\n");
\fwrite(STDOUT, "  php vendor/bin/drift build    # AOT 构建\n");
