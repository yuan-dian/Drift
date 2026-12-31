<?php
declare(strict_types=1);

namespace Drift\Dev\Scaffold;

/**
 * 新应用脚手架：模板目录 + 占位符替换 + 同父目录临时目录原子落盘。
 *
 * ★ 模板住 `tools/Scaffold/templates/<名字>/`，文件带 `.tpl` 后缀 —— lint 只扫 `*.php`，
 *   模板里的命名空间占位符不会被当成坏 PHP 源码。
 * ★ 目标目录必须不存在；拒绝在框架仓库内生成（新工程自带 vendor / composer.json，
 *   混进仓库会被 lint、psr-4 与示例发现逻辑当成框架自己的一份）。
 * ★ 只生成规范工程的 `project.yml`：`project.linux.yml` / `project.macos.yml` 是 CI 应用门
 *   的夹具布局（`app/ native/ core/ lib/ cpp/`），不是用户工程配置；跨平台本地构建成型时再补。
 */
final class NewProject
{
    /** @var list<string> 可选模板（对应 templates/ 下的目录名） */
    public const array TEMPLATES = ['hello'];

    /** 模板占位符：替换后一个都不许剩（防模板改错名时静默留下 `{{...}}`） */
    private const string PLACEHOLDER_RE = '/\{\{[^}]*\}\}/';

    private const string NAME_RE = '/^[a-z][a-z0-9-]{0,31}$/';

    /**
     * @return list<string> 生成的相对路径（排序，含 `composer.json`）
     *
     * @throws \InvalidArgumentException 参数 / 模板 / 应用名不合法
     * @throws \RuntimeException 目标已存在、在仓库内或落盘失败
     */
    public static function create(string $root, string $target, ?string $name = null, string $template = 'hello'): array
    {
        $root = self::normalize($root);
        if (!in_array($template, self::TEMPLATES, true)) {
            throw new \InvalidArgumentException('未知模板：' . $template . '（可选：' . implode(' / ', self::TEMPLATES) . '）');
        }
        $target = self::absolute($target);
        if (file_exists($target)) {
            throw new \RuntimeException('目标已存在，不覆盖：' . $target);
        }
        // Windows 路径不区分大小写：`d:/repo/x` 与 `D:/repo` 必须按同一棵树判包含。
        $rootCmp = PHP_OS_FAMILY === 'Windows' ? \strtolower($root) : $root;
        $targetCmp = PHP_OS_FAMILY === 'Windows' ? \strtolower($target) : $target;
        if ($targetCmp === $rootCmp || \str_starts_with($targetCmp . '/', $rootCmp . '/')) {
            throw new \RuntimeException('目标不能在框架仓库内：' . $target . '（请选仓库外的目录）');
        }
        $name ??= \basename($target);
        if (\preg_match(self::NAME_RE, $name) !== 1) {
            throw new \InvalidArgumentException('应用名不合法：' . $name . '（小写字母开头，只含 a-z / 0-9 / -，最长 32）');
        }
        $version = \trim((string) @\file_get_contents($root . '/VERSION'));
        if (\preg_match('/^\d+\.\d+\.\d+(?:-preview\.\d+)?$/', $version) !== 1) {
            throw new \RuntimeException('读不到框架版本：' . $root . '/VERSION');
        }
        $templateDir = __DIR__ . '/templates/' . $template;
        if (!\is_dir($templateDir)) {
            throw new \RuntimeException('模板目录缺失：' . $templateDir);
        }

        $pascal = \str_replace(' ', '', \ucwords(\str_replace('-', ' ', $name)));
        $namespace = 'App\\' . $pascal;
        $replace = [
            '{{APP_NAME}}' => $name,
            '{{APP_NAMESPACE}}' => $namespace,
            '{{VERSION}}' => $version,
        ];

        $parent = \dirname($target);
        if (!\is_dir($parent) && !@\mkdir($parent, 0777, true) && !\is_dir($parent)) {
            throw new \RuntimeException('无法创建父目录：' . $parent);
        }
        $tmp = $parent . '/.' . \basename($target) . '.drift-new-' . \bin2hex(\random_bytes(4));
        try {
            if (!@\mkdir($tmp, 0777)) {
                throw new \RuntimeException('无法创建临时目录：' . $tmp);
            }
            $files = self::copyTemplate($templateDir, $tmp, $replace);
            \file_put_contents($tmp . '/composer.json', self::composerManifest($name, $namespace, $root, $target));
            $files[] = 'composer.json';
            \sort($files);
            if (!@\rename($tmp, $target)) {
                throw new \RuntimeException('无法落盘：' . $target);
            }

            return $files;
        } catch (\Throwable $error) {
            self::removeTree($tmp);
            throw $error;
        }
    }

