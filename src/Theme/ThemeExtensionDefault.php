<?php
declare(strict_types=1);

namespace Drift\Theme;

use Drift\Widget\BuildContext;

/**
 * 带默认实例的主题扩展：控件读它只要一行，框架与应用同一个写法。
 *
 * ```php
 * final class FooTheme implements ThemeExtension
 * {
 *     use ThemeExtensionDefault;
 *
 *     public static function fallback(): self { return self::$fallback ??= new self(); }
 * }
 *
 * // 控件里：
 * $foo = FooTheme::of($context);      // 应用注册过就用注册的那份，否则 fallback()
 * ```
 *
 * ★ 收成一个 trait 是为了消掉"每个扩展各写一遍 `extension(X::class) ?? X::fallback()`
 *   + `instanceof` 转型"：那串落在每次重建的路径上，且写成 `extension()` 漏判空就是
 *   `Call to a member function on null`（注册了也一样，因为键错）。
 * ★ `instanceof self` 在 trait 里解析到**使用方类**，所以不需要泛型；返回类型写
 *   `self` 而不是 `static`：AOT 对 `static` 返回的支持是逐步的，`self` 够用。
 * ★ `of()` 用 `extension(self::class)` 查 ⇒ `key()` 必须等于类名。
 *   写别的键会让"注册了却查不到"静默发生，所以 `ThemeData::withExtension()` 处有守卫。
 *
 * @api
 */
trait ThemeExtensionDefault
{
    /**
     * 未挂扩展时的实例（**必须驻留**：它在每帧路径上，每次 new 就是每次重建一次分配）。
     */
    abstract public static function fallback(): self;

    /** 已挂应用注册的那份，未挂取 `fallback()` */
    public static function of(BuildContext $context): self
    {
        return self::ofTheme($context->theme());
    }

    /** 同上，从主题直接取（没有 `BuildContext` 的层用这个，两条路同一个实现） */
    public static function ofTheme(ThemeData $theme): self
    {
        $extension = $theme->extension(self::class);

        return $extension instanceof self ? $extension : self::fallback();
    }
}
