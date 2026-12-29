<?php
declare(strict_types=1);

/**
 * 变异自证（机制见证）审计：撤掉机制 ⇒ 对应判据必须变红。
 *
 * 用法：
 *   php tools/mutation-check.php            跑注册表里的 Executable 变异，列出未分类
 *   php tools/mutation-check.php --strict   未分类也判失败（清盲区用）
 *
 * ★ 变异由原地 patch + finally 还原完成：只动 `src/` 下登记锚点，跑前要求这些
 *   文件在工作区干净（有未提交改动会拒绝）。不进 `verify`：会改磁盘，且每条
 *   起一次 phpunit（约 0.4s/条）。
 */

use Drift\Dev\Tests\Verify\MutationWitness;

$root = \dirname(__DIR__);
require $root . '/tools/autoload.php';
require_once $root . '/tests/Verify/MutationWitness.php';

/**
 * 起子进程并捕获输出（数组参数不过 shell；超时杀进程返回 124）。
 *
 * @param list<string> $argv
 * @return array{code: int, out: string}
 */
function mutation_run(array $argv, string $cwd, int $timeoutSec): array
{
    $proc = \proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!\is_resource($proc)) {
        return ['code' => 127, 'out' => ''];
    }
    \fclose($pipes[0]);
    \stream_set_blocking($pipes[1], false);
    \stream_set_blocking($pipes[2], false);
    $out = '';
    $deadline = \microtime(true) + $timeoutSec;
    $exit = 124;
    while (true) {
        $status = \proc_get_status($proc);
        $out .= (string) \stream_get_contents($pipes[1]);
        $out .= (string) \stream_get_contents($pipes[2]);
        if (!$status['running']) {
            $exit = $status['exitcode'];
            break;
        }
        if (\microtime(true) > $deadline) {
            \proc_terminate($proc);
            break;
        }
        \usleep(10000);
    }
    $out .= (string) \stream_get_contents($pipes[1]);
    $out .= (string) \stream_get_contents($pipes[2]);
    \fclose($pipes[1]);
    \fclose($pipes[2]);
    \proc_close($proc);

    return ['code' => $exit, 'out' => $out];
}

$strict = \in_array('--strict', $argv, true);
$registry = MutationWitness::load($root . '/tests/Mutation/registry.php');

$targets = [];
foreach ($registry['entries'] ?? [] as $entry) {
    foreach ((array) ($entry['edits'] ?? []) as $edit) {
        if (\is_array($edit) && \is_string($edit['file'] ?? null)) {
            $targets[$edit['file']] = true;
        }
    }
}
$targets = \array_keys($targets);
if ($targets !== []) {
    $git = mutation_run(['git', 'status', '--porcelain', '--', ...$targets], $root, 10);
    if ($git['code'] !== 0) {
        \fwrite(\STDERR, "git status 失败，无法确认变异目标文件是否干净：\n" . $git['out'] . "\n");
        exit(2);
    }
    if (\trim($git['out']) !== '') {
        \fwrite(\STDERR, "变异目标文件有未提交改动 —— 先提交 / stash 再跑：\n" . $git['out'] . "\n");
        exit(2);
    }
}

$testFiles = [];
foreach ((array) ($registry['files'] ?? []) as $rel) {
    if (!\is_string($rel)) {
        continue;
    }
    foreach (MutationWitness::methodsIn($root, $rel) as $id) {
        $testFiles[$id] = $rel;
    }
}

$executor = static function (string $id) use ($root, $testFiles): int {
    $rel = $testFiles[$id] ?? null;
    if ($rel === null) {
        throw new \RuntimeException('找不到测试文件：' . $id);
    }
    $method = \explode('::', $id, 2)[1] ?? '';
    $argv = [
        \PHP_BINARY,
        $root . '/vendor/bin/phpunit',
        '--no-coverage',
        '--filter',
        '/::' . $method . '$/',
        $root . '/' . $rel,
    ];

    return mutation_run($argv, $root, 60)['code'];
};

$report = MutationWitness::audit($root, $registry, $executor);
$counts = $report['counts'];

echo "== 变异自证（机制见证）==\n";
foreach ($report['rows'] as $row) {
    $id = $row['test'];
    if ($row['state'] === 'diagnostic') {
        echo '  --   diagnostic   ' . $id . ' —— ' . $row['detail'] . "\n";
        continue;
    }
    if ($row['state'] === 'killed') {
        echo '  ok   killed       ' . $id . '（exit=' . $row['exit'] . "）\n";
        continue;
    }
    if ($row['state'] === 'survived') {
        echo '  FAIL survived     ' . $id . "（exit=0 —— 撤掉机制后判据仍绿）\n";
        continue;
    }
    echo '  FAIL error        ' . $id . ' —— ' . ($row['detail'] ?? '') . "\n";
}
foreach ($report['stale'] as $id) {
    echo '  FAIL stale        ' . $id . "（不在受检文件的测试方法里）\n";
}
foreach ($report['errors'] as $error) {
    echo '  FAIL registry     ' . $error . "\n";
}

if ($report['unclassified'] !== []) {
    echo '未分类（受检文件内未登记）：' . \count($report['unclassified']) . " 条\n";
    foreach ($report['unclassified'] as $id) {
        echo '  - ' . $id . "\n";
    }
}

$base = MutationWitness::coverageBase($root);
$ratio = $base['methods'] > 0 ? $counts['executable'] / $base['methods'] * 100.0 : 0.0;
\printf(
    "覆盖率（诚实口径）：Executable %d / 全量 %d 方法（%d 测试文件）= %.2f%%；Diagnostic %d；未分类 %d\n",
    $counts['executable'],
    $base['methods'],
    $base['files'],
    $ratio,
    $counts['diagnostic'],
    $counts['unclassified'],
);

$ok = $report['ok'] && (!$strict || $report['unclassified'] === []);
if ($strict && $report['unclassified'] !== []) {
    echo "strict：仍有未分类判据（见上清单）\n";
}
exit($ok ? 0 : 1);
