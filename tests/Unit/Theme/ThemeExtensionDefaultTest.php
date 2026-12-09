<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Theme;

use Drift\Dev\Tests\Support\ProbeTheme;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Theme\ThemeData;

/**
 * `ThemeExtensionDefault`（A178）：控件读主题扩展只要一行。
 *
 * ## 为什么要有这个 trait
 *
 * 框架控件有 `ThemeData::buttonTheme()` / `tableTheme()`（内部兜了"未挂扩展"这一支），
 * 应用控件只能自己写 `extension(X::class) ?? X::fallback()` + `instanceof` 转型 ——
 * 那串判空落在每次重建的路径上，写成 `extension()` 漏判空就是
 * `Call to a member function on null`，而漏转型是把 `ThemeExtension` 当 `XxxTheme` 用。
 *
 * ## 判据
 *
 * ① 未挂扩展 ⇒ 拿到 `fallback()`（**不是 null**，也不是每次 new）；
 * ② 挂了 ⇒ 拿到注册的那**一个实例**（身份相同，不是等值副本）；
 * ③ `of($ctx)` 与 `ofTheme($theme)` 同源（两条入口不许各写一套）；
 * ④ `key()` 不等于类名 ⇒ 注册时响亮失败（子进程验，`Errors::report()` 会 `exit(3)`）。
 */
final class ThemeExtensionDefaultTest extends SmokeTestCase
{
    /** ① 未挂扩展 ⇒ fallback，且是驻留的同一个实例 */
    public function testFallsBackWhenNotRegistered(): void
    {
        $theme = ThemeData::light();

        $viaTheme = ProbeTheme::ofTheme($theme);
        check(
            'ThemeExtensionDefault · 未挂扩展 ⇒ fallback()（不是 null）',
            $viaTheme instanceof ProbeTheme && $viaTheme->level === 0,
        );
        check(
            'ThemeExtensionDefault · fallback() 驻留（每帧路径上不能每次 new）',
            ProbeTheme::ofTheme($theme) === $viaTheme && ProbeTheme::fallback() === $viaTheme,
        );
    }

    /** ② 挂了 ⇒ 注册的那一个实例；③ 两条入口同源 */
    public function testRegisteredInstanceWins(): void
    {
        $registered = new ProbeTheme(7);
        $theme = ThemeData::light()->withExtension($registered);

        check(
            'ThemeExtensionDefault · 挂了扩展 ⇒ 拿到注册的那一个实例（身份相同）',
            ProbeTheme::ofTheme($theme) === $registered,
        );
        check(
            'ThemeExtensionDefault · of($ctx) 与 ofTheme($theme) 同源',
            ProbeTheme::of(smokeContext()->withTheme($theme)) === ProbeTheme::ofTheme($theme),
        );

        // 便利方法（框架侧）与 trait 走同一个实现：注册值优先，未注册不返回 null
        check(
            'ThemeExtensionDefault · ThemeData::buttonTheme() 也走 trait（未注册给 fallback）',
            ThemeData::light()->buttonTheme() === \Drift\Theme\ButtonTheme::fallback(),
        );
    }

    /**
     * ④ `key()` ≠ 类名 ⇒ 注册时**响亮失败**。
     *
     * ★ 必须子进程：`Errors::report()` 走 `abort()`（`exit(3)`），进程内 `try/catch`
     *   接不住 —— 写在同一进程里的现象是静默截断、退出码仍 0。
     * ★ 两条一起才叫响亮：只验退出码会奖励"崩了但什么也没说"。
     */
    public function testMiskeyedExtensionFailsLoudly(): void
    {
        $log = \sys_get_temp_dir() . '/drift-extkey-' . \getmypid() . '.log';
        @\unlink($log);

        [$code, $out] = runFatalCase('extension-key', $log);
        $text = \is_file($log) ? (string) \file_get_contents($log) : '';
        @\unlink($log);

        check(
            'ThemeExtensionDefault · key() ≠ 类名 ⇒ 退出码 = 3（否则"注册了却像没注册"）',
            $code === 3,
            'code=' . $code . ' out=' . \trim($out),
        );
        check(
            'ThemeExtensionDefault · 该失败写日志并指明修法（含 `return self::class;`）',
            \str_contains($text, '必须返回自己的类名'),
            $text === '' ? '日志为空' : \mb_substr($text, 0, 120),
        );

        $this->flushChecks();
    }
}
