<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 退出请求的进程级静态槽（由 `PlatformHooks` 代管、`WindowSet::run()` 安装）。
 *
 * ★ 两种到达方式共用一个入口：
 *   - **同步回调**（Win32 `WM_QUERYENDSESSION`）：壳直接调全局入口
 *     `drift_exit_hook_query()`（`src/Platform/Win32/ExitHook.php`，无命名空间、
 *     AOT 符号名约定），必须当场回答放行 / 拦截 —— `Windows` 靠返回值决定是否关机；
 *   - **事件式**（X11 信号、macOS `applicationShouldTerminate`）：平台先 `note()`，
 *     `EventLoop` 每轮 `consumeExitReason()` 取走后走正常退出流程（`finally` 持久化）。
 *
 * ★ 槽为空 ⇒ 放行（`true`）：没有应用在跑/未装配时不截系统关机；应用回调抛错
 *   也放行（关闭阶段不能再造一个"关不掉"的坑）。
 * @internal
 */
final class ExitHookState
{
    /** @var null|\Closure(ExitReason):bool */
    private static ?\Closure $handler = null;

    private static ?ExitReason $pending = null;

    /** @param null|\Closure(ExitReason):bool $handler */
    public static function setHandler(?\Closure $handler): void
    {
        self::$handler = $handler;
    }

    /**
     * 同步询问（Win32 WndProc 路径）：桥原因码 → 枚举。
     *
     * 原因码与 `cpp-src/win32/drift_win32.cc` 的 `drift_exit_hook_query` 约定：
     * `1` = 会话结束，`2` = 信号（预留，Win32 暂不使用）。
     */
    public static function query(int $code): bool
    {
        $reason = $code === 2 ? ExitReason::Signal : ExitReason::SessionEnd;

        return self::run($reason);
    }

    /** 事件式平台排队一条退出请求（由 `EventLoop` 消费） */
    public static function note(ExitReason $reason): void
    {
        self::$pending = $reason;
    }

    public static function consume(): ?ExitReason
    {
        $reason = self::$pending;
        self::$pending = null;

        return $reason;
    }

    /** 测试 / 卸载：清回调与待处理请求 */
    public static function reset(): void
    {
        self::$handler = null;
        self::$pending = null;
    }

    private static function run(ExitReason $reason): bool
    {
        $handler = self::$handler;
        if ($handler === null) {
            return true;
        }

        try {
            return (bool) $handler($reason);
        } catch (\Throwable) {
            return true;
        }
    }
}
