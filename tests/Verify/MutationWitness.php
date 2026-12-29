<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Verify;

/**
 * 机制见证（变异自证）：撤掉机制 ⇒ 对应判据必须变红。
 *
 * ★ 为什么不是源码内开关：`src/` 禁 `getenv`（nano-hygiene），且开关会编进 AOT 产物；
 *   变异由外部 patch + finally 还原做，生产代码零污染。
 * ★ 注册表是数据（`tests/Mutation/registry.php`）：Executable 带 `edits`（file/from/to），
 *   Diagnostic 写理由；受检文件里没登记的测试方法 = Unclassified，被列出（`--strict` 红）。
 * ★ 锚点必须唯一命中：漂移时报 error 而不是静默跳过 —— 静默跳过会让"咬不红"假绿。
 */
final class MutationWitness
{
    /** 判据进程「没跑起来」的退出码：124=超时 / 127=起进程失败（PHPUnit 的 2=测试异常，算 killed） */
    private const array INFRA_EXITS = [124, 127];

    /** @return array<string, mixed> */
    public static function load(string $path): array
    {
        $raw = require $path;
        if (!\is_array($raw)) {
            throw new \InvalidArgumentException('变异注册表必须返回数组：' . $path);
        }

        return $raw;
    }

    /**
     * 校验注册表并执行全部 Executable 变异。
     *
     * @param array<string, mixed> $registry
     * @param callable(string): int $executor 跑该判据并返回退出码（0 = 绿）
     * @return array{
     *     ok: bool,
     *     rows: list<array{test: string, state: string, exit?: int, detail?: string}>,
     *     unclassified: list<string>,
     *     stale: list<string>,
     *     errors: list<string>,
     *     counts: array{executable: int, killed: int, survived: int, error: int, diagnostic: int, unclassified: int}
     * }
     */
    public static function audit(string $root, array $registry, callable $executor): array
    {
        $methods = [];
        $normalized = [];
        $stale = [];
        $errors = self::validate($root, $registry, $methods, $normalized, $stale);
        $unclassified = self::unclassified($methods, $normalized);

        if ($errors !== []) {
            return [
                'ok' => false,
                'rows' => [],
                'unclassified' => $unclassified,
                'stale' => $stale,
                'errors' => $errors,
                'counts' => self::counts([], $unclassified, $stale),
            ];
        }

        $rows = [];
        foreach ($normalized as $entry) {
            $id = $entry['test'];
            if (isset($entry['diagnostic'])) {
                $rows[] = ['test' => $id, 'state' => 'diagnostic', 'detail' => $entry['diagnostic']];
                continue;
            }
            $rows[] = self::mutate($root, $id, $entry['edits'], $executor);
        }

        $counts = self::counts($rows, $unclassified, $stale);
        $ok = $errors === [] && $stale === [] && $counts['survived'] === 0 && $counts['error'] === 0;

        return [
            'ok' => $ok,
            'rows' => $rows,
            'unclassified' => $unclassified,
            'stale' => $stale,
            'errors' => $errors,
            'counts' => $counts,
        ];
    }

    /** @return list<string> 文件里声明的测试方法 id（`Class::method`），含 `test*` 与 `#[Test]` */
    public static function methodsIn(string $root, string $rel): array
    {
        $path = $root . '/' . $rel;
        if (!\is_file($path)) {
            return [];
        }

        return self::methodsFromSource((string) \file_get_contents($path));
    }

    /**
     * 全量测试方法基数（诚实覆盖率分母）：`tests/Unit` + `tests/Feature`。
     *
     * @return array{files: int, methods: int}
     */
    public static function coverageBase(string $root): array
    {
        $files = 0;
        $methods = 0;
        foreach (['tests/Unit', 'tests/Feature'] as $rel) {
            $abs = $root . '/' . $rel;
            if (!\is_dir($abs)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($abs));
            foreach ($it as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $files++;
                $methods += \count(self::methodsFromSource((string) \file_get_contents($file->getPathname())));
            }
        }

        return ['files' => $files, 'methods' => $methods];
    }

