<?php
declare(strict_types=1);

/**
 * 工具入口的 autoload 引导。
 *
 * ★ PSR-4 解析交给 Composer；这里只补两件 Composer 不知道的事：
 *   ① 示例命名空间 —— 在各示例自己的 composer.json 里，根包不声明；
 *   ② 解释器下的 `drift_thread_id()` 替身（真实实现只在 AOT 产物里）。
 * ★ 两种安装形态：本仓自用时 autoloader 在 `<仓库根>/vendor/`；作为依赖装进应用时
 *   本包在 `<应用>/vendor/yuan-dian/drift`，autoloader 在 `<应用>/vendor/autoload.php`
 *   （`vendor/bin/drift` 走的就是这一种）。后者的 App\* 前缀由应用自己的清单声明。
 * ★ 前置：`composer install`。
 */

$root = dirname(__DIR__);
$own = $root . '/vendor/autoload.php';
$composer = is_file($own) ? $own : dirname($root, 2) . '/autoload.php';
if (!is_file($composer)) {
    fwrite(STDERR, "缺少 vendor/autoload.php —— 先运行 composer install\n");
    exit(2);
}

/** @var \Composer\Autoload\ClassLoader $loader */
$loader = require $composer;

if ($composer === $own) {
    require_once __DIR__ . '/Psr4Table.php';

    foreach (\Drift\Dev\Psr4Table::prefixes($root) as $prefix => $dirs) {
        if (!str_starts_with($prefix, 'App\\')) {
            continue;
        }
        $loader->addPsr4($prefix, array_map(
            static fn(string $dir): string => $root . '/' . $dir,
            $dirs
        ));
    }
}

// ── 壳函数替身（解释器下没有 C++ 桥）───────────────────────────────
// smoke / preview 用 php.exe 直接跑框架代码，而 `drift_thread_id()` 的真实实现住在
// `cpp-src/win32/drift_win32.cc`（只有 AOT 产物才有）。单线程解释器里"UI 线程"就是当前线程
// ⇒ 给一个固定的非零值即可（`0` 表示"未挂载"，不能拿来顶替）。
if (!function_exists('drift_thread_id')) {
    function drift_thread_id(): int
    {
        return 1;
    }
}

// TypePHP 0.12.0 起 string 不可变，AOT 侧通过 `std::writeBuffer()` / `std::readBuffer()`
// 取可变字节缓冲；dev 壳 / 测试的解释器侧补等价实现，让同一份业务源码两端都能跑（见文件头注）。
require_once __DIR__ . '/fakes/buffer.php';
