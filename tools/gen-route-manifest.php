<?php
declare(strict_types=1);

/**
 * 从应用页面类的 `public static function route(): NavItem` 生成 AOT 导航清单。
 *
 * 用法：
 *   php tools/gen-route-manifest.php <app>            # 写入，app 可为 showcase 或 examples/showcase
 *   php tools/gen-route-manifest.php <app> --check    # 只检查是否过期
 *   php tools/gen-route-manifest.php --selftest
 *
 * 应用根与命名空间从 `Psr4Table` 聚合的 PSR-4 表推导（根 + 各示例自己的清单），
 * 不内置应用名。AOT 不能运行期扫目录，清单必须是编译期可见的静态方法；扫描只认
 * `src/Pages/*.php` 一层。顺序沿用现有清单，新页按类名追加，删页自动移除。
 *
 * ★ 页面自身持有 `NavItem`（id/标题/图标/工厂），生成器只产出 `XPage::route()`
 *   的静态调用清单 —— 改标题、图标、工厂都不必重跑生成器，只有增删页面才重跑。
 *   `CLASSES` 常量保留给启动期量具与 sceneset 对账，顺序与 `entries()` 一致。
 */

require_once __DIR__ . '/Psr4Table.php';

/** @return list<string> */
function route_manifest_order(array $scanned, array $existing): array
{
    $scan = \array_values(\array_unique($scanned));
    \sort($scan);

    $out = [];
    foreach ($existing as $class) {
        if (\in_array($class, $scan, true) && !\in_array($class, $out, true)) {
            $out[] = $class;
        }
    }
    foreach ($scan as $class) {
        if (!\in_array($class, $out, true)) {
            $out[] = $class;
        }
    }

    return $out;
}

/**
 * 解析一个页面文件：有静态 `route(): NavItem` 声明 ⇒ 返回类名，否则 null。
 */
function route_manifest_parse(string $src): ?string
{
    // 返回类型容忍 FQCN 写法（`\Drift\Routing\NavItem` / `Drift\Routing\NavItem` / `NavItem`）。
    if (\preg_match('/public\s+static\s+function\s+route\s*\(\s*\)\s*:\s*([A-Za-z_\\\\]+)\b/', $src, $ret) !== 1
        || !\str_ends_with($ret[1], 'NavItem')) {
        return null;
    }
    if (\preg_match('/(?:\b(?:final|readonly|abstract)\s+)*class\s+([A-Za-z_]\w*)/', $src, $m) !== 1) {
        return null;
    }

    return $m[1];
}

/** @return list<string> */
function route_manifest_scan(string $dir, string $expectedNamespace): array
{
    $out = [];
    foreach (\glob($dir . '/*.php') ?: [] as $file) {
        $src = (string) \file_get_contents($file);
        if (\preg_match('/namespace\s+([^;]+)\s*;/', $src, $ns) !== 1) {
            continue;
        }
        if (\trim($ns[1]) !== $expectedNamespace) {
            continue;
        }
        $class = route_manifest_parse($src);
        if ($class !== null) {
            $out[] = $class;
        }
    }

    return $out;
}

/** @return list<string> */
function route_manifest_existing(string $path): array
{
    if (!\is_file($path)) {
        return [];
    }
    \preg_match_all('/Pages\\\\([A-Z]\w*)::class/', (string) \file_get_contents($path), $m);

    return $m[1];
}

/**
 * 从 composer 的 psr-4 表按应用 src 目录反查命名空间。
 *
 * @param array<string, list<string>|string> $psr4
 */
function route_manifest_namespace(array $psr4, string $appRoot, string $root): ?string
{
    $needle = \rtrim(\str_replace('\\', '/', $appRoot), '/') . '/src';
    $root = \rtrim(\str_replace('\\', '/', $root), '/');
    foreach ($psr4 as $prefix => $paths) {
        foreach ((array) $paths as $path) {
            $path = \str_replace('\\', '/', $path);
            if (!\str_starts_with($path, '/') && \preg_match('/^[A-Za-z]:\//', $path) !== 1) {
                $path = $root . '/' . $path;
            }
            if (\rtrim($path, '/') === $needle) {
                return \rtrim($prefix, '\\') . '\\';
            }
        }
    }

    return null;
}

/** @param list<string> $classes */
function route_manifest_render(string $namespace, array $classes): string
{
    $body = [
        '<?php',
        'declare(strict_types=1);',
        '',
        'namespace ' . $namespace . 'Routes;',
        '',
        '/**',
        ' * AOT 导航清单，由 `php tools/gen-route-manifest.php <app>` 生成。',
        ' * 新增页先写 `public static function route(): NavItem` 再跑生成器；',
        ' * 手工改会在 `verify` 的 sceneset step 报红。',
        ' *',
        ' * @internal 静态可达入口 + 量具专用',
        ' */',
        'final class RouteManifest',
        '{',
        '    /** @var list<class-string> */',
        '    public const array CLASSES = [',
    ];
    foreach ($classes as $class) {
        $body[] = "        \\{$namespace}Pages\\{$class}::class,";
    }
    $body = \array_merge($body, [
        '    ];',
        '',
        '    /** @return list<\\Drift\\Routing\\NavItem> */',
        '    public static function entries(): array',
        '    {',
        '        return [',
    ]);
    foreach ($classes as $class) {
        $body[] = "            \\{$namespace}Pages\\{$class}::route(),";
    }
    $body[] = '        ];';
    $body[] = '    }';
    $body[] = '}';
    $body[] = '';

    return \implode("\n", $body);
}

