<?php
declare(strict_types=1);

/**
 * 文档体系自检：链接可达、页面结构、无行号锚点、无旧路径、裁决表完整、导航无孤儿、
 * 以及修过又回潮的口径哨兵。用法：php tools/doccheck.php
 */

const DOC_SECTIONS = ['start', 'guides', 'concepts', 'reference', 'decisions', 'contributing'];

/** 开发者分区不写过程史："YYYY-MM-DD 更新/起" 一类叙述归 CHANGELOG。实测日期不算。 */
const DEV_SECTIONS = ['start', 'guides', 'contributing'];

const OLD_DOC_PATHS = [
    'docs/00-README.md', 'docs/architecture/', 'docs/arch-v2/', 'docs/_archive/',
    'docs/tutorial.md', 'docs/typephp-issues/', 'DESIGN.md', 'AOT-CONSTRAINTS.md',
    'DEV-MODE-', 'CUSTOM-WIDGET-GUIDE-', 'RELEASE-DEPS.md', 'DEBT-', 'PLAN-',
    'REVIEW-', 'DESIGN-', 'ANALYSIS-', 'EVAL-', 'SUMMARY-UI-DATA', 'GAP-ANALYSIS',
    'ARCH-REVIEW', 'UI-THREAD-MODEL', 'EVENT-LOOP', 'MULTI-WINDOW',
    'S4-DELETE-LIST', 'TEST-STRATEGY', 'COMMENT-STYLE', 'RELEASE-READINESS',
];

/** 语义哨兵：修过又回潮的口径，按文件钉住。 */
const STALE_CLAIMS = [
    'README.md' => [
        'yuan-dian/drift:@dev' => '安装口径不引入开发分支约束（只装已发布版本，不写 @dev）',
        '尚无触控 / 笔、i18n / RTL' => 'i18n 已闭环，边界只写 RTL 未做',
    ],
    'docs/start/quickstart.md' => [
        'yuan-dian/drift:@dev' => '安装口径不引入开发分支约束（只装已发布版本，不写 @dev）',
    ],
    'docs/start/first-5-minutes.md' => [
        'yuan-dian/drift:@dev' => '安装口径不引入开发分支约束（只装已发布版本，不写 @dev）',
    ],
    'docs/decisions/platform.md' => [
        '| P5 | i18n 与 RTL | 不做。' => 'i18n 已落地，P5 不能再写不做',
    ],
    'docs/concepts/model.md' => [
        'bin/<platform>/Bootstrap.php' => 'A263 后组合根是单份 bin/Bootstrap.php + PlatformFactory::create()',
        '它实现 `TextEditingHost`' => 'A252 后 AppShell 经 Shell*Host 窄适配器，不再直接实现片接口',
    ],
];

/** @return list<string> */
function collectDocs(string $dir): array
{
    $found = [];
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path)) {
            $found = array_merge($found, collectDocs($path));
        } elseif (str_ends_with($entry, '.md')) {
            $found[] = $path;
        }
    }
    sort($found);

    return $found;
}

/** @return list<string> */
function linkTargets(string $src): array
{
    preg_match_all('/\[[^\]]*\]\(([^)]+)\)/u', $src, $matches);
    $targets = [];
    foreach ($matches[1] as $raw) {
        $target = trim(explode(' ', trim($raw))[0]);
        if ($target === '' || str_starts_with($target, '#') || preg_match('#^[a-z]+://#i', $target)) {
            continue;
        }
        $targets[] = explode('#', $target)[0];
    }

    return $targets;
}

function normalizeRelative(string $path): string
{
    $parts = [];
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            if ($parts !== [] && end($parts) !== '..') {
                array_pop($parts);
            } else {
                $parts[] = '..';
            }
        } else {
            $parts[] = $segment;
        }
    }

    return implode('/', $parts);
}

/**
 * `src/` 下全部类型名（文件名去扩展名）—— 选型表的哨兵用。
 *
 * @return array<string, true>
 */
function classNames(string $dir): array
{
    $found = [];
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path)) {
            $found += classNames($path);
        } elseif (str_ends_with($entry, '.php')) {
            $found[substr($entry, 0, -4)] = true;
        }
    }

    return $found;
}

