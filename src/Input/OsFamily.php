<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 宿主 OS 家族 —— 只服务「键位怎么显示」，不参与键位语义。
 *
 * ★ 键位语义由平台层归一（`$ctrl` = 命令位，A172）；这里只决定 `⌘R` 还是 `Ctrl+R`。
 * ★ `current()` 读 `PHP_OS_FAMILY`：只在**原生构建**下可信（tpc 把它当编译期常量，
 *   交叉编译会得到构建机）。当前三个平台都是原生构建。
 * ★ 未知家族按 Windows 显示：`Ctrl+R` 是更保守的写法，不会把 macOS 的符号
 *   错误地摆到别的平台上。
 */
enum OsFamily: string
{
    case Windows = 'windows';
    case Linux = 'linux';
    case Macos = 'macos';

    public static function current(): self
    {
        return self::fromPhpFamily(\PHP_OS_FAMILY);
    }

    public static function fromPhpFamily(string $family): self
    {
        return match ($family) {
            'Darwin' => self::Macos,
            'Linux' => self::Linux,
            default => self::Windows,
        };
    }
}
