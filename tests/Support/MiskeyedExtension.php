<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Support;

use Drift\Theme\ThemeExtension;

/**
 * 反例：`key()` 不返回自己的类名。
 *
 * `ThemeExtensionDefault::of()` 用 `extension(类名)` 查表 ⇒ 键写错时**永远查不到**，
 * 表现是"应用注册了定制、控件却拿到 fallback 那份"：不报错、不写日志，只是定制
 * 悄悄不生效。`ThemeData::withExtension()` 的守卫靠这个反例钉住。
 */
final class MiskeyedExtension implements ThemeExtension
{
    public function key(): string
    {
        return 'brand';
    }
}
