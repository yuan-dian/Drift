<?php
declare(strict_types=1);

namespace Drift\Dev\Lint;

/**
 * 生成式 API 参考：把核心类的 `@api` 成员与 docblock 渲染成 `docs/reference/api/*.md`。
 *
 * ★ 与 `php tools/lint.php --api` 同源：成员集合 / 签名一律取自 `ApiSurface::scan()`，
 *   本类只负责补 docblock 正文、参数 / 返回 / 异常说明与稳定排序 —— 不另造一份
 *   "哪些算公开" 的判据（两份判据必然漂移）。
 * ★ 输出不含行号：行号随代码改动即漂，定位靠类名 / 方法名。
 * ★ 默认只生成 `CORE_CLASSES` 里的核心类；扩展时把类名加进列表即可。
 */
final class ApiReference
{
    /** 核心类（顺序即索引顺序） */
    public const array CORE_CLASSES = [
        'Widget',
        'State',
        'BuildContext',
        'Application',
        'ThemeData',
        'Table',
        'TextField',
        'LazyColumn',
        'Text',
        'Canvas',
        'Router',
        'Route',
        'NamedRoute',
        'RouteTable',
        'NavItem',
        'PageHost',
    ];

    /** @return array<string, string> 相对路径 => Markdown 内容（按路径排序） */
    public static function generate(string $root, ?array $classes = null): array
    {
        $classes ??= self::CORE_CLASSES;
        $scan = ApiSurface::scan($root);
        $byOwner = [];
        foreach ($scan['api'] as $entry) {
            $symbol = (string) $entry['symbol'];
            $owner = str_contains($symbol, '::') ? explode('::', $symbol, 2)[0] : $symbol;
            $byOwner[$owner][] = $entry;
        }

        $parsed = [];
        $parseFileAt = static function (string $file) use ($root, &$parsed): array {
            if (!isset($parsed[$file])) {
                $src = (string) file_get_contents($root . '/' . $file);
                $namespace = preg_match('/^namespace\s+([^;]+);/m', $src, $m) === 1 ? trim($m[1]) : '';
                [$docs, $meta, $lines, $traits] = self::parseFile($src);
                $parsed[$file] = [
                    'docs' => $docs, 'meta' => $meta, 'lines' => $lines,
                    'traits' => $traits, 'namespace' => $namespace,
                ];
            }

            return $parsed[$file];
        };

        $collect = static function (string $owner, string $via, array &$seen) use (
            &$collect, $byOwner, $parseFileAt,
        ): array {
            if (isset($seen[$owner])) {
                return [];
            }
            $seen[$owner] = true;
            if (!isset($byOwner[$owner])) {
                return [];
            }
            $file = (string) $byOwner[$owner][0]['file'];
            $parsed = $parseFileAt($file);
            $out = [];
            foreach ($byOwner[$owner] as $entry) {
                if ($via !== '') {
                    $entry['via'] = $via;
                }
                $out[] = $entry;
            }
            foreach ($parsed['traits'][$owner] ?? [] as $trait) {
                $out = array_merge($out, $collect($trait, $trait, $seen));
            }

            return $out;
        };

        $out = [];
        foreach ($classes as $class) {
            if (!isset($byOwner[$class])) {
                throw new \RuntimeException("ApiReference：{$class} 没有任何 @api 条目（类改名了？）");
            }
            $file = (string) $byOwner[$class][0]['file'];
            $classParsed = $parseFileAt($file);
            $seen = [];
            $entries = $collect($class, '', $seen);

            $docs = [];
            $lines = [];
            foreach ($seen as $owner => $_) {
                if (!isset($byOwner[$owner])) {
                    continue;
                }
                $ownerParsed = $parseFileAt((string) $byOwner[$owner][0]['file']);
                $docs += $ownerParsed['docs'];
                $lines += $ownerParsed['lines'];
            }

            $out['docs/reference/api/' . $class . '.md'] = self::renderClass(
                $class,
                $file,
                $entries,
                $docs,
                $lines,
                $classParsed['meta'][$class] ?? ['kind' => 'class', 'line' => 0],
                $classParsed['namespace'],
            );
        }
        ksort($out);

        return $out;
    }