    /**
     * @param array<string, string> $replace
     * @return list<string>
     */
    private static function copyTemplate(string $templateDir, string $destination, array $replace): array
    {
        $templateDir = self::normalize($templateDir);
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($templateDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo || !$item->isFile()) {
                continue;
            }
            $relative = \str_replace('\\', '/', \substr(\str_replace('\\', '/', $item->getPathname()), \strlen($templateDir) + 1));
            $out = \str_ends_with($relative, '.tpl') ? \substr($relative, 0, -4) : $relative;
            $dest = $destination . '/' . $out;
            $dir = \dirname($dest);
            if (!\is_dir($dir) && !@\mkdir($dir, 0777, true) && !\is_dir($dir)) {
                throw new \RuntimeException('无法创建目录：' . $dir);
            }
            // 生成物统一 LF：模板可能被 Windows 检出或编辑器存成 CRLF，不能把行尾带进新工程
            // （CI 的 Windows runner 就是 `core.autocrlf=true`，不归一会让 project.yml 断言红线）。
            $raw = \str_replace(["\r\n", "\r"], "\n", (string) \file_get_contents($item->getPathname()));
            $text = \strtr($raw, $replace);
            if (\preg_match(self::PLACEHOLDER_RE, $text) === 1) {
                throw new \RuntimeException('模板残留未替换的占位符：' . $relative);
            }
            if (\file_put_contents($dest, $text) === false) {
                throw new \RuntimeException('无法写入：' . $dest);
            }
            $files[] = $out;
        }

        return $files;
    }

    private static function composerManifest(string $name, string $namespace, string $root, string $target): string
    {
        $manifest = [
            'name' => 'local/' . $name,
            'description' => 'Drift 应用：' . $name,
            'type' => 'project',
            'license' => 'MIT',
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'repositories' => [[
                'type' => 'path',
                'url' => self::relativePath(\dirname($target), $root),
                'options' => [
                    'symlink' => true,
                    'versions' => ['yuan-dian/drift' => 'dev-main'],
                ],
            ]],
            'require' => ['yuan-dian/drift' => 'dev-main'],
            'autoload' => ['psr-4' => [$namespace . '\\' => ['src/', 'bin/']]],
        ];

        return (string) \json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    private static function absolute(string $target): string
    {
        $target = \str_replace('\\', '/', \trim($target));
        if ($target === '') {
            throw new \InvalidArgumentException('缺少目标目录');
        }
        if (\preg_match('~^(?:[A-Za-z]:)?/~', $target) !== 1) {
            $target = \str_replace('\\', '/', (string) \getcwd()) . '/' . $target;
        }

        return self::normalize($target);
    }

    private static function normalize(string $path): string
    {
        $path = \str_replace('\\', '/', $path);
        $prefix = '';
        if (\preg_match('~^([A-Za-z]:)?/~', $path, $match) === 1) {
            $prefix = ($match[1] ?? '') . '/';
            $path = \substr($path, \strlen($prefix));
        }
        $out = [];
        foreach (\explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                \array_pop($out);
                continue;
            }
            $out[] = $part;
        }

        return $prefix . \implode('/', $out);
    }

    /** 把 `$toDir` 写成相对 `$fromDir` 的路径；不同盘符时退化为绝对路径（composer 两种都接受） */
    private static function relativePath(string $fromDir, string $toDir): string
    {
        $from = self::segments($fromDir);
        $to = self::segments($toDir);
        $fromDrive = \preg_match('/^[A-Za-z]:$/', $from[0] ?? '') === 1 ? \strtolower($from[0]) : '';
        $toDrive = \preg_match('/^[A-Za-z]:$/', $to[0] ?? '') === 1 ? \strtolower($to[0]) : '';
        if ($fromDrive !== $toDrive) {
            return self::normalize($toDir);
        }
        $i = 1;
        while (isset($from[$i], $to[$i]) && \strcasecmp($from[$i], $to[$i]) === 0) {
            $i++;
        }
        $up = \array_fill(0, \max(0, \count($from) - $i), '..');
        $relative = \array_merge($up, \array_slice($to, $i));

        return $relative === [] ? '.' : \implode('/', $relative);
    }

    /**
     * 归一化路径 → 段列表：第 0 位保留盘符（Win）或空串（POSIX 根），去掉尾部/重复空段
     * （否则 `D:/` 会多出一段空串，相对路径会多算一级 `..`）。
     *
     * @return list<string>
     */
    private static function segments(string $path): array
    {
        $out = [];
        foreach (\explode('/', self::normalize($path)) as $i => $part) {
            if ($i === 0 || $part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }

    private static function removeTree(string $path): void
    {
        if (!\is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item instanceof \SplFileInfo && $item->isDir()
                ? @\rmdir($item->getPathname())
                : @\unlink($item->getPathname());
        }
        @\rmdir($path);
    }
}
