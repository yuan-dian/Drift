#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 调试面物理边界的**门**（判据本体在 `Build\DebugScope`；A54 L3 → A72）。
 *
 * 用法：php tools/check-debug-scope.php     # 四条结构断言 + 逐应用对账，exit 0/1
 *
 * ★ 不 require autoload：守门器不依赖 vendor，也不注册 `src/` 的 PSR-4 ——
 *   它要判的正是"哪些 `src/` 代码会被编进产物"，自己别先把它加载一遍。
 * ★ 判据的纯逻辑住 `Drift\Dev\Build\DebugScope`，合成用例在
 *   `tests/Unit/Build/DebugScopeTest.php`（unit 档，天天跑）。从前那些用例挤在
 *   脚本的 `--selftest` 里 —— 只有人记得敲才会跑，等于没有。
 */

require __DIR__ . '/Build/DebugScope.php';
require __DIR__ . '/ProjectCatalog.php';

use Drift\Dev\Build\DebugScope;
use Drift\Dev\ProjectCatalog;

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
if ($args !== []) {
    fwrite(STDERR, '用法：php tools/check-debug-scope.php（无参数；收到：' . implode(' ', $args) . "）\n");
    exit(2);
}

echo '[check-debug-scope] 结构断言：src/Debug = 驻留面白名单（' . count(DebugScope::WRITE_FACE)
    . " 项），审查面住 devtools/\n";

$failed = 0;

// ① + ②：目录集合与代码引用。
$errors = DebugScope::auditDir(DebugScope::debugFiles($root), DebugScope::WRITE_FACE);
$errors = [...$errors, ...DebugScope::auditStrayRefs(DebugScope::srcCode($root))];
if ($errors === []) {
    echo "  ✓ src/Debug 只含写面，src 不引用 Drift\\DevTools\n";
} else {
    $failed++;
    foreach ($errors as $e) {
        echo "  ✗ {$e}\n";
    }
}

// ③ + ④：逐应用的 sources / ignore 对账。
$apps = array_keys(ProjectCatalog::all($root));
sort($apps);

// ★ "0 个工程全过"是没扫描的假绿：扫描根一改，下面 8 条对账一条都不跑，闸门照样绿。
if ($apps === []) {
    $failed++;
    echo "  ✗ 工程索引扫出 0 个工程 —— 对账没有发生，这份绿没有含义\n";
}

foreach ($apps as $app) {
    $appErrors = DebugScope::checkApp($root, $app);
    if ($appErrors === []) {
        echo "  ✓ {$app}\n";
        continue;
    }
    $failed++;
    foreach ($appErrors as $e) {
        echo "  ✗ {$e}\n";
    }
}

echo $failed === 0 ? "[check-debug-scope] ✓ 全过\n" : "[check-debug-scope] ✗ {$failed} 项红\n";
exit($failed === 0 ? 0 : 1);
