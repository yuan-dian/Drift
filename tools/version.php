<?php
declare(strict_types=1);

/**
 * 版本的唯一真相源（Chromium `chrome/VERSION` / Flutter `bin/internal/engine.version` 的形态）。
 *
 * `VERSION` 是框架版本，`DEPS_VERSION` 是配套二进制依赖包的 tag —— 两者分开，
 * 因为换代码版本和换 Skia 包是两件事，混在一个文件里会让 diff 看不出动了哪头。
 *
 * 本文件既可 require（拿到 driftVersion / driftDepsTag / driftVersionCheck），
 * 也可直接跑：
 *   php tools/version.php            # 人读
 *   php tools/version.php --json     # 机器可读
 *   php tools/version.php --check    # 一致性判据，供 bin/drift verify 调用，不一致 exit 1
 */

// 0.x 均为预览（带或不带 -preview.N 后缀都是预览），1.0.0 起为正式版。
// 后缀可选：兼容历史 v0.1.0-preview.1，也允许直接发 v0.1.0。
const DRIFT_VERSION_RE = '/^\d+\.\d+\.\d+(-preview\.\d+)?$/';
const DRIFT_DEPS_TAG_RE = '/^deps-v\d+$/';

require_once __DIR__ . '/Deps/Platforms.php';

function driftVersionRoot(): string
{
    return dirname(__DIR__);
}

function driftVersion(?string $root = null): string
{
    return trim((string) @file_get_contents(($root ?? driftVersionRoot()) . '/VERSION'));
}

function driftDepsTag(?string $root = null): string
{
    return trim((string) @file_get_contents(($root ?? driftVersionRoot()) . '/DEPS_VERSION'));
}

/**
 * Skia 源码 commit。二进制包必须能追到源码，CI 重建时必须是 40 位 hash；
 * `unpinned` 只留给来源不可考的历史包，lock 里的 `provenance` 随之记 `legacy`。
 */
function driftSkiaRevision(?string $root = null): string
{
    return trim((string) @file_get_contents(($root ?? driftVersionRoot()) . '/SKIA_REVISION'));
}

function driftSkiaRevisionValid(string $rev): bool
{
    return $rev === 'unpinned' || preg_match('/^[0-9a-f]{40}$/', $rev) === 1;
}

/**
 * README 里「当前依赖包校验值」那段的 `# <平台 id>` + 哈希成对行。
 *
 * 按名字取而不是按位置：按位置取时新增一个平台会让后面每个哈希都挪一格，
 * 而挪过之后每个哈希仍然"能对上某个平台" —— 顺序错了看不出问题。
 *
 * @return array<string, string>
 */
function driftReadmeHashes(string $readme): array
{
    $pattern = '/```text\r?\n((?:[ \t]*#[ \t]*[a-z0-9-]+[ \t]*\r?\n[0-9a-f]{64}[ \t]*\r?\n)+)```/i';
    if (preg_match($pattern, $readme, $block) !== 1) {
        return [];
    }
    $out = [];
    preg_match_all('/#[ \t]*([a-z0-9-]+)[ \t]*\r?\n([0-9a-f]{64})/i', $block[1], $rows, PREG_SET_ORDER);
    foreach ($rows as $row) {
        $out[strtolower($row[1])] = strtolower($row[2]);
    }

    return $out;
}

/**
 * 用数组形式起进程：Windows 上 exec() 会经 cmd.exe，命令里的 `2>/dev/null`
 * 会被当成路径并吐一堆 "The system cannot find the path specified."。
 * @return list<string>
 */
function driftGitLines(string $root, array $args): array
{
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $p = @proc_open(array_merge(['git'], $args), $spec, $pipes, $root);
    if (!is_resource($p)) {
        return [];
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    if ($code !== 0) {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode("\n", $out)), static fn (string $l): bool => $l !== ''));
}

/**
 * @return array{version:string,tag:string,depsTag:string,skiaRevision:string,git:array{sha:?string,tagsOnHead:list<string>}}
 */
