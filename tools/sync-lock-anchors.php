<?php
declare(strict_types=1);

/**
 * 把 README 里的 SHA256 锚点同步到 deps.lock.json。
 *
 * pack-deps.php 负责生成锁；README 是给人看的第二份校验值。两份不一致时
 * verify 的 version 项会红，所以自动打包后必须同步，别把这一步留给手工。
 *
 * deps-v2 起这一段是「`# <平台 id>` + 哈希」的成对行，本脚本按锁**整段重写**：
 * 按位置替换在新增平台时会静默错位 —— 每个哈希仍然"能对上某个平台"，
 * 顺序错了看不出来。整段重写让"新增一个平台"变成多一行，不需要谁记得改这里。
 *
 * 用法：php tools/sync-lock-anchors.php
 */

use Drift\Dev\Deps\Platforms;

$root = dirname(__DIR__);
$lockFile = $root . '/deps.lock.json';
$readme = $root . '/README.md';

require_once __DIR__ . '/Deps/Platforms.php';

$lock = json_decode((string) @file_get_contents($lockFile), true);
if (!is_array($lock)) {
    fwrite(STDERR, "deps.lock.json 解析失败\n");
    exit(1);
}
if (!is_file($readme)) {
    fwrite(STDERR, "README.md 不存在\n");
    exit(1);
}

$text = (string) file_get_contents($readme);
$depsTag = (string) ($lock['depsTag'] ?? '');

if (Platforms::multiPlatformTag($depsTag)) {
    $lines = '';
    foreach (Platforms::releasedAt($depsTag) as $p) {
        $sha = (string) ($lock['platforms'][$p['id']]['sha256'] ?? '');
        if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            fwrite(STDERR, "deps.lock.json 的 {$p['id']} 没有合法 SHA256\n");
            exit(1);
        }
        $lines .= '# ' . $p['id'] . "\n" . $sha . "\n";
    }
    $updated = preg_replace(
        '/```text\r?\n(?:[ \t]*#[ \t]*[a-z0-9-]+[ \t]*\r?\n[0-9a-f]{64}[ \t]*\r?\n)+```/',
        "```text\n" . $lines . '```',
        $text,
        1,
        $count,
    );
    if (!is_string($updated) || $count !== 1) {
        fwrite(STDERR, "README.md 里找不到「# <平台 id> + 哈希」的 text 代码块（找到 {$count} 处）\n");
        exit(1);
    }
    $ids = array_map(static fn (array $p): string => $p['id'], Platforms::releasedAt($depsTag));
} else {
    // deps-v1 是已发布的不可变单包：形状保持不变，仍按位置替换那一个哈希。
    $sha = (string) ($lock['sha256'] ?? '');
    if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
        fwrite(STDERR, "deps.lock.json 里没有合法 SHA256\n");
        exit(1);
    }
    $i = 0;
    $updated = preg_replace_callback('/\b[0-9a-f]{64}\b/i', static function () use (&$i, $sha): string {
        $i++;

        return $i === 1 ? $sha : '';
    }, $text, -1, $count);
    if (!is_string($updated) || $count !== 1) {
        fwrite(STDERR, "README.md 里应有且只有一个 SHA256 锚点（实际 {$count} 个）\n");
        exit(1);
    }
    $ids = [Platforms::WIN];
}

if ($updated !== $text) {
    file_put_contents($readme, $updated);
    printf("README.md: 同步 %d 个 SHA256（%s）\n", count($ids), implode('、', $ids));
} else {
    printf("README.md: %d 个 SHA256 已一致（%s）\n", count($ids), implode('、', $ids));
}