    /** @return list<string> 缺文件 / 内容过期 / 多余文件的说明（空 = 一致） */
    public static function check(string $root, ?array $classes = null): array
    {
        $generated = self::generate($root, $classes);
        $problems = [];
        foreach ($generated as $rel => $content) {
            $path = $root . '/' . $rel;
            if (!is_file($path)) {
                $problems[] = $rel . '：缺文件（跑 php tools/api-doc.php --write）';
                continue;
            }
            if ((string) file_get_contents($path) !== $content) {
                $problems[] = $rel . '：内容过期（跑 php tools/api-doc.php --write）';
            }
        }
        $dir = $root . '/docs/reference/api';
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.md') ?: [] as $file) {
                $rel = 'docs/reference/api/' . basename($file);
                if (!isset($generated[$rel])) {
                    $problems[] = $rel . '：不在生成清单里（多余文件）';
                }
            }
        }
        sort($problems);

        return $problems;
    }

    /** @return int 写入的文件数 */
    public static function write(string $root, ?array $classes = null): int
    {
        $generated = self::generate($root, $classes);
        $dir = $root . '/docs/reference/api';
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException('ApiReference：建不出目录 ' . $dir);
        }
        foreach ($generated as $rel => $content) {
            $path = $root . '/' . $rel;
            if (!is_file($path) || (string) file_get_contents($path) !== $content) {
                file_put_contents($path, $content);
            }
        }
        foreach (glob($dir . '/*.md') ?: [] as $file) {
            if (!isset($generated['docs/reference/api/' . basename($file)])) {
                @unlink($file);
            }
        }

        return \count($generated);
    }

    /**
     * 从源码里抽 docblock 与类声明元信息（docblock 与声明紧邻是本仓铁律）。
     *
     * @return array{0: array<string, string>, 1: array<string, array{kind: string, line: int}>, 2: array<string, int>, 3: array<string, list<string>>}
     *   [symbol => 原始 docblock, class => 元信息, symbol => 声明行, class => 使用的 trait]
     */
    private static function parseFile(string $src): array
    {
        $tokens = token_get_all($src);
        $count = \count($tokens);
        $docs = [];
        $meta = [];
        $lines = [];
        $traits = [];
        $pendingDoc = null;
        $pendingClass = null;
        $currentClass = null;
        $classDepth = 0;
        $depth = 0;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!\is_array($token)) {
                if ($token === '{') {
                    $depth++;
                    if ($pendingClass !== null) {
                        $currentClass = $pendingClass;
                        $classDepth = $depth;
                        $pendingClass = null;
                    }
                } elseif ($token === '}') {
                    if ($currentClass !== null && $depth === $classDepth) {
                        $currentClass = null;
                        $classDepth = 0;
                    }
                    $depth--;
                }
                continue;
            }
            [$id, $text, $line] = $token;
            if ($id === T_DOC_COMMENT) {
                if ($currentClass === null || $depth <= $classDepth) {
                    $pendingDoc = $text;
                }
                continue;
            }
            if ($id === T_WHITESPACE || $id === T_COMMENT) {
                continue;
            }
            if ($id === T_ATTRIBUTE) {
                $brackets = 1;
                for ($j = $i + 1; $j < $count && $brackets > 0; $j++) {
                    $t = $tokens[$j];
                    if ($t === '[') {
                        $brackets++;
                    } elseif ($t === ']') {
                        $brackets--;
                    }
                }
                $i = $j - 1;
                continue;
            }
            if (\in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                $prev = self::prevSignificant($tokens, $i);
                if ($prev !== null && \is_array($prev) && $prev[0] === T_DOUBLE_COLON) {
                    continue;   // Foo::class
                }
                $name = self::nextString($tokens, $i + 1);
                if ($name === null) {
                    continue;   // 匿名类
                }
                if ($pendingDoc !== null) {
                    $docs[$name] = $pendingDoc;
                }
                $lines[$name] = $line;
                $meta[$name] = ['kind' => strtolower($text), 'line' => $line];
                $pendingClass = $name;
                $pendingDoc = null;
                continue;
            }
            if ($currentClass === null || $depth !== $classDepth) {
                continue;
            }
            if ($id === T_USE) {
                // 类体内的 `use Trait;`（特征适配块 `{ ... }` 整块跳过）
                $names = [];
                for ($j = $i + 1; $j < $count; $j++) {
                    $t = $tokens[$j];
                    if ($t === ';') {
                        $i = $j;
                        break;
                    }
                    if ($t === '{') {
                        $brackets = 1;
                        for ($k = $j + 1; $k < $count && $brackets > 0; $k++) {
                            if ($tokens[$k] === '{') {
                                $brackets++;
                            } elseif ($tokens[$k] === '}') {
                                $brackets--;
                            }
                        }
                        $i = $k - 1;
                        break;
                    }
                    if (\is_array($t)
                        && \in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $parts = explode('\\', $t[1]);
                        $names[] = end($parts);
                    }
                }
                if ($names !== []) {
                    $traits[$currentClass] = array_values(array_unique([
                        ...($traits[$currentClass] ?? []),
                        ...$names,
                    ]));
                }
                continue;
            }
            if ($id === T_FUNCTION) {
                $name = self::nextString($tokens, $i + 1);
                if ($name !== null) {
                    $symbol = $currentClass . '::' . $name . '()';
                    if ($pendingDoc !== null) {
                        $docs[$symbol] = $pendingDoc;
                    }
                    $lines[$symbol] = $line;
                    $pendingDoc = null;
                }
                continue;
            }
            if ($id === T_CONST) {
                $name = self::constName($tokens, $i + 1);
                if ($name !== null) {
                    $symbol = $currentClass . '::' . $name;
                    if ($pendingDoc !== null) {
                        $docs[$symbol] = $pendingDoc;
                    }
                    $lines[$symbol] = $line;
                    $pendingDoc = null;
                }
                continue;
            }
            if ($id === T_CASE) {
                $name = self::nextString($tokens, $i + 1);
                if ($name !== null) {
                    $symbol = $currentClass . '::' . $name;
                    if ($pendingDoc !== null) {
                        $docs[$symbol] = $pendingDoc;
                    }
                    $lines[$symbol] = $line;
                    $pendingDoc = null;
                }
                continue;
            }
            // 只有带 docblock 的成员才可能进 @api 面 ⇒ 行号只需记这些（接口方法形参也在
            // 类深度出现，不加 pendingDoc 判据会把 `$param` 记成同名的"属性"）。
            if ($id === T_VARIABLE && $pendingDoc !== null) {
                $symbol = $currentClass . '::' . $text;
                $docs[$symbol] = $pendingDoc;
                $lines[$symbol] = $line;
                $pendingDoc = null;
            }
        }

        return [$docs, $meta, $lines, $traits];
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private static function prevSignificant(array $tokens, int $index): array|string|null
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $t = $tokens[$i];
            if (\is_array($t) && ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) {
                continue;
            }

            return $t;
        }

        return null;
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private static function nextString(array $tokens, int $start): ?string
    {
        $count = \count($tokens);
        for ($i = $start; $i < $count; $i++) {
            $t = $tokens[$i];
            if (\is_array($t) && ($t[0] === T_WHITESPACE || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) {
                continue;
            }
            if (\is_array($t) && $t[0] === T_STRING) {
                return $t[1];
            }
            if ($t === '(') {
                return null;   // 闭包：没有方法名
            }

            return null;
        }

        return null;
    }

    /** 常量名：`const float BUDGET_MS = ...` 取 `=` / `;` 前最后一个 T_STRING */
    private static function constName(array $tokens, int $start): ?string
    {
        $count = \count($tokens);
        $name = null;
        for ($i = $start; $i < $count; $i++) {
            $t = $tokens[$i];
            if ($t === '=' || $t === ';') {
                break;
            }
            if (\is_array($t) && $t[0] === T_STRING) {
                $name = $t[1];
            }
        }

        return $name;
    }

    /**
     * @param list<array<string, string|int>> $entries
     * @param array<string, string> $docs
     * @param array<string, int> $lines
     * @param array{kind: string, line: int} $meta
     */
    private static function renderClass(
        string $class,
        string $file,
        array $entries,
        array $docs,
        array $lines,
        array $meta,
        string $namespace,
    ): string {
        $classDoc = self::parseDoc($docs[$class] ?? null);
        $summary = self::summaryOf($classDoc['prose']) ?: '`' . $class . '` 的公开 API 参考。';
        $body = self::bodyAfterSummary($classDoc['prose']);

        $members = array_values(array_filter(
            $entries,
            static fn(array $e): bool => !\in_array($e['kind'], ['class', 'interface', 'trait', 'enum'], true),
        ));
        usort($members, static function (array $a, array $b) use ($lines): int {
            $viaA = (string) ($a['via'] ?? '');
            $viaB = (string) ($b['via'] ?? '');
            if ($viaA !== $viaB) {
                return $viaA === '' ? -1 : ($viaB === '' ? 1 : strcmp($viaA, $viaB));
            }
            $lineA = $lines[(string) $a['symbol']] ?? PHP_INT_MAX;
            $lineB = $lines[(string) $b['symbol']] ?? PHP_INT_MAX;
            return $lineA <=> $lineB ?: strcmp((string) $a['symbol'], (string) $b['symbol']);
        });

        $out = '# ' . $class . "\n\n";
        $out .= '> ' . $summary . "\n\n";
        $out .= '> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；'
            . "公开面口径见 [公开 API 面](../api-surface.md)。\n\n";

        $counts = ['method' => 0, 'property' => 0, 'const' => 0];
        foreach ($members as $m) {
            $kind = (string) $m['kind'];
            if (isset($counts[$kind])) {
                $counts[$kind]++;
            }
        }
        $out .= "| 项 | 值 |\n|---|---|\n";
        $out .= '| 命名空间 | `' . ($namespace !== '' ? $namespace : '(global)') . "` |\n";
        $out .= '| 种类 | ' . $meta['kind'] . " |\n";
        $out .= '| 层 | ' . $entries[0]['layer'] . " |\n";
        $out .= '| 源文件 | `' . $file . "` |\n";
        $out .= '| 公开成员 | ' . \count($members) . "（方法 {$counts['method']} · 属性 {$counts['property']} · 常量 {$counts['const']}） |\n\n";

        if ($body !== '') {
            $out .= $body . "\n\n";
        }

        $sections = [
            'method' => '方法',
            'property' => '属性',
            'const' => '常量',
        ];
        foreach ($sections as $kind => $title) {
            $rows = array_values(array_filter($members, static fn(array $m): bool => $m['kind'] === $kind));
            if ($rows === []) {
                continue;
            }
            $out .= '## ' . $title . '（' . \count($rows) . "）\n\n";
            foreach ($rows as $entry) {
                $out .= self::renderMember($entry, $docs[(string) $entry['symbol']] ?? null);
            }
        }

        return rtrim($out) . "\n";
    }

    /** @param array<string, string|int> $entry */
    private static function renderMember(array $entry, ?string $rawDoc): string
    {
        $symbol = (string) $entry['symbol'];
        $short = str_contains($symbol, '::') ? explode('::', $symbol, 2)[1] : $symbol;
        $doc = self::parseDoc($rawDoc);

        $out = '### `' . $short . "`\n\n";
        $out .= "```php\n" . trim((string) ($entry['signature'] ?? '')) . "\n```\n\n";
        if (isset($entry['via'])) {
            $out .= '*来自 trait `' . $entry['via'] . "`*\n\n";
        }

        if ($doc['prose'] !== '') {
            $out .= trim($doc['prose']) . "\n\n";
        }

        $params = [];
        $returns = null;
        $throws = [];
        $deprecated = null;
        $sees = [];
        foreach ($doc['tags'] as $tag) {
            $name = $tag['tag'];
            $text = trim($tag['text']);
            if ($name === '@param') {
                [$type, $rest] = self::splitTypeAndRest($text);
                if (preg_match('/^(\$\w+)\s*(.*)$/s', $rest, $m) === 1) {
                    $params[] = [$m[1], $type, self::inlineTags($m[2])];
                }
            } elseif ($name === '@return') {
                [$type, $desc] = self::splitTypeAndRest($text);
                $returns = [$type, self::inlineTags($desc)];
            } elseif ($name === '@throws') {
                [$type, $desc] = self::splitTypeAndRest($text);
                $throws[] = [$type, self::inlineTags($desc)];
            } elseif ($name === '@deprecated') {
                $deprecated = self::inlineTags($text);
            } elseif ($name === '@see') {
                $sees[] = self::inlineTags($text);
            }
        }

        if ($deprecated !== null) {
            $out .= '> **已弃用**' . ($deprecated !== '' ? '：' . $deprecated : '') . "\n\n";
        }
        if ($params !== []) {
            $out .= "| 参数 | 类型 | 说明 |\n|---|---|---|\n";
            foreach ($params as [$param, $type, $desc]) {
                $out .= '| `' . $param . '` | `' . self::cell($type) . '` | ' . self::cell($desc) . " |\n";
            }
            $out .= "\n";
        }
        if ($returns !== null) {
            $out .= '**返回** `' . self::cell($returns[0]) . '`'
                . ($returns[1] !== '' ? ' — ' . $returns[1] : '') . "\n\n";
        }
        foreach ($throws as [$type, $desc]) {
            $out .= '**抛出** `' . self::cell($type) . '`' . ($desc !== '' ? ' — ' . $desc : '') . "\n\n";
        }
        if ($sees !== []) {
            $out .= '**另见** ' . implode(' · ', array_map(static fn(string $s): string => '`' . $s . '`', $sees)) . "\n\n";
        }

        return $out;
    }

    /**
     * 解析 docblock：拆成正文与标签（标签续行并回上一条）。
     *
     * @return array{prose: string, tags: list<array{tag: string, text: string}>}
     */
    private static function parseDoc(?string $raw): array
    {
        if ($raw === null) {
            return ['prose' => '', 'tags' => []];
        }
        $text = trim($raw);
        if (str_starts_with($text, '/**')) {
            $text = substr($text, 3);
        }
        if (str_ends_with($text, '*/')) {
            $text = substr($text, 0, -2);
        }
        $prose = [];
        $tags = [];
        $current = null;
        foreach (explode("\n", $text) as $line) {
            $line = rtrim((string) preg_replace('/^\s*\*\s?/', '', $line));
            $trim = trim($line);
            if ($trim === '') {
                if ($current !== null) {
                    $current['text'] .= ' ';
                } else {
                    $prose[] = '';
                }
                continue;
            }
            if (str_starts_with($trim, '@')) {
                if ($current !== null) {
                    $tags[] = $current;
                }
                $parts = preg_split('/\s+/', $trim, 2) ?: [$trim];
                $current = ['tag' => $parts[0], 'text' => $parts[1] ?? ''];
                continue;
            }
            if ($current !== null) {
                $current['text'] .= $trim;
            } else {
                $prose[] = $line;
            }
        }
        if ($current !== null) {
            $tags[] = $current;
        }
        $body = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $prose)));

        return ['prose' => self::inlineTags($body), 'tags' => array_map(
            static fn(array $t): array => ['tag' => $t['tag'], 'text' => self::inlineTags($t['text'])],
            $tags,
        )];
    }

    private static function inlineTags(string $text): string
    {
        return (string) preg_replace('/\{@(?:see|link)\s+([^}]+)\}/u', '`$1`', $text);
    }

    private static function summaryOf(string $prose): string
    {
        foreach (preg_split('/\n\s*\n/', $prose) ?: [] as $paragraph) {
            $line = trim((string) preg_replace('/\s+/', ' ', $paragraph));
            if ($line !== '') {
                return $line;
            }
        }

        return '';
    }

    private static function bodyAfterSummary(string $prose): string
    {
        $parts = preg_split('/\n\s*\n/', $prose, 2) ?: [];
        if (\count($parts) < 2) {
            return '';
        }

        return trim($parts[1]);
    }

    /**
     * 把标签正文拆成「类型 / 其余」：只在括号深度 0 的空白处断。
     * `array<string, bool>`、`array{a: int, b: string}` 里的空格属于类型，不能按 `\S+` 切。
     *
     * @return array{0: string, 1: string}
     */
    private static function splitTypeAndRest(string $text): array
    {
        $text = trim($text);
        $depth = 0;
        $len = \strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($ch === '<' || $ch === '{' || $ch === '(' || $ch === '[') {
                $depth++;
            } elseif ($ch === '>' || $ch === '}' || $ch === ')' || $ch === ']') {
                $depth = \max(0, $depth - 1);
            } elseif ($depth === 0 && ($ch === ' ' || $ch === "\t")) {
                return [substr($text, 0, $i), trim(substr($text, $i + 1))];
            }
        }

        return [$text, ''];
    }

    private static function cell(string $text): string
    {
        return str_replace('|', '\\|', (string) preg_replace('/\s+/', ' ', trim($text)));
    }
}
