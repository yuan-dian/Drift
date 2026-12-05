<?php
declare(strict_types=1);

/**
 * Web 调试页前后端对账的**门**（判据本体在 `Build\WebRoutes`）。
 *
 * ★ 不 require autoload：守门器只读文本，不加载它要检查的那套代码。
 * ★ 合成用例在 `tests/Unit/Build/WebRoutesTest.php`（unit 档，天天跑）；
 *   脚本不再带 `--selftest` —— 判据有没有牙由缺陷题库统一回答。
 *   用法：php tools/check-web-routes.php（exit 0 过 / 1 红）。
 */

require __DIR__ . '/Build/WebRoutes.php';

use Drift\Dev\Build\WebRoutes;

$root = \dirname(__DIR__);
$webDir = $root . '/devtools/View';
$php = (string) \file_get_contents($webDir . '/Web.php');
$js = (string) \file_get_contents($webDir . '/web/app.js');
$html = (string) \file_get_contents($webDir . '/web/index.html');

$routes = WebRoutes::parseRoutes($php);
$refs = WebRoutes::parseRefs($js);
$ids = WebRoutes::parseIds($js);

echo '[check-web-routes] 后端 ' . \count($routes) . ' 条路由 / 前端引用 '
    . \count($refs) . ' 条 /api 路径 / ' . \count($ids) . " 个元素 id\n";

$errors = WebRoutes::diffRoutes($routes, $refs, WebRoutes::externalRoutes());
$errors = [...$errors, ...WebRoutes::diffIds($ids, WebRoutes::parseHtmlIds($html))];
$errors = [...$errors, ...WebRoutes::auditNonEmpty($routes, $refs, $ids)];
$errors = [
    ...$errors,
    ...WebRoutes::auditAssets(
        WebRoutes::parseAssets($php),
        $routes,
        static fn (string $name): bool => \is_file($webDir . '/web/' . $name),
    ),
];

if ($errors === []) {
    echo "[check-web-routes] ✓ 前后端对得上\n";
    exit(0);
}

foreach ($errors as $e) {
    \fwrite(STDERR, "  - {$e}\n");
}
echo '[check-web-routes] ✗ ' . \count($errors) . " 条红\n";
exit(1);
