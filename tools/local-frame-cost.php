#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * 局部更新帧成本量具：全量帧 / 损伤区局部帧 / 层缓存动画帧 / 滚动帧对照。
 *
 * 用法：php tools/local-frame-cost.php [--frames=20] [--rows=10] [--cols=12] [--check] [--json]
 */

require __DIR__ . '/autoload.php';

use Drift\Dev\Bench\LocalFrameCost;

$frames = LocalFrameCost::DEFAULT_FRAMES;
$rows = LocalFrameCost::DEFAULT_ROWS;
$cols = LocalFrameCost::DEFAULT_COLS;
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
    if (\str_starts_with($arg, '--frames=')) {
        $frames = \max(1, (int) \substr($arg, 9));
        continue;
    }
    if (\str_starts_with($arg, '--rows=')) {
        $rows = \max(1, (int) \substr($arg, 7));
        continue;
    }
    if (\str_starts_with($arg, '--cols=')) {
        $cols = \max(1, (int) \substr($arg, 7));
        continue;
    }
    \fwrite(\STDERR, "未知参数：{$arg}\n");
    exit(2);
}

$result = LocalFrameCost::measure($frames, $rows, $cols);

if ($json) {
    \fwrite(\STDOUT, (string) \json_encode($result, \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT) . "\n");
} else {
    \printf(
        "%-12s %11s %9s %9s %8s %9s %6s %6s %6s %6s %5s %5s\n",
        'mode', 'median(us)', 'min(us)', 'max(us)', 'damage%', 'vs-base%', 'runs', 'paint', 'replay', 'layout', 'hits', 'tiles',
    );
    foreach ($result as $name => $row) {
        \printf(
            "%-12s %11.1f %9.1f %9.1f %7.1f%% %8.1f%% %6d %6d %6d %6d %5d %5d\n",
            $name,
            $row['medianUs'],
            $row['minUs'],
            $row['maxUs'],
            $row['damagePct'],
            $row['vsBasePct'],
            $row['paintRuns'],
            $row['paint'],
            $row['replay'],
            $row['layout'],
            $row['hits'],
            $row['tiles'],
        );
    }
}

if ($check) {
    $failed = false;
    $fail = static function (string $msg) use (&$failed): void {
        $failed = true;
        \fwrite(\STDERR, $msg . "\n");
    };
    if ($result['full']['paintRuns'] !== $frames) {
        $fail(\sprintf('full 应每帧都画：paintRuns=%d frames=%d', $result['full']['paintRuns'], $frames));
    }
    if ($result['full']['damagePct'] < 99.9) {
        $fail(\sprintf('full 应整帧损伤：damage=%.1f%%', $result['full']['damagePct']));
    }
    if ($result['damage']['damagePct'] <= 0.0 || $result['damage']['damagePct'] >= 25.0) {
        $fail(\sprintf('damage 应只报小范围损伤：damage=%.1f%%', $result['damage']['damagePct']));
    }
    if ($result['layer']['hits'] <= 0) {
        $fail(\sprintf('layer 应命中层光栅缓存：hits=%d', $result['layer']['hits']));
    }
    if ($result['layer']['paint'] !== 0) {
        $fail(\sprintf('layer 动画帧不应重录边界：paint=%d', $result['layer']['paint']));
    }
    if ($result['layer']['layout'] !== 0) {
        $fail(\sprintf('layer 动画帧不应重排：layout=%d', $result['layer']['layout']));
    }
    if ($result['scroll']['hits'] <= 0) {
        $fail(\sprintf('scroll 应命中内容位图缓存：hits=%d', $result['scroll']['hits']));
    }
    if ($result['scroll']['layout'] !== 0) {
        $fail(\sprintf('scroll 帧不应重排：layout=%d', $result['scroll']['layout']));
    }
    if ($result['scroll']['paintRuns'] !== $frames) {
        $fail(\sprintf('scroll 应每帧都画：paintRuns=%d frames=%d', $result['scroll']['paintRuns'], $frames));
    }
    if ($failed) {
        exit(1);
    }
}

exit(0);
