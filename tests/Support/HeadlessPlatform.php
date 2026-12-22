<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Support;

use Drift\Dev\Smoke\WindowState\FakeWindowHost;
use Drift\Platform\Clipboard;
use Drift\Platform\Dialog;
use Drift\Platform\InputSource;
use Drift\Platform\InstanceLock;
use Drift\Platform\Launcher;
use Drift\Platform\Notifier;
use Drift\Platform\Platform;
use Drift\Platform\PlatformHooks;
use Drift\Platform\Screen;
use Drift\Platform\SurfaceProvider;
use Drift\Platform\Tray;
use Drift\Platform\WakeReason;
use Drift\Platform\WindowHost;

/**
 * `Platform` 的最小第二实现（对齐 Qt `qminimal` 的用途：验证抽象可替换，不测真窗口）。
 *
 * ★ 与 `tools/fakes/win32.php` 分工不同：那是 C 扩展函数级替身，仍让真的
 *   `Win32Platform` 策略跑；这里替换的是**整个平台接口**。
 */
final class HeadlessPlatform implements Platform
{
    /** @var list<string> 被调过的方法名，供契约判据验证注入路径真的走到了 */
    public array $calls = [];

    private HeadlessScreen $screen;

    /** @var array<int, HeadlessInputSource> 键 = 窗口句柄；0 = 应用级队列 */
    private array $inputs = [];

    /** @var list<WakeReason> 每次 waitEvents 按序吐一个；空了回 Quit（默认行为不变） */
    private array $waitScript = [];

    private FakeWindowHost $window;

    private HeadlessPlatformHooks $hooks;

    /** 起点取非零的开机量级：时基错位（拿 0 当初值）类缺陷在测试里就能咬红 */
    private float $clock = 1_000_000.0;

    /** @var list<string> `uiLanguages()` 的回答；默认空（= 平台答不上来） */
    private array $languages = [];

    /** `instanceLock()` 是否可用；`false` = 模拟平台没接（X11 / macOS 现状） */
    private bool $supportsInstanceLock = true;

    private string $configDir = '';

    public function __construct()
    {
        $this->screen = new HeadlessScreen();
        $this->window = new FakeWindowHost();
        $this->hooks = new HeadlessPlatformHooks();
    }

    public function hooks(): PlatformHooks
    {
        $this->calls[] = __FUNCTION__;

        return $this->hooks;
    }

    public function screen(int $windowHandle): Screen
    {
        $this->calls[] = __FUNCTION__;

        return $this->screen;
    }

    public function window(): WindowHost
    {
        $this->calls[] = __FUNCTION__;

        return $this->window;
    }

    /** 注入假屏幕刷新率（`null` = 未知）；只影响 `screen()->refreshRate()` */
    public function withRefreshRate(?float $hz): self
    {
        $this->screen->withRefreshRate($hz);

        return $this;
    }

    public function surface(int $windowHandle): ?SurfaceProvider
    {
        $this->calls[] = __FUNCTION__;

        return null;
    }

    public function input(int $windowHandle): InputSource
    {
        $this->calls[] = __FUNCTION__;

        return $this->inputs[$windowHandle] ??= new HeadlessInputSource();
    }

    public function fatalBox(string $title, string $body): void
    {
        $this->calls[] = __FUNCTION__;
    }

    public function clipboard(): ?Clipboard
    {
        $this->calls[] = __FUNCTION__;

        return null;
    }

    public function dialog(): ?Dialog
    {
        $this->calls[] = __FUNCTION__;

        return null;
    }

    public function tray(): ?Tray
    {
        $this->calls[] = __FUNCTION__;

        return null;
    }

    public function notifier(): ?Notifier
    {
        $this->calls[] = __FUNCTION__;

        return null;
    }

    public function launcher(): ?Launcher
    {
        $this->calls[] = __FUNCTION__;

        return null;
    }

    public function consumeModalBlockedMs(): float
    {
        $this->calls[] = __FUNCTION__;

        return 0.0;
    }

    public function waitEvents(float $timeoutMs): WakeReason
    {
        $this->calls[] = __FUNCTION__;

        return \array_shift($this->waitScript) ?? WakeReason::Quit;
    }

    /**
     * 让 `waitEvents()` 先按序返回这些原因，脚本空了照旧回 `Quit`。
     *
     * @param WakeReason ...$reasons
     */
    public function waitScript(WakeReason ...$reasons): self
    {
        $this->waitScript = \array_values($reasons);

        return $this;
    }

    public function pumpEvents(): int
    {
        $this->calls[] = __FUNCTION__;

        return 0;
    }

    public function imeCaret(int $windowHandle, ?array $rect): void
    {
        $this->calls[] = __FUNCTION__;
    }

    public function now(): float
    {
        $this->calls[] = __FUNCTION__;

        return $this->clock += 1.0;
    }

    public function configDir(): string
    {
        $this->calls[] = __FUNCTION__;

        return $this->configDir;
    }

    /**
     * @return list<string> 默认空 = 平台答不上来；测试可塞一段偏好来验协商
     */
    public function uiLanguages(): array
    {
        $this->calls[] = __FUNCTION__;

        return $this->languages;
    }

    /** @param list<string> $languages 模拟系统语言偏好（最想要的在前） */
    public function withUiLanguages(array $languages): self
    {
        $this->languages = $languages;

        return $this;
    }

    /**
     * 每次 new 一个新锁（模拟"另一个进程"）：同 id 的第二把会看到占用表已置位 ⇒ 非主。
     *
     * ★ `$supportsInstanceLock = false` 模拟"平台没接"（X11 / macOS 的现状），
     *   用来验 `SingleInstance::claim()` 的放行分支。
     */
    public function instanceLock(string $id): ?InstanceLock
    {
        $this->calls[] = __FUNCTION__;

        return $this->supportsInstanceLock ? new HeadlessInstanceLock($id) : null;
    }

    /** 模拟"平台没接单实例" */
    public function withoutInstanceLock(): self
    {
        $this->supportsInstanceLock = false;

        return $this;
    }

    /** 注入能力目录（单实例激活 mailbox 用） */
    public function withConfigDir(string $dir): self
    {
        $this->configDir = $dir;

        return $this;
    }
}
