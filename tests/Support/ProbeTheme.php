<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Support;

use Drift\Theme\ThemeExtension;
use Drift\Theme\ThemeExtensionDefault;

/**
 * 判据用扩展：走 `ThemeExtensionDefault` 的标准形状（`key()` = 类名 + 驻留 `fallback()`）。
 *
 * 单独立文件而不是塞进测试类：PSR-4 一文件一类，且它要被 `fatal_cases.php` 之外的
 * 多处引用。
 */
final class ProbeTheme implements ThemeExtension
{
    use ThemeExtensionDefault;

    public function __construct(public readonly int $level = 0)
    {
    }

    public function key(): string
    {
        return self::class;
    }

    private static ?self $fallback = null;

    public static function fallback(): self
    {
        return self::$fallback ??= new self();
    }
}
