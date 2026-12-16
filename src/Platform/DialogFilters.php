<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 对话框公共的筛选表与路径串形态（`Label\tPattern` 行、`\n` 连接）。
 *
 * ★ 桥只收可读文本；Win32 的双 NUL、X11 的 `--file-filter=`、macOS 的
 *   `allowedFileTypes` 都在各自实现里做最后一步转换。
 *
 * @internal 平台实现共用；应用只认 `Dialog`
 */
final class DialogFilters
{
    /**
     * @param array<array-key, mixed> $filters
     */
    public static function format(array $filters): string
    {
        $lines = [];
        foreach ($filters as $filter) {
            if (!\is_array($filter) || \count($filter) < 2) {
                continue;
            }
            $label = (string) ($filter[0] ?? '');
            $pattern = (string) ($filter[1] ?? '');
            if ($label === '' || $pattern === '') {
                continue;
            }
            $lines[] = $label . "\t" . $pattern;
        }
        if ($lines === []) {
            $lines[] = '所有文件 (*.*)' . "\t" . '*.*';
        }

        return \implode("\n", $lines);
    }

    /** @return list<array{string, string}> */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (\explode("\n", $text) as $line) {
            $parts = \explode("\t", $line, 2);
            if (\count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                continue;
            }
            $out[] = [$parts[0], $parts[1]];
        }

        return $out;
    }

    /**
     * 筛选文本 → 扩展名表（macOS `allowedFileTypes`）；空表 = 不限制。
     *
     * @return list<string>
     */
    public static function extensions(string $text): array
    {
        $exts = [];
        $seen = [];
        foreach (self::parse($text) as $pair) {
            $pattern = \str_replace(';', ' ', $pair[1]);
            foreach (\preg_split('/\s+/', $pattern) ?: [] as $part) {
                if ($part === '*.*' || $part === '*') {
                    return [];
                }
                if ($part === '') {
                    continue;
                }
                $dot = \strrpos($part, '.');
                if ($dot === false) {
                    continue;
                }
                $ext = \strtolower(\substr($part, $dot + 1));
                if ($ext === '' || $ext === '*' || isset($seen[$ext])) {
                    continue;
                }
                $seen[$ext] = true;
                $exts[] = $ext;
            }
        }

        return $exts;
    }

    /**
     * 壳返回的 `\n` 连接串 → 路径表；空串 ⇒ 空表。不去重、不排序、不规范化分隔符。
     *
     * @return list<string>
     */
    public static function splitPathList(string $joined): array
    {
        if ($joined === '') {
            return [];
        }
        $paths = [];
        foreach (\explode("\n", $joined) as $line) {
            $path = \rtrim($line, "\r");
            if ($path === '') {
                continue;
            }
            $paths[] = $path;
        }

        return $paths;
    }
}