/** @return list<string> */
function lineAnchors(string $src): array
{
    $hits = [];
    preg_match_all(
        '#\b((?:src|cpp-src|tools|tests|apps|docs|golden)/[A-Za-z0-9_/.-]+|[A-Za-z0-9_-]+)\.(?:php|cc|h|py|md|yml):\d+(?:-\d+)?\b#',
        $src,
        $m
    );
    foreach ($m[0] as $hit) {
        $hits[] = $hit;
    }
    preg_match_all('/`:[0-9]+`/u', $src, $m2);
    foreach ($m2[0] as $hit) {
        $hits[] = $hit;
    }

    return $hits;
}

$root = dirname(__DIR__);
require_once $root . '/tools/autoload.php';
if (in_array('--selftest', $argv ?? [], true)) {
    \Drift\Dev\Lint\DocSymbols::selftest();
    \Drift\Dev\Lint\PlatformMatrix::selftest();
    fwrite(STDOUT, "doccheck 自测通过：文档符号审计与平台矩阵校验\n");
    exit(0);
}
$docs = $root . '/docs';
$files = collectDocs($docs);
$errors = [];
$linkCount = 0;
$decisionCount = 0;

foreach ($files as $file) {
    $rel = substr($file, strlen($root) + 1);
    $src = (string) file_get_contents($file);
    $lines = explode("\n", $src);

    if (!preg_match('/^# \S/u', $src)) {
        $errors[] = $rel . ': 缺少一级标题';
    }
    $head = implode("\n", array_slice($lines, 0, 5));
    if (!preg_match('/^> \S/mu', $head)) {
        $errors[] = $rel . ': 缺少题记（一级标题后的一段说明）';
    }

    $anchors = lineAnchors($src);
    if ($anchors !== []) {
        $errors[] = $rel . ': 出现行号锚点 ' . implode(', ', $anchors);
    }

    foreach (OLD_DOC_PATHS as $old) {
        if (str_contains($src, $old)) {
            $errors[] = $rel . ': 引用了旧文档路径 ' . $old;
        }
    }

    $relative = substr($rel, strlen('docs/'));
    $first = explode('/', $relative)[0];
    if (str_contains($relative, '/') && !in_array($first, DOC_SECTIONS, true)) {
        $errors[] = $rel . ': 文档不在允许的分区下';
    }
    if (in_array($first, DEV_SECTIONS, true)
        && preg_match('/\b20\d\d-\d\d-\d\d\s*(更新|起|之后|之前)/u', $src, $history)) {
        $errors[] = $rel . ': 开发者分区出现过程史 ' . $history[0];
    }

    foreach (linkTargets($src) as $target) {
        $linkCount++;
        $full = dirname($file) . '/' . $target;
        if (!is_file($full)) {
            $errors[] = $rel . ': 死链 ' . $target;
        }
    }
}

foreach (STALE_CLAIMS as $rel => $claims) {
    $path = $root . '/' . $rel;
    $body = is_file($path) ? (string) file_get_contents($path) : '';
    foreach ($claims as $claim => $why) {
        if (str_contains($body, $claim)) {
            $errors[] = $rel . ': 口径回潮 ' . $claim . '（' . $why . '）';
        }
    }
}

// 文档-API 反向审计：现行文档反引号里的 `Type::member` 必须能在源码找到。
// docs/decisions/ 是历史快照（记录当时的代码状态），不按现状校验。
$symbolRefs = 0;
$symbolIndex = \Drift\Dev\Lint\DocSymbols::index($root);
foreach ($files as $file) {
    $rel = substr($file, strlen($root) + 1);
    if (str_starts_with($rel, 'docs/decisions/')) {
        continue;
    }
    $result = \Drift\Dev\Lint\DocSymbols::check((string) file_get_contents($file), $symbolIndex);
    $symbolRefs += $result['references'];
    foreach ($result['errors'] as $problem) {
        $errors[] = $rel . ':' . $problem;
    }
}

