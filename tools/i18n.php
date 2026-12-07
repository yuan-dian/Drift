<?php
declare(strict_types=1);

/**
 * 框架内置文案与随包表的**键集合 + 占位符对账**（判据本体在 `Build\I18nKeys`）。
 *
 * 用法：php tools/i18n.php（exit 0 过 / 1 红）。
 * ★ 合成用例在 `tests/Unit/Build/I18nKeysTest.php`（unit 档，天天跑）；
 *   脚本不带 `--selftest` —— 判据有没有牙由缺陷题库统一回答。
 */

use Drift\Dev\Build\I18nKeys;
use Drift\Text\BuiltinMessages;

require __DIR__ . '/autoload.php';

$root = \dirname(__DIR__);
$sources = [];

$files = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS),
);
foreach ($files as $file) {
    if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
        continue;
    }
    $path = \str_replace('\\', '/', \substr($file->getPathname(), \strlen($root) + 1));
    $sources[$path] = (string) \file_get_contents($file->getPathname());
}
\ksort($sources);

$scan = I18nKeys::scan($sources);
$tags = BuiltinMessages::tags();

echo '[i18n] 源码 ' . \count($scan['literal']) . ' 条字面量键 / '
    . \count($scan['family']) . ' 族动态键；随包表 ' . \implode('、', $tags) . "\n";

$errors = [];
foreach ($tags as $tag) {
    $entries = BuiltinMessages::entries($tag);
    $diff = I18nKeys::diff($scan['literal'], $scan['family'], $scan['default'], $entries);
    foreach ($diff as $line) {
        $errors[] = "[{$tag}] {$line}";
    }
    echo "[i18n] {$tag} 表 " . \count($entries) . " 条\n";
}

if ($errors === []) {
    echo "[i18n] ✓ 键 / 占位符 / 家族连续 都对得上\n";
    exit(0);
}

foreach ($errors as $e) {
    \fwrite(STDERR, "  - {$e}\n");
}
echo '[i18n] ✗ ' . \count($errors) . " 条红\n";
exit(1);
