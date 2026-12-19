<?php
declare(strict_types=1);

/**
 * PHPUnit 的 bootstrap。
 *
 * ★ 锚死本仓源码：走 `tools/autoload.php`（Composer 的 ClassLoader + 各示例的
 *   `App\*` 前缀），不各自 require 一遍。`vendor` 同时提供 PHPUnit 自己的类。
 */

require __DIR__ . '/../../tools/autoload.php';
require __DIR__ . '/functions.php';

// 桥的解释器替身（与 `tools/smoke.php` 共用同一份 —— 见 tools/fakes/*.php 头注）。
// ★ 必须在测试类加载之前 require：`SkiaCanvas` / `Win32WindowHost` 直调全局
//   `drift_*` 函数，缺了就是 "Call to undefined function"（而不是可断言的假数据）。
require_once __DIR__ . '/../../tools/fakes/skia.php';
require_once __DIR__ . '/../../tools/fakes/text.php';
require_once __DIR__ . '/../../tools/fakes/win32.php';
require_once __DIR__ . '/../../tools/fakes/x11.php';
require_once __DIR__ . '/../../tools/fakes/macos.php';

/**
 * 本次运行的一切临时产物都落这一个目录，退出时整树删除。
 *
 * 以前每个用例自己拼 `sys_get_temp_dir() . '/drift-xxx-' . getmypid()`，再自己
 * unlink + rmdir。实测 278 项残留、94 个非空目录 —— 残留是嵌套的
 * （`missing/deep/`、`.drift/`、`ready.json`），flat 删除遇嵌套静默失败。
 *
 * 这里不去改那 61 个用例：`sys_get_temp_dir()` 在 Windows 上读进程环境变量且
 * **首次调用即缓存**，所以只要在任何人调用它之前把 TMP/TEMP 指到统一根，整个
 * 进程（含被调用的产品代码）的临时文件就都落进来了。取 base 必须走 getenv，
 * 一旦先调 sys_get_temp_dir() 缓存就定死，重定向失效。
 */
$base = \getenv('TMP') ?: \getenv('TEMP') ?: \getenv('TMPDIR');
$root = '';
if ($base !== false && $base !== '') {
    $root = \rtrim($base, '/\\') . \DIRECTORY_SEPARATOR
        . 'drift-test-' . \getmypid() . '-' . \bin2hex(\random_bytes(3));
    if (!\mkdir($root, 0700, true) && !\is_dir($root)) {
        $root = '';
    }
}
if ($root !== '') {
    \putenv('TMP=' . $root);
    \putenv('TEMP=' . $root);
    // 重定向失败不回退：$root 是我们自己建的，删它永远安全；只是本进程的临时文件
    // 仍会散在 base 下。真失效了要能看见，否则这层就成了摆设。
    if (\realpath(\sys_get_temp_dir()) !== \realpath($root)) {
        \fwrite(\STDERR, '[drift-test] 临时目录重定向未生效（sys_get_temp_dir 已被缓存）' . \PHP_EOL);
    }
} else {
    // 环境里连 TMP/TEMP 都没有：只能在系统临时目录下另起一个，旧文件仍会散落，
    // 但至少新代码有地方可去。
    $root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR
        . 'drift-test-' . \getmypid() . '-' . \bin2hex(\random_bytes(3));
    \mkdir($root, 0700, true);
}

// 本次运行允许删除的边界：`$root` 解析后的真身。
$rootReal = \realpath($root);
if ($rootReal === false) {
    $rootReal = $root;
}

$removeTree = static function (string $path) use (&$removeTree, $rootReal): void {
    // ★ **逐路径**复核，不只在入口复核一次：Windows 的 junction 在 `is_link()`
    //   眼里是普通目录，`is_dir()` 为真 ⇒ 递归会顺着它走进仓库。12-13 的四次事故
    //   就是 `drift-composer-smoke/vendor/yuan-dian/drift → 仓库根` 这个形状；
    //   入口守卫挡得住"根本身是 junction"，挡不住"根**下面**挂了一个 junction"。
    $real = \realpath($path);
    if ($real !== false && $real !== $rootReal
        && !\str_starts_with($real, \rtrim($rootReal, '/\\') . \DIRECTORY_SEPARATOR)) {
        return;
    }

    if (\is_dir($path) && !\is_link($path)) {
        foreach (\scandir($path) ?: [] as $one) {
            if ($one !== '.' && $one !== '..') {
                $removeTree($path . '/' . $one);
            }
        }
        @\rmdir($path);

        return;
    }
    @\unlink($path);
};

\register_shutdown_function(static function () use ($root, $removeTree, $base): void {
    if (!\is_dir($root)) {
        return;
    }
    // ★ 只删本进程自建根：解析后必须仍在 TMP/TEMP 之下，挡住 junction 指到仓库。
    $baseReal = ($base !== false && $base !== '') ? \realpath($base) : \realpath(\sys_get_temp_dir());
    $rootReal = \realpath($root);
    if ($baseReal !== false && $rootReal !== false
        && \str_starts_with($rootReal, \rtrim($baseReal, '/\\') . \DIRECTORY_SEPARATOR)) {
        $removeTree($root);
    }
});

// 黑盒落的是 `getcwd()/.drift/blackbox-<对象号>.json`（产品行为，崩溃取证用）。
// 测试的 cwd 是仓库根，一次全量能往项目里扔上百个。正常退出时它们毫无用处
// （没崩就没人读），所以回收本次运行写的那批；旧时间戳的不动，那可能是真机
// 调试留下的现场。
$startedAt = $_SERVER['REQUEST_TIME'] ?? \time();
\register_shutdown_function(static function () use ($startedAt): void {
    $cwdDrift = \getcwd() . \DIRECTORY_SEPARATOR . '.drift';
    foreach (\glob($cwdDrift . \DIRECTORY_SEPARATOR . 'blackbox-*') ?: [] as $one) {
        if (\is_file($one) && \filemtime($one) >= $startedAt) {
            @\unlink($one);
        }
    }
});

// ★ 不做「扫 TEMP 下历史 drift-*」的兜底清理：那些目录里常有
//   vendor/yuan-dian/drift → 仓库根的 junction，Windows 的 is_link() 认不出它，
//   递归会横扫整个仓库（12-13 四次事故）。遗留临时文件宁可留着。

// 测试进程的 cwd 是仓库根，默认日志路径会把 Errors.log 写在项目里。
\Drift\Errors::setLogPath($root . \DIRECTORY_SEPARATOR . 'Errors.log');

// 两个诊断量具默认写 `build/*.out`（相对 cwd）。测试会把 $on 强行置真，
// 于是每轮都在仓库里留两份报告 —— 落点跟日志一样重定向。
\Drift\App\FramePhase::$report = $root . \DIRECTORY_SEPARATOR . 'frame.trace.out';
\Drift\Layout\LayoutSelfCheck::$report = $root . \DIRECTORY_SEPARATOR . 'layout.check.out';