    /** @return list<string> */
    private static function methodsFromSource(string $src): array
    {
        if (\preg_match('/^namespace\s+([^;]+);/m', $src, $ns) !== 1) {
            return [];
        }
        if (\preg_match('/^(?:(?:final|abstract|readonly)\s+)*class\s+([A-Za-z_]\w*)/m', $src, $cls) !== 1) {
            return [];
        }
        $fqn = \trim($ns[1]) . '\\' . $cls[1];
        $out = [];
        if (\preg_match_all(
            '/((?:#\[[^\]]*\]\s*)*)(?:final\s+)?public\s+function\s+([A-Za-z_]\w*)\s*\(/',
            $src,
            $matches,
            \PREG_SET_ORDER
        ) > 0) {
            foreach ($matches as $hit) {
                $isTest = \str_starts_with($hit[2], 'test')
                    || \preg_match('/#\[[^\]]*\bTest\b/', $hit[1]) === 1;
                if ($isTest) {
                    $out[] = $fqn . '::' . $hit[2];
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $registry
     * @param array<string, string> $methods id => 受检文件
     * @param list<array<string, mixed>> $normalized
     * @param list<string> $stale
     * @return list<string> 校验错误（非空 ⇒ 不执行任何变异）
     */
    private static function validate(string $root, array $registry, ?array &$methods, ?array &$normalized, ?array &$stale): array
    {
        $errors = [];
        $methods = [];
        $normalized = [];
        $stale = [];
        $files = $registry['files'] ?? null;
        $entries = $registry['entries'] ?? null;
        if (!\is_array($files) || $files === [] || !\array_is_list($files)) {
            $errors[] = '注册表 files 必须是非空相对路径列表';
            $files = [];
        }
        if (!\is_array($entries) || !\array_is_list($entries)) {
            $errors[] = '注册表 entries 必须是列表（键值数组会静默覆盖重复条目）';
            $entries = [];
        }

        foreach ($files as $rel) {
            if (!\is_string($rel) || !\str_starts_with($rel, 'tests/') || !\is_file($root . '/' . $rel)) {
                $errors[] = '受检文件必须是存在的 tests/ 下文件：' . \var_export($rel, true);
                continue;
            }
            foreach (self::methodsIn($root, $rel) as $id) {
                $methods[$id] = $rel;
            }
        }

        $seen = [];
        foreach ($entries as $i => $entry) {
            if (!\is_array($entry) || !\is_string($entry['test'] ?? null) || $entry['test'] === '') {
                $errors[] = "entries[{$i}] 缺 test（Class::method）";
                continue;
            }
            $id = $entry['test'];
            if (isset($seen[$id])) {
                $errors[] = '重复登记测试：' . $id;
                continue;
            }
            $seen[$id] = true;

            $hasEdits = \array_key_exists('edits', $entry);
            $hasDiag = \array_key_exists('diagnostic', $entry);
            if ($hasEdits === $hasDiag) {
                $errors[] = $id . ' 必须二选一：edits 或 diagnostic';
                continue;
            }
            if ($hasDiag) {
                if (!\is_string($entry['diagnostic']) || \trim($entry['diagnostic']) === '') {
                    $errors[] = $id . ' 的 diagnostic 必须写理由';
                    continue;
                }
                $normalized[] = ['test' => $id, 'diagnostic' => $entry['diagnostic']];
                continue;
            }

            $edits = $entry['edits'];
            if (!\is_array($edits) || $edits === [] || !\array_is_list($edits)) {
                $errors[] = $id . ' 的 edits 必须是非空列表';
                continue;
            }
            $clean = [];
            $ok = true;
            foreach ($edits as $j => $edit) {
                if (!\is_array($edit)
                    || !\is_string($edit['file'] ?? null) || !\str_starts_with($edit['file'], 'src/')
                    || !\is_string($edit['from'] ?? null) || $edit['from'] === ''
                    || !\is_string($edit['to'] ?? null) || $edit['from'] === $edit['to']) {
                    $errors[] = "{$id} 的 edits[{$j}] 必须含 src/ 下 file、非空 from、to 且 from !== to";
                    $ok = false;
                    break;
                }
                $clean[] = ['file' => $edit['file'], 'from' => $edit['from'], 'to' => $edit['to']];
            }
            if ($ok) {
                $normalized[] = ['test' => $id, 'edits' => $clean];
            }
        }

        foreach ($normalized as $entry) {
            if (!isset($methods[$entry['test']])) {
                $stale[] = $entry['test'];
            }
        }

        return $errors;
    }

    /**
     * @param array<string, string> $methods
     * @param list<array<string, mixed>> $normalized
     * @return list<string>
     */
    private static function unclassified(array $methods, array $normalized): array
    {
        $classified = [];
        foreach ($normalized as $entry) {
            $classified[$entry['test']] = true;
        }
        $out = [];
        foreach (\array_keys($methods) as $id) {
            if (!isset($classified[$id])) {
                $out[] = $id;
            }
        }
        \sort($out);

        return $out;
    }

    /**
     * 应用一条 Executable 的 edits → 跑判据 → finally 还原。
     *
     * @param list<array{file: string, from: string, to: string}> $edits
     * @param callable(string): int $executor
     * @return array{test: string, state: string, exit?: int, detail?: string}
     */
    private static function mutate(string $root, string $id, array $edits, callable $executor): array
    {
        $backup = [];
        try {
            $current = [];
            foreach ($edits as $edit) {
                $file = $edit['file'];
                $abs = $root . '/' . $file;
                if (!isset($backup[$file])) {
                    if (!\is_file($abs)) {
                        throw new \RuntimeException('目标文件不存在：' . $file);
                    }
                    $backup[$file] = (string) \file_get_contents($abs);
                    $current[$file] = $backup[$file];
                }
                $count = \substr_count($current[$file], $edit['from']);
                if ($count !== 1) {
                    throw new \RuntimeException(
                        $file . ' 锚点出现 ' . $count . ' 次（须恰好 1 次）：' . self::excerpt($edit['from'])
                    );
                }
                $current[$file] = \str_replace($edit['from'], $edit['to'], $current[$file]);
            }
            foreach ($current as $file => $content) {
                if (\file_put_contents($root . '/' . $file, $content) === false) {
                    throw new \RuntimeException('写不进变异文件：' . $file);
                }
            }
            $exit = $executor($id);
            if ($exit === 0) {
                return ['test' => $id, 'state' => 'survived', 'exit' => 0];
            }
            if (\in_array($exit, self::INFRA_EXITS, true)) {
                return ['test' => $id, 'state' => 'error', 'exit' => $exit, 'detail' => '判据没跑起来（exit=' . $exit . '）'];
            }

            return ['test' => $id, 'state' => 'killed', 'exit' => $exit];
        } catch (\Throwable $e) {
            return ['test' => $id, 'state' => 'error', 'detail' => $e->getMessage()];
        } finally {
            foreach ($backup as $file => $content) {
                if ((string) \file_get_contents($root . '/' . $file) !== $content) {
                    \file_put_contents($root . '/' . $file, $content);
                }
            }
        }
    }

    /** @param list<array<string, mixed>> $rows @param list<string> $unclassified @param list<string> $stale @return array<string, int> */
    private static function counts(array $rows, array $unclassified, array $stale): array
    {
        $counts = [
            'executable' => 0,
            'killed' => 0,
            'survived' => 0,
            'error' => 0,
            'diagnostic' => 0,
            'unclassified' => \count($unclassified),
        ];
        foreach ($rows as $row) {
            if ($row['state'] === 'diagnostic') {
                $counts['diagnostic']++;
                continue;
            }
            $counts['executable']++;
            $counts[$row['state']]++;
        }

        return $counts;
    }

    private static function excerpt(string $text): string
    {
        $flat = \preg_replace('/\s+/', ' ', \trim($text)) ?? $text;

        return \strlen($flat) > 60 ? \substr($flat, 0, 57) . '...' : $flat;
    }
}