function driftVersionInfo(?string $root = null): array
{
    $root ??= driftVersionRoot();
    $version = driftVersion($root);
    $sha = driftGitLines($root, ['rev-parse', '--short=9', 'HEAD'])[0] ?? null;
    $tags = driftGitLines($root, ['tag', '--points-at', 'HEAD']);

    return [
        'version' => $version,
        'tag' => 'v' . $version,
        'depsTag' => driftDepsTag($root),
        'skiaRevision' => driftSkiaRevision($root),
        'git' => ['sha' => $sha, 'tagsOnHead' => $tags],
    ];
}

/**
 * 版本文件不能只是"写在那儿"：CHANGELOG、git tag、依赖锁文件都从它派生，
 * 任一处漂了都要在 verify 里响，而不是等发版时才发现 tag 和 CHANGELOG 对不上。
 *
 * @return array{ok:bool,errors:list<string>,info:array}
 */
function driftVersionCheck(?string $root = null): array
{
    $root ??= driftVersionRoot();
    $errors = [];
    $info = driftVersionInfo($root);
    $version = $info['version'];
    $depsTag = $info['depsTag'];

    if (!is_file($root . '/VERSION') || preg_match(DRIFT_VERSION_RE, $version) !== 1) {
        $errors[] = "VERSION 缺失或格式不对（应形如 0.1.0 或 0.1.0-preview.1）：{$version}";
    }
    if (!is_file($root . '/DEPS_VERSION') || preg_match(DRIFT_DEPS_TAG_RE, $depsTag) !== 1) {
        $errors[] = "DEPS_VERSION 缺失或格式不对（应形如 deps-v1）：{$depsTag}";
    }

    $skiaRev = driftSkiaRevision($root);
    if (!is_file($root . '/SKIA_REVISION') || !driftSkiaRevisionValid($skiaRev)) {
        $errors[] = "SKIA_REVISION 缺失或格式不对（40 位 commit 或 unpinned）：{$skiaRev}";
    }

    // 第二份真相一旦出现，早晚不同步。Composer 对 library 也建议版本由 VCS 推导。
    $composer = json_decode((string) @file_get_contents($root . '/composer.json'), true);
    if (is_array($composer) && array_key_exists('version', $composer)) {
        $errors[] = 'composer.json 不该写 version：唯一真相源是根目录 VERSION';
    }

    $changelog = (string) @file_get_contents($root . '/CHANGELOG.md');
    if ($version === '' || preg_match('/^##\s+v' . preg_quote($version, '/') . '\b/mu', $changelog) !== 1) {
        $errors[] = "CHANGELOG.md 里没有 `## v{$version}` 这一节 —— 改版本必须同步开一节";
    }

    // 只管框架 tag；deps-vN 是依赖包自己的 tag，也会挂在同一个 commit 上。
    foreach ($info['git']['tagsOnHead'] as $t) {
        if (preg_match('/^v\d/', $t) === 1 && $t !== $info['tag']) {
            $errors[] = "HEAD 上的框架 tag 是 {$t}，但 VERSION 是 {$version}（应为 {$info['tag']}）";
        }
    }

    // 运行时用的是编译期常量，不是运行时读文件（AOT 产物里没有仓库根目录）。
    // 它是派生产物，所以这里只比对，改版本请走 gen-version.php。
    $constSrc = (string) @file_get_contents($root . '/src/Core/Version.php');
    preg_match("/public const string VERSION = '([^']+)'/", $constSrc, $cm);
    preg_match("/public const string DEPS_TAG = '([^']+)'/", $constSrc, $dm);
    if (($cm[1] ?? null) !== $version) {
        $errors[] = 'src/Core/Version.php 的 VERSION 与 VERSION 不一致 —— 跑 php tools/gen-version.php';
    }
    if (($dm[1] ?? null) !== $depsTag) {
        $errors[] = 'src/Core/Version.php 的 DEPS_TAG 与 DEPS_VERSION 不一致 —— 跑 php tools/gen-version.php';
    }

    $lock = json_decode((string) @file_get_contents($root . '/deps.lock.json'), true);
    if (!is_array($lock)) {
        $errors[] = '读不到 deps.lock.json';
    } else {
        if (($lock['driftVersion'] ?? null) !== $version) {
            $errors[] = 'deps.lock.json 的 driftVersion 与 VERSION 不一致 —— 改版本后重跑 pack-deps.php';
        }
        if (($lock['depsTag'] ?? null) !== $depsTag) {
            $errors[] = 'deps.lock.json 的 depsTag 与 DEPS_VERSION 不一致 —— 换包后重跑 pack-deps.php';
        }
        if (($lock['skiaRevision'] ?? null) !== $skiaRev) {
            $errors[] = 'deps.lock.json 的 skiaRevision 与 SKIA_REVISION 不一致 —— 换 Skia 后重跑 pack-deps.php';
        }

        // provenance 是 revision 的函数：40 位 commit ⇒ ci，unpinned ⇒ legacy。
        // 两处各写一遍就是为了能对账；放任分叉等于允许“声明了 commit 却标 legacy”。
        $wantProvenance = $skiaRev === 'unpinned' ? 'legacy' : 'ci';
        $gotProvenance = $lock['provenance'] ?? null;
        if ($gotProvenance !== $wantProvenance) {
            $errors[] = "deps.lock.json 的 provenance 应为 {$wantProvenance}，实际是 "
                . (is_string($gotProvenance) && $gotProvenance !== '' ? $gotProvenance : '(缺失)')
                . ' —— 与 SKIA_REVISION 一起重跑 pack-deps.php';
        }

        // README 里那份校验值是给人的，pack-deps 不会自动同步它：换包忘改就会让
        // 使用者校验失败，而上面所有版本判据都还是绿的。
        // deps-v2 起按「# <平台 id> + 哈希」成对解析，不按位置：按位置取时新增一个
        // 平台会让后面每个哈希都挪一格，而挪过之后仍然"每个都能对上某个平台"。
        $readme = (string) @file_get_contents($root . '/README.md');
        // README 的「当前值」表是给人看的第二份版本锚点；原来只核哈希块，
        // 于是 deps-v3 已发布而表里还写 deps-v2 时 version --check 照样绿。
        // VERSION 行同口径：表里还写旧版本时，行内读者看到的就是错的「当前值」。
        if (preg_match('/^\|\s*\[`VERSION`\]\(VERSION\)\s*\|[^\r\n]*\|\s*`([^`]+)`\s*\|/m', $readme, $vm) !== 1) {
            $errors[] = 'README.md 版本表缺 VERSION 当前值行 —— 改版本后同步这一行';
        } elseif ($vm[1] !== $version) {
            $errors[] = 'README.md 版本表的 VERSION 是 ' . $vm[1] . '，应为 ' . $version . ' —— 改版本后同步这一行';
        }
        if (preg_match('/^\|\s*\[`DEPS_VERSION`\]\(DEPS_VERSION\)\s*\|[^\r\n]*\|\s*`([^`]+)`\s*\|/m', $readme, $rm) !== 1) {
            $errors[] = 'README.md 版本表缺 DEPS_VERSION 当前值行 —— 换 tag 后同步这一行';
        } elseif ($rm[1] !== $depsTag) {
            $errors[] = 'README.md 版本表的 DEPS_VERSION 是 ' . $rm[1] . '，应为 ' . $depsTag . ' —— 换 tag 后同步这一行';
        }

        if (\Drift\Dev\Deps\Platforms::multiPlatformTag($depsTag)) {
            if (($lock['schema'] ?? null) !== 2 || !is_array($lock['platforms'] ?? null)) {
                $errors[] = 'deps-v2 起 deps.lock.json 必须有 schema=2 与 platforms 表 —— 缺一个平台项就会静默漏发资产';
            } else {
                $readmeHashes = driftReadmeHashes($readme);
                foreach (\Drift\Dev\Deps\Platforms::releasedAt($depsTag) as $p) {
                    $entry = $lock['platforms'][$p['id']] ?? null;
                    if (!is_array($entry)) {
                        $errors[] = "deps.lock.json 缺平台 {$p['id']} —— 不能只打包一个平台就发 {$depsTag}";
                        continue;
                    }
                    if (($entry['asset'] ?? null) !== $p['asset']) {
                        $errors[] = "deps.lock.json 的 {$p['id']} 资产名应为 {$p['asset']}";
                    }
                    $sha = (string) ($entry['sha256'] ?? '');
                    if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
                        $errors[] = "deps.lock.json 的 {$p['id']} 缺合法 SHA256";
                        continue;
                    }
                    $listed = $readmeHashes[$p['id']] ?? null;
                    if ($listed === null) {
                        $errors[] = "README.md 的哈希块缺 {$p['id']} —— 跑 php tools/sync-lock-anchors.php 按锁重写这一段";
                    } elseif (!hash_equals($sha, $listed)) {
                        $errors[] = "README.md 的 {$p['id']} 哈希与 deps.lock.json 不一致 —— 换包后跑 sync-lock-anchors.php";
                    }
                }
                // 锁里出现该 tag 还不该有的平台，说明有人在 tag 到位前打了它的包。
                // 这种锁一旦提交，消费侧会按它去下一个根本不存在的资产。
                $known = array_map(static fn (array $p): string => $p['id'], \Drift\Dev\Deps\Platforms::releasedAt($depsTag));
                foreach (array_keys($lock['platforms']) as $id) {
                    if (in_array((string) $id, $known, true)) {
                        continue;
                    }
                    $meta = \Drift\Dev\Deps\Platforms::all()[(string) $id] ?? null;
                    $errors[] = $meta === null
                        ? "deps.lock.json 有未知平台 {$id} —— 平台表里没有它，资产名无从校验"
                        : "deps.lock.json 有平台 {$id}，但它自 {$meta['sinceTag']} 起才随包发布（当前 {$depsTag}）—— 这份锁不该提交";
                }
                foreach (array_keys($readmeHashes) as $id) {
                    if (!in_array((string) $id, $known, true)) {
                        $errors[] = "README.md 的哈希块有 {$id}，但 {$depsTag} 不含该平台 —— 跑 sync-lock-anchors.php 按锁重写";
                    }
                }
                // 顶层镜像只照顾旧消费点；它与 win-x64 平台项分叉时，两个读者会看到不同真相。
                $win = $lock['platforms'][\Drift\Dev\Deps\Platforms::WIN] ?? null;
                if (is_array($win) && ($lock['sha256'] ?? null) !== ($win['sha256'] ?? null)) {
                    $errors[] = 'deps.lock.json 顶层 sha256 与 platforms.win-x64 不一致 —— pack-deps 必须同时写两处';
                }
            }
        } else {
            preg_match_all('/\b[0-9a-f]{64}\b/i', $readme, $rm);
            $hashes = array_map('strtolower', $rm[0]);
            if ($hashes === []) {
                $errors[] = 'README.md 里找不到 SHA256 —— 换包后要同步「当前包的校验值」';
            } else {
                foreach ($hashes as $h) {
                    if (!hash_equals((string) ($lock['sha256'] ?? ''), $h)) {
                        $errors[] = "README.md 的 SHA256（{$h}）与 deps.lock.json 不一致 —— 换包后同步 README";
                        break;
                    }
                }
            }
        }
    }

    return ['ok' => $errors === [], 'errors' => $errors, 'info' => $info];
}

