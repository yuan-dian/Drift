<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

/**
 * 在 PATH 里找外部工具（zenity / yad / xdg-open）。
 *
 * ★ **只扫 PATH、不起进程**：能力发现会在装配期与 build 期反复问，"`command -v` 一下"
 *   每次都是一个 `sh`（`shell_exec`）。同目录三个端口共用这一份，这条不变量只写一遍。
 * ★ `$overrideEnv` 给测试与打包态留显式覆盖；只有路径真可执行时才采信。
 * ★ `$path` 只为判据注入，生产调用一律走 `getenv('PATH')`。
 *
 * @internal
 */
final class Tool
{
    public static function find(string $name, string $overrideEnv = '', ?string $path = null): ?string
    {
        if ($overrideEnv !== '') {
            $override = \getenv($overrideEnv);
            if (\is_string($override) && $override !== '' && @\is_executable($override)) {
                return $override;
            }
        }

        $search = $path ?? \getenv('PATH');
        if (!\is_string($search) || $search === '') {
            return null;
        }

        foreach (\explode(\PATH_SEPARATOR, $search) as $dir) {
            $candidate = \rtrim($dir, '/\\') . \DIRECTORY_SEPARATOR . $name;
            if (@\is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
