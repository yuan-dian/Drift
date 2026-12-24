<?php
declare(strict_types=1);

/**
 * 生成式 API 参考：从源码 `@api` 标注与 docblock 生成 `docs/reference/api/*.md`。
 *
 * 用法：
 *   php tools/api-doc.php             打印清单（不写盘）
 *   php tools/api-doc.php --write     写入/刷新生成页（多余页删除）
 *   php tools/api-doc.php --check     与磁盘比对，缺文件/过期/多余即退出 1
 *
 * 成员集合与签名取自 `ApiSurface::scan()`（与 `php tools/lint.php --api` 同源），
 * 只生成 `ApiReference::CORE_CLASSES` 里的核心类；扩类改那个列表即可。
 */

use Drift\Dev\Lint\ApiReference;

require __DIR__ . '/autoload.php';

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$write = false;
$check = false;
foreach ($args as $arg) {
    if ($arg === '--write') {
        $write = true;
    } elseif ($arg === '--check') {
        $check = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "用法：php tools/api-doc.php [--write|--check]\n");
        exit(0);
    } else {
        fwrite(STDERR, "未知参数：{$arg}\n");
        exit(2);
    }
}

if ($write && $check) {
    fwrite(STDERR, "--write 与 --check 不能同时给\n");
    exit(2);
}

try {
    if ($write) {
        $count = ApiReference::write($root);
        echo "已写 {$count} 篇 API 参考 → docs/reference/api/\n";
        exit(0);
    }
    if ($check) {
        $problems = ApiReference::check($root);
        if ($problems !== []) {
            foreach ($problems as $problem) {
                fwrite(STDERR, '  FAIL  ' . $problem . "\n");
            }
            exit(1);
        }
        echo '  ok    api-doc：' . count(ApiReference::CORE_CLASSES) . " 篇 API 参考与源码一致\n";
        exit(0);
    }
    $generated = ApiReference::generate($root);
    foreach ($generated as $rel => $content) {
        printf("%-48s %5d 行\n", $rel, substr_count($content, "\n"));
    }
} catch (RuntimeException $e) {
    fwrite(STDERR, 'api-doc：' . $e->getMessage() . "\n");
    exit(1);
}
