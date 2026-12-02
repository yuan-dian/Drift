<?php
declare(strict_types=1);

namespace Drift\Dev;

use RuntimeException;

/**
 * PSR-4 物理边界表的唯一聚合器。
 *
 * 根 composer.json 只声明框架命名空间；示例在自己的 composer.json 里声明 App\<Name>\。
 * 装载器、lint、路由清单生成都读这里 —— 加应用只加一个清单，不改根文件。
 */
final class Psr4Table
{
    /** @return array<string, list<string>> 前缀 => 相对仓库根的目录（带尾斜杠） */
    public static function prefixes(string $root): array
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if ($root === '') {
            throw new RuntimeException('仓库根不能为空');
        }

        $out = [];
        self::merge($out, self::read($root . '/composer.json'), '');
        foreach (glob($root . '/examples/*/composer.json') ?: [] as $manifest) {
            $path = str_replace('\\', '/', $manifest);
            $base = substr($path, strlen($root) + 1);
            $base = substr($base, 0, (int) strrpos($base, '/') + 1);
            self::merge($out, self::read($path), $base);
        }

        return $out;
    }

    /** @return array<string, string> 相对仓库根的目录（带尾斜杠）=> 前缀 */
    public static function byDirectory(string $root): array
    {
        $map = [];
        foreach (self::prefixes($root) as $prefix => $dirs) {
            foreach ($dirs as $dir) {
                $map[$dir] = rtrim($prefix, '\\');
            }
        }

        return $map;
    }

    /** @return array<string, list<string>> */
    private static function read(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('composer.json 缺失 —— 物理边界表无从读取：' . $path);
        }
        $config = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $out = [];
        foreach (['autoload', 'autoload-dev'] as $section) {
            foreach ((array) ($config[$section]['psr-4'] ?? []) as $prefix => $dirs) {
                foreach ((array) $dirs as $dir) {
                    $dir = trim(str_replace('\\', '/', (string) $dir), '/');
                    if ($dir === '' || str_contains($dir, '..')) {
                        throw new RuntimeException("非法 PSR-4 目录：{$dir}（{$path}）");
                    }
                    $out[(string) $prefix][] = $dir;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, list<string>> $out
     * @param array<string, list<string>> $psr4
     */
    private static function merge(array &$out, array $psr4, string $base): void
    {
        foreach ($psr4 as $prefix => $dirs) {
            foreach ($dirs as $dir) {
                $full = rtrim($base . $dir, '/') . '/';
                if (!in_array($full, $out[$prefix] ?? [], true)) {
                    $out[$prefix][] = $full;
                }
            }
        }
    }
}