function route_manifest_usage(): never
{
    \fwrite(STDERR, "用法：php tools/gen-route-manifest.php <app> [--check] | --selftest\n");
    exit(2);
}

$args = \array_slice($argv, 1);
$selftest = \in_array('--selftest', $args, true);
$check = \in_array('--check', $args, true);
$positional = \array_values(\array_filter(
    $args,
    static fn(string $arg): bool => $arg !== '--check' && $arg !== '--selftest'
));

if ($selftest) {
    $psr4 = [
        'App\\Showcase\\' => ['examples/showcase/src/'],
        'App\\Users\\' => ['examples/users/src/'],
        'Drift\\' => ['src/'],
    ];
    $cases = [
        ['按 composer 映射反查 showcase', route_manifest_namespace($psr4, '/root/examples/showcase', '/root'), 'App\\Showcase\\'],
        ['按 composer 映射反查 users', route_manifest_namespace($psr4, '/root/examples/users', '/root'), 'App\\Users\\'],
        ['未知应用不给假命名空间', route_manifest_namespace($psr4, '/root/examples/ghost', '/root'), null],
        ['保留现有顺序', route_manifest_order(['BPage', 'APage'], ['BPage', 'APage']), ['BPage', 'APage']],
        ['新页按字典序追加', route_manifest_order(['BPage', 'APage', 'CPage'], ['BPage', 'APage']), ['BPage', 'APage', 'CPage']],
        ['删页自动移除', route_manifest_order(['APage'], ['APage', 'BPage']), ['APage']],
        ['重复扫描只留一份', route_manifest_order(['APage', 'APage'], []), ['APage']],
        ['解析静态 route 声明', route_manifest_parse("use Drift\\Routing\\NavItem;\nfinal class AlignPage extends Page { public static function route(): NavItem {} }"), 'AlignPage'],
        ['解析全限定 route 返回类型', route_manifest_parse("readonly final class TextPage { public static function route(): \\Drift\\Routing\\NavItem {} }"), 'TextPage'],
        ['缺 route 声明返回 null', route_manifest_parse("final class PlainPage {}"), null],
    ];
    $failures = 0;
    echo '[gen-route-manifest --selftest] ' . \count($cases) . " 条合成变异\n";
    foreach ($cases as [$name, $got, $want]) {
        $ok = $got === $want;
        echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
        if (!$ok) {
            $failures++;
            \fwrite(STDERR, '    实得 ' . \json_encode($got) . ' / 期望 ' . \json_encode($want) . "\n");
        }
    }
    echo $failures === 0 ? "全部咬合\n" : "{$failures} 条红\n";
    exit($failures === 0 ? 0 : 1);
}

if (\count($positional) !== 1) {
    route_manifest_usage();
}

$root = \dirname(__DIR__);
$appArg = \str_replace('\\', '/', $positional[0]);
$appDir = \str_contains($appArg, '/') ? $appArg : 'examples/' . $appArg;
$appRoot = \realpath($root . '/' . $appDir);
if ($appRoot === false) {
    \fwrite(STDERR, "找不到应用目录：{$appDir}\n");
    exit(2);
}
$psr4 = \Drift\Dev\Psr4Table::prefixes($root);
$namespace = route_manifest_namespace($psr4, $appRoot, $root);
if ($namespace === null) {
    \fwrite(STDERR, "composer.json 没有把 {$appDir}/src 映射到命名空间\n");
    exit(2);
}
$pagesDir = $appRoot . '/src/Pages';
if (!\is_dir($pagesDir)) {
    \fwrite(STDERR, "应用 {$appDir} 没有 src/Pages 目录\n");
    exit(2);
}
$target = $appRoot . '/src/Routes/RouteManifest.php';
$classes = route_manifest_order(route_manifest_scan($pagesDir, $namespace . 'Pages'), route_manifest_existing($target));
$rendered = route_manifest_render($namespace, $classes);

if ($check) {
    $current = \is_file($target) ? (string) \file_get_contents($target) : '';
    if ($current !== $rendered) {
        \fwrite(STDERR, "路由 manifest 过期：运行 php tools/gen-route-manifest.php {$positional[0]}\n");
        exit(1);
    }
    echo "路由 manifest 最新（{$appDir}，" . \count($classes) . " 页）\n";
    exit(0);
}

\file_put_contents($target, $rendered);
echo "路由 manifest 已生成（{$appDir}，" . \count($classes) . " 页）\n";
