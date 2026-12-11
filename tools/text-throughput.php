#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 文本排版吞吐尺：100 / 1000 / 3000 字符各排一次要多少钱（强制 cache miss）。
 *
 * 用法：php tools/text-throughput.php [--reps=5] [--check] [--json]
 *
 * `--check` 判两条：每字符不超过数量级上限、3000/1000 的成本比接近线性。
 */

require __DIR__ . '/autoload.php';

use Drift\Dev\Bench\TextThroughput;

$reps = 5;
$check = false;
$json = false;
foreach (\array_slice($argv, 1) as $arg) {
    if ($arg === '--check') {
        $check = true;
        continue;
    }
    if ($arg === '--json') {
        $json = true;
        continue;
    }
    if (\str_starts_with($arg, '--reps=')) {
        $reps = \max(1, (int) \substr($arg, 7));
        continue;
    }
    \fwrite(\STDERR, "未知参数：{$arg}\n");
    exit(2);
}

$rows = TextThroughput::measure($reps);
$failures = $check ? TextThroughput::check($rows) : [];

if ($json) {
    echo \json_encode(['rows' => $rows, 'failures' => $failures], \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT), "\n";
    exit($failures === [] ? 0 : 1);
}

echo "文本排版吞吐（每次不同文本 ⇒ 必然 cache miss）\n";
echo \str_repeat('-', 52), "\n";
foreach ($rows as $row) {
    \printf("%6d 字符  %8.3fms  %6.2fus/字符\n", $row['length'], $row['ms'], $row['perCharUs']);
}

if (!$check) {
    exit(0);
}

if ($failures === []) {
    echo "\n--- 过 ---\n";
    exit(0);
}

foreach ($failures as $failure) {
    \fwrite(\STDERR, $failure . "\n");
}

echo "\n--- 红 ", \count($failures), " ---\n";
exit(1);
