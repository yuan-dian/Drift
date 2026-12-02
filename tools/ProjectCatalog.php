<?php
declare(strict_types=1);

namespace Drift\Dev;

/**
 * 可构建工程的唯一索引：examples/ 是示例，dev/ 是量具与开发壳。
 *
 * 构建脚本不再各自拼目录；新增一个工程只加目录，不改四处 glob。
 */
final class ProjectCatalog
{
    public const SAMPLE_ROOT = 'examples';
    public const INTERNAL_ROOT = 'dev';

    /** @return array<string, string> 工程名 => 相对仓库根的目录 */
    public static function all(string $root): array
    {
        $projects = [];
        self::merge($projects, self::samples($root));
        self::merge($projects, self::internal($root));
        ksort($projects);

        return $projects;
    }

    /** @return array<string, string> */
    public static function samples(string $root): array
    {
        return self::scan($root, self::SAMPLE_ROOT, false);
    }

    /** @return array<string, string> */
    public static function internal(string $root): array
    {
        return self::scan($root, self::INTERNAL_ROOT, true);
    }

    public static function resolve(string $root, string $name): ?string
    {
        return self::all($root)[$name] ?? null;
    }

    /** @return array<string, string> */
    private static function scan(string $root, string $base, bool $includeSelf): array
    {
        $projects = [];
        if ($includeSelf && is_file("{$root}/{$base}/project.yml")) {
            $projects[$base] = $base;
        }
        foreach (glob("{$root}/{$base}/*/project.yml") ?: [] as $yml) {
            $dir = dirname($yml);
            $projects[basename($dir)] = $base . '/' . basename($dir);
        }

        return $projects;
    }

    /** @param array<string, string> $target @param array<string, string> $source */
    private static function merge(array &$target, array $source): void
    {
        foreach ($source as $name => $dir) {
            if (isset($target[$name])) {
                throw new \RuntimeException("工程名重复：{$name}（{$target[$name]} 与 {$dir}）");
            }
            $target[$name] = $dir;
        }
    }
}