// ── CLI ──
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = array_slice($argv, 1);
    $unknown = array_filter($args, static fn (string $a): bool => !in_array($a, ['--json', '--check'], true));
    if ($unknown !== []) {
        fwrite(STDERR, '未知参数：' . implode(' ', $unknown) . "\n");
        exit(1);
    }

    if (in_array('--check', $args, true)) {
        $result = driftVersionCheck();
        foreach ($result['errors'] as $e) {
            fwrite(STDERR, "✗ {$e}\n");
        }
        if (!$result['ok']) {
            exit(1);
        }
        printf("✓ 版本一致：%s · %s · tag v%s\n", $result['info']['version'], $result['info']['depsTag'], $result['info']['version']);
        exit(0);
    }

    $info = driftVersionInfo();
    if (in_array('--json', $args, true)) {
        echo json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    printf("Drift  : %s\n", $info['version']);
    printf("Tag    : %s\n", $info['tag']);
    printf("依赖包 : %s\n", $info['depsTag']);
    printf("Skia   : %s\n", $info['skiaRevision']);
    printf("Git    : %s\n", $info['git']['sha'] ?? '(无 git)');
    if ($info['git']['tagsOnHead'] !== []) {
        printf("HEAD tag: %s\n", implode(', ', $info['git']['tagsOnHead']));
    }
}