$matrixPath = $docs . '/guides/platform-ports.md';
$matrix = \Drift\Dev\Lint\PlatformMatrix::check(is_file($matrixPath) ? (string) file_get_contents($matrixPath) : '');
foreach ($matrix['errors'] as $problem) {
    $errors[] = 'docs/guides/platform-ports.md: ' . $problem;
}

/**
 * 选型表哨兵：`docs/guides/widgets.md` 的「用」列点名的每个类型都必须真实存在。
 *
 * ★ 为什么要它：那张表是"先知道有它"的唯一入口，而控件改名/删除不会有任何症状 ——
 *   文档继续指着一个不存在的名字，读者只会以为自己写错了。
 * ★ 只查**第二列**（「用」）：第三列「别用它」里混着 `ImageFit::…` 这类非控件符号，
 *   一起查会把正常的说明判成死链。
 * ★ 下限哨兵：表被删空时逐个检查会**全部通过**（零个待查项），所以还要判条数。
 */
const WIDGET_TABLE_MIN = 40;

$guidePath = $docs . '/guides/widgets.md';
if (is_file($guidePath)) {
    $classes = classNames($root . '/src');
    $guide = (string) file_get_contents($guidePath);
    $named = 0;
    foreach (explode("\n", $guide) as $line) {
        if (!str_starts_with($line, '|')) {
            continue;
        }
        $cells = explode('|', $line);
        preg_match_all('/`([A-Z][A-Za-z0-9]*)`/u', $cells[2] ?? '', $found);
        foreach ($found[1] as $name) {
            $named++;
            if (!isset($classes[$name])) {
                $errors[] = 'docs/guides/widgets.md: 选型表点名的 ' . $name . ' 在 src/ 下不存在（改名了？）';
            }
        }
    }
    if ($named < WIDGET_TABLE_MIN) {
        $errors[] = sprintf(
            'docs/guides/widgets.md: 选型表只剩 %d 个类型名（下限 %d）—— 表被删空时逐项检查会全部通过',
            $named,
            WIDGET_TABLE_MIN,
        );
    }
}

$index = $docs . '/README.md';
$linked = [];
foreach (linkTargets((string) file_get_contents($index)) as $target) {
    $full = $docs . '/' . normalizeRelative($target);
    if (is_file($full)) {
        $linked[$full] = true;
    }
}
foreach ($files as $file) {
    if ($file !== $index && !isset($linked[$file])) {
        $errors[] = substr($file, strlen($root) + 1) . ': 导航首页没有链接到这页（孤儿页）';
    }
}

foreach (glob($docs . '/decisions/*.md') ?: [] as $decisionFile) {
    $label = substr($decisionFile, strlen($root) + 1);
    foreach (explode("\n", (string) file_get_contents($decisionFile)) as $line) {
        if (!preg_match('/^\|\s*[ACNPE]\d+\s*\|/u', $line)) {
            continue;
        }
        $decisionCount++;
        $cells = explode('|', $line);
        $expiry = isset($cells[4]) ? trim($cells[4]) : '';
        if ($expiry === '' || $expiry === '-') {
            $errors[] = $label . ': 裁决缺少失效条件 ' . trim($cells[1] ?? '');
        }
        if (preg_match('/^\|\s*A162\s*\|/u', $line) === 1 && !str_contains($line, 'ofCtx')) {
            $errors[] = $label . ': A162 必须写清 of / ofCtx 的 arity 分工';
        }
    }
}

foreach (\Drift\DevTools\Cli\Doc::problems((string) file_get_contents($docs . '/reference/cli.md')) as $problem) {
    $errors[] = 'docs/reference/cli.md: ' . $problem;
}

fwrite(STDOUT, sprintf("文档检查：%d 篇 / %d 条链接 / %d 条裁决\n", count($files), $linkCount, $decisionCount));
fwrite(STDOUT, sprintf("文档符号引用：%d 条（现行文档）；平台矩阵：%d 行 × 3 平台\n", $symbolRefs, $matrix['rows']));
if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, '  ERROR ' . $error . "\n");
    }
    fwrite(STDERR, sprintf("文档检查失败：%d 个问题\n", count($errors)));
    exit(1);
}
fwrite(STDOUT, "文档检查通过：链接、结构、裁决表、导航、口径哨兵、符号引用与平台矩阵均完整\n");
