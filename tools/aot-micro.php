#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * AOT 微基准阶梯 —— 量（默认）或与 AOT 捕获**逐级相除**。
 *
 * ★ 它回答的问题只有一个：AOT 的减速落在**哪一层**（属性读 / 对象分配 /
 *   虚调用 / 闭包）。`DEBT` §34/§35 只量出"慢 1.73× / 2.24×"，归因停在
 *   "大概是 `php::Var` 装箱"（假说，未验证）—— 阶梯把每一级只比上一级多
 *   一种操作，慢落在哪一级就说明是哪一种贵。
 *
 * ★ 退出码三态，与 `aot-equivalence.php` 同口径：
 *   `0` 量成了（自证全过 / 两侧可比）· `1` 自证红（这次数不可信）·
 *   `2` 没量成（缺捕获、解不出、级集合或 n 对不上）
 *   —— `2` 不冒充 `0`：本仓反复栽在「跳过」被读成「通过」上。
 *
 * ★ 构建不进这条命令：AOT 侧要 MSVC，另起一条
 *   `bash probes/aot_micro/build.sh && ./aot_micro_probe.exe > aot.txt`。
 *   本工具只跑解释器侧 + 读捕获。
 *
 * ★ 机器忙的时候自证会红（M④ 抖动）—— 那是它该做的事：读数不可信就不往下比。
 *   换 `--reps=5` 或等机器空了重跑，别去调阈值。
 *
 * 用法：
 *   php tools/aot-micro.php                          # 量解释器侧（> interp.txt 留档）
 *   php tools/aot-micro.php --aot=aot.txt            # 与 AOT 捕获逐级相除
 *   php tools/aot-micro.php --aot=a.txt,b.txt        # 同侧多次运行 ⇒ 每级取 min
 *
 * ★ 解析与相除的口径由 `tests/Unit/Bench/AotMicroCompareTest.php` 守（进 unit 档），
 *   这里不再配一份 `--selftest` —— 同一件事两个入口，迟早只跑其中一个。
 *
 * @internal 量具专用
 */

require __DIR__ . '/autoload.php';

use Drift\Dev\Bench\AotMicro;
use Drift\Dev\Bench\AotMicroCompare;

$base = 200000;
$reps = 3;
$aotFiles = [];

foreach (\array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        \fwrite(STDOUT, "用法: php tools/aot-micro.php [--base=N] [--reps=N] [--aot=a.txt,b.txt]\n");
        exit(0);
    } elseif (\str_starts_with($arg, '--base=')) {
        $base = \max(1, (int) \substr($arg, 7));
    } elseif (\str_starts_with($arg, '--reps=')) {
        $reps = \max(1, (int) \substr($arg, 7));
    } elseif (\str_starts_with($arg, '--aot=')) {
        $aotFiles = \array_values(\array_filter(\explode(',', \substr($arg, 6))));
    } else {
        \fwrite(STDERR, "未知参数：{$arg}\n");
        exit(2);
    }
}

/** @return array<string, int> 级名 ⇒ n（`levels()` 是这份事实的唯一来源） */
function expectedNs(int $base): array
{
    $out = [];
    foreach (AotMicro::levels($base) as $label => $level) {
        $out[$label] = (int) $level[1];
    }

    return $out;
}

$rows = AotMicro::run($base, $reps);
$checks = AotMicro::check($rows);
$fail = AotMicro::failCount($checks);

if ($aotFiles === []) {
    AotMicro::report($rows, $checks, '解释器侧（opcache_cli=' . (\ini_get('opcache.enable_cli') ? 'On' : 'Off') . '）', $base);
    exit($fail > 0 ? 1 : 0);
}

// ── 相除：解释器侧现跑，AOT 侧读捕获 ───────────────────────────────
// ★ 解释器侧自证红就不往下比 —— 拿不可信的读数当分母，比值只会更难解释。
if ($fail > 0) {
    AotMicro::report($rows, $checks, '解释器侧', $base);
    \fwrite(STDERR, "\n解释器侧自证有 {$fail} 条红，不拿它做分母\n");
    exit(1);
}

$sides = [];
foreach ($aotFiles as $file) {
    $text = @\file_get_contents($file);
    if ($text === false) {
        \fwrite(STDERR, "读不到捕获：{$file}\n");
        exit(2);
    }
    $side = AotMicroCompare::parse($text);
    if ($side['rows'] === []) {
        \fwrite(STDERR, "这个文件里没解析出任何一级（不是 aot-micro 的输出？）：{$file}\n");
        exit(2);
    }
    $sides[] = $side;
}

$merged = AotMicroCompare::merge($sides);
if ($merged['problems'] !== []) {
    \fwrite(STDERR, "AOT 侧捕获自相矛盾：\n  - " . \implode("\n  - ", $merged['problems']) . "\n");
    exit(2);
}

$interp = [];
foreach ($rows as $r) {
    $interp[(string) $r['label']] = ['n' => (int) $r['n'], 'nsPerOp' => (float) $r['nsPerOp']];
}

$result = AotMicroCompare::compare($interp, $merged['rows'], expectedNs($base));

echo "=== 阶梯逐级相除：AOT ÷ 解释器 ===\n";
echo 'php=' . \PHP_VERSION . '  base=' . $base
    . '  AOT 捕获 base=' . (string) ($sides[0]['base'] ?? '?')
    . '  级数 ' . \count($result['rows']) . "\n";
echo "比值 <1 = AOT 更快；>1 = AOT 更慢\n\n";

\printf("%-20s %12s %12s %10s  %s\n", 'level', 'interp ns/op', 'aot ns/op', 'ratio', '判定');
echo \str_repeat('-', 78) . "\n";
$faster = 0;
$slower = 0;
foreach ($result['rows'] as $r) {
    \printf("%-20s %12.2f %12.2f %10.2f  %s\n", $r['label'], $r['interpNs'], $r['aotNs'], $r['ratio'], $r['verdict']);
    if ($r['ratio'] > 1.1) {
        $slower++;
    } elseif ($r['ratio'] > 0.0 && $r['ratio'] < 0.9) {
        $faster++;
    }
}
echo "\n更快 {$faster} 级 / 更慢 {$slower} 级 / 其余持平\n";

if (!$result['ok']) {
    echo "\n  FAIL 两侧不可比：\n  - " . \implode("\n  - ", $result['problems']) . "\n";
    exit(2);
}

echo '  ok   两侧级集合与 n 一致（' . \count($result['rows']) . " 级）\n";
exit(0);

