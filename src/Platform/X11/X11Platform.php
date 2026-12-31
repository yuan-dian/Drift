<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

use Drift\Errors;
use Drift\Geometry\Axis;
use Drift\Input\CloseRequestedEvent;
use Drift\Input\FilesDroppedEvent;
use Drift\Input\ImeEvent;
use Drift\Input\ImePhase;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Input\PointerEvent;
use Drift\Input\ScrollEvent;
use Drift\Input\SemanticsExpandEvent;
use Drift\Input\SemanticsInvokeEvent;
use Drift\Input\SemanticsScrollEvent;
use Drift\Input\SemanticsSetValueEvent;
use Drift\Input\TrayActivatedEvent;
use Drift\Input\TrayActivation;
use Drift\Input\TrayMenuItemActivatedEvent;
use Drift\Input\ThemeChangedEvent;
use Drift\Input\WindowDeactivatedEvent;
use Drift\Platform\Clipboard;
use Drift\Platform\Dialog;
use Drift\Platform\ExitHookState;
use Drift\Platform\ExitReason;
use Drift\Platform\FileInstanceLock;
use Drift\Platform\InputSource;
use Drift\Platform\InstanceLock;
use Drift\Platform\Launcher;
use Drift\Platform\Notifier;
use Drift\Platform\Platform;
use Drift\Platform\PlatformHooks;
use Drift\Platform\ProfileDir;
use Drift\Platform\QueueInputSource;
use Drift\Platform\Screen;
use Drift\Platform\SurfaceProvider;
use Drift\Platform\Tray;
use Drift\Platform\WakeReason;
use Drift\Platform\WindowHost;
use Drift\Rendering\RenderBackend;

use function drift_x11_now_ms;
use function drift_x11_config_dir;
use function drift_x11_instance_activate;
use function drift_x11_ui_languages;
use function drift_x11_wait;

/**
 * X11 平台实现：装配六个子端口，把桥的命名事件翻译成框架类型。
 *
 * ★ 壳服务是助手子进程（xclip / zenity / yad / notify-send / xdg-open），助手缺失或
 *   桥函数缺失（纯 PHP 单测）时返回 null；屏幕枚举、全屏 / 置顶、单实例走桥。
 * @api platform
 */
final class X11Platform implements Platform
{
    private ?X11WindowHost $window = null;

    private ?X11PlatformHooks $hooks = null;

    /** @var array<int, QueueInputSource> */
    private array $inputs = [];

    /** @var array<int, X11SurfaceProvider> */
    private array $surfaces = [];

    /** 壳服务懒建：与 Win32Platform 同形，不支持的仍是 null */
    private ?X11Clipboard $clipboard = null;

    private ?X11Dialog $dialog = null;

    private ?X11Tray $tray = null;

    private ?X11Notifier $notifier = null;

    private ?X11Launcher $launcher = null;

    /** @var list<array<string, mixed>> */
    private array $pending = [];

    /** @param RenderBackend|null $renderer 光栅后端偏好，见 `RenderBackend::resolve()` */
    public function __construct(
        private readonly ?RenderBackend $renderer = null,
    ) {
    }

    public function hooks(): PlatformHooks
    {
        return $this->hooks ??= new X11PlatformHooks($this);
    }

    public function screen(int $windowHandle): Screen
    {
        return new X11Screen($this->displayHost(), $windowHandle);
    }

    public function window(): WindowHost
    {
        return $this->displayHost();
    }

    private function displayHost(): X11WindowHost
    {
        return $this->window ??= new X11WindowHost();
    }

    public function surface(int $windowHandle): ?SurfaceProvider
    {
        if ($windowHandle <= 0) {
            return null;
        }

        // 传同一个窗口宿主：表面创建时要现读客户区尺寸（attach 的同步首帧早于 resize 事件）。
        return $this->surfaces[$windowHandle] ??= new X11SurfaceProvider(
            $windowHandle,
            $this->displayHost(),
            $this->renderer,
        );
    }

    public function input(int $windowHandle): InputSource
    {
        return $this->inputOf($windowHandle);
    }

    /** `$windowHandle <= 0` = 应用级队列（无窗口归属：托盘 / 主题等），不回落主窗。 */
    private function inputOf(int $windowHandle): QueueInputSource
    {
        return $this->inputs[\max(0, $windowHandle)] ??= new QueueInputSource();
    }

    public function fatalBox(string $title, string $body): void
    {
        \fwrite(\STDERR, "[FATAL] {$title}: {$body}\n");
        if (X11FatalBox::available()) {
            X11FatalBox::show($title, $body);
        }
    }

    public function clipboard(): ?Clipboard
    {
        // xclip 桥在纯 PHP 单测里不存在函数，此时退回 null（与 Win32 的 M2 降级同口径）。
        // 真机 / AOT 工程里三个函数都在，返回实现、让 Ctrl+C/V/X 端到端可用。
        if (!\function_exists('drift_x11_clipboard_formats')) {
            return null;
        }
        return $this->clipboard ??= new X11Clipboard();
    }

    public function dialog(): ?Dialog
    {
        if (!X11Dialog::available()) {
            return null;
        }

        return $this->dialog ??= new X11Dialog();
    }

    public function tray(): ?Tray
    {
        if (!\function_exists('drift_x11_tray_watch') || !X11Tray::available()) {
            return null;
        }

        return $this->tray ??= new X11Tray();
    }

    public function notifier(): ?Notifier
    {
        if (!X11Notifier::available()) {
            return null;
        }

        return $this->notifier ??= new X11Notifier();
    }

    public function launcher(): ?Launcher
    {
        if (!X11Launcher::available()) {
            return null;
        }

        return $this->launcher ??= new X11Launcher();
    }

    public function consumeModalBlockedMs(): float
    {
        return $this->dialog?->consumeModalBlockedMs() ?? 0.0;
    }

    public function waitEvents(float $timeoutMs): WakeReason
    {
        $event = drift_x11_wait($timeoutMs);
        $type = (string) ($event['type'] ?? 'quit');

        if ($type === 'quit') {
            return WakeReason::Quit;
        }
        if ($type === 'timeout') {
            return WakeReason::Timeout;
        }
        if ($type === 'wake') {
            return WakeReason::Woken;
        }
        if ($type === 'exit-request') {
            // SIGTERM / SIGINT：桥只投递事件，询问应用与收尾交给 EventLoop / 退出钩子。
            ExitHookState::note(ExitReason::Signal);

            return WakeReason::Woken;
        }

        $this->pending[] = $event;

        return WakeReason::Message;
    }

    public function pumpEvents(): int
    {
        if ($this->pending === []) {
            return 0;
        }

        $pending = $this->pending;
        $this->pending = [];

        $count = 0;
        foreach ($pending as $event) {
            $count += $this->translate($event);
        }

        return $count;
    }

    private function translate(array $event): int
    {
        $type = (string) ($event['type'] ?? 'quit');
        if ($type === 'quit' || $type === 'noop' || $type === 'timer' || $type === 'dpi') {
            return 0;
        }
        $handle = (int) ($event['hwnd'] ?? 0);

        if ($type === 'a11y-invoke' || $type === 'a11y-expand' || $type === 'a11y-set-value' || $type === 'a11y-scroll') {
            $id = (int) ($event['id'] ?? 0);
            if ($id <= 0) {
                return 0;
            }
            if ($type === 'a11y-invoke') {
                $this->inputOf($handle)->push(new SemanticsInvokeEvent($id));
            } elseif ($type === 'a11y-expand') {
                $this->inputOf($handle)->push(new SemanticsExpandEvent($id, (bool) ($event['expand'] ?? false)));
            } elseif ($type === 'a11y-set-value') {
                $this->inputOf($handle)->push(new SemanticsSetValueEvent($id, (string) ($event['value'] ?? '')));
            } else {
                $parts = explode(',', (string) ($event['scroll'] ?? ''), 2);
                $this->inputOf($handle)->push(new SemanticsScrollEvent(
                    $id,
                    (float) ($parts[0] ?? -1.0),
                    (float) ($parts[1] ?? -1.0),
                ));
            }

            return 1;
        }

        if ($type === 'theme') {
            // 与 Win32 同口径：显式发 ThemeChangedEvent（带一次外观快照），
            // AppShell 据此换主题 + 全树重建；事件不进命中链/加速键。
            X11Appearance::invalidate();
            $appearance = $handle > 0
                ? $this->screen($handle)->appearance()
                : X11Appearance::current();
            $this->inputOf($handle)->push(new ThemeChangedEvent($appearance));

            return 1;
        }

        if ($type === 'resize') {
            $target = $handle > 0 ? $handle : ($this->displayHost()->handle() ?? 0);
            $provider = $this->surfaces[$target] ?? null;
            if ($provider !== null) {
                $provider->surface()->resize(
                    max(0, (int) ($event['w'] ?? 0)),
                    max(0, (int) ($event['h'] ?? 0)),
                    X11Dpr::of($target),
                );
            }

            return 0;
        }

        if ($type === 'tray') {
            // Linux 的 activation 语义由桌面环境决定（Electron 也这么收口）：
            // yad 只给一种激活，统一落 click，不冒充 double-click / context。
            $wire = $event['action'] ?? null;
            $action = \is_string($wire) ? TrayActivation::tryFrom($wire) : null;
            if ($action === null) {
                $shown = \is_string($wire) ? $wire : '(缺失)';
                Errors::report('未知托盘 action：' . $shown . '（桥与 TrayActivation 不同步）', Errors::DIAGNOSTIC);

                return 0;
            }
            $this->inputOf($handle)->push(new TrayActivatedEvent($action));

            return 1;
        }

        if ($type === 'tray-menu') {
            $id = $event['id'] ?? null;
            if (!\is_int($id) || $id < 0) {
                Errors::report('托盘菜单事件缺少合法 id（桥与平台不同步）', Errors::DIAGNOSTIC);

                return 0;
            }
            $this->inputOf($handle)->push(new TrayMenuItemActivatedEvent($id));

            return 1;
        }

        if ($type === 'close-requested') {
            $this->inputOf($handle)->push(new CloseRequestedEvent());

            return 1;
        }

        if ($type === 'deactivate') {
            // 窗口失焦（FocusOut 且是"真的切走"）：与 Win32Platform 同口径，
            // 收口进行中的指针手势（capture/gesture/drag），不动浮层。
            $this->inputOf($handle)->push(new WindowDeactivatedEvent());

            return 1;
        }

        if ($type === 'files-dropped') {
            $dpr = X11Dpr::of($handle);
            $this->inputOf($handle)->push(new FilesDroppedEvent(
                (string) ($event['paths'] ?? ''),
                (float) ((int) ($event['x'] ?? 0)) / $dpr,
                (float) ((int) ($event['y'] ?? 0)) / $dpr,
            ));

            return 1;
        }

        if ($type === 'wheel') {
            // 桥给的是 WHEEL_DELTA 倍数（一格 = 120），坐标除 dpr 转逻辑单位。
            $dpr = X11Dpr::of($handle);
            $this->inputOf($handle)->push(ScrollEvent::make(
                (float) ((int) ($event['x'] ?? 0)) / $dpr,
                (float) ((int) ($event['y'] ?? 0)) / $dpr,
                (float) ((int) ($event['delta'] ?? 0)) / 120.0,
                ($event['axis'] ?? '') === 'horizontal' ? Axis::Horizontal : Axis::Vertical,
            ));

            return 1;
        }

        if ($type === 'pointer') {
            $dpr = X11Dpr::of($handle);
            $this->inputOf($handle)->push(PointerEvent::fromBridge(
                (float) ((int) ($event['x'] ?? 0)) / $dpr,
                (float) ((int) ($event['y'] ?? 0)) / $dpr,
                (int) ($event['button'] ?? 0),
                (int) ($event['phase'] ?? 0),
                (bool) ($event['ctrl'] ?? false),
                (bool) ($event['alt'] ?? false),
                (bool) ($event['shift'] ?? false),
            ));

            return 1;
        }

        if ($type === 'key') {
            $name = (string) ($event['key'] ?? '');
            if ($name !== '') {
                $this->inputOf($handle)->push(KeyEvent::down(KeyChord::make(
                    $name,
                    (bool) ($event['ctrl'] ?? false),
                    (bool) ($event['alt'] ?? false),
                    (bool) ($event['shift'] ?? false),
                )));

                return 1;
            }
        }

        if ($type === 'ime') {
            // 偏移已是 UTF-8 字节（桥内把 XIM 的字符下标换完）。
            $phase = \is_string($event['phase'] ?? null) ? ImePhase::tryFrom($event['phase']) : null;
            if ($phase === null) {
                Errors::report('未知 IME phase（桥与 ImePhase 不同步）', Errors::DIAGNOSTIC);

                return 0;
            }
            $text = (string) ($event['text'] ?? '');
            $this->inputOf($handle)->push($phase === ImePhase::Commit
                ? ImeEvent::commit($text)
                : ImeEvent::preedit($text, (int) ($event['caret'] ?? 0), (int) ($event['selection'] ?? 0)));

            return 1;
        }

        if ($type === 'char') {
            // 文本输入走 character()：KeyEvent::character 用首字符做 chord、
            // 原文做 text —— TextField 的 TextKeymap 只看 isText()，加速键不看。
            $text = (string) ($event['text'] ?? '');
            if ($text !== '') {
                $this->inputOf($handle)->push(KeyEvent::character($text));

                return 1;
            }
        }

        return 0;
    }

    public function imeCaret(int $windowHandle, ?array $rect): void
    {
        // 把插入符矩形交给 XIM 定位候选窗并维持 XIC（可见时才建）；XIM 回调风格下预编辑串由框架画，position 回退仍由输入法自绘，surrounding/选区替换未接。
        if (!\function_exists('drift_x11_ime_set_caret')) {
            return;
        }
        if ($rect === null) {
            drift_x11_ime_set_caret($windowHandle, false, 0.0, 0.0, 0.0);

            return;
        }
        // 框架给逻辑像素，桥要屏幕像素（Platform::imeCaret 契约）。
        $dpr = X11Dpr::of($windowHandle);
        drift_x11_ime_set_caret(
            $windowHandle,
            true,
            (float) ($rect[0] ?? 0.0) * $dpr,
            (float) ($rect[1] ?? 0.0) * $dpr,
            (float) ($rect[2] ?? 0.0) * $dpr,
        );
    }

    public function now(): float
    {
        return drift_x11_now_ms();
    }

    public function configDir(): string
    {
        return ProfileDir::resolve(drift_x11_config_dir());
    }

    /**
     * @return list<string> 空数组 = 一个语言环境变量都没设（不是错误）
     *
     * ★ 读环境变量的是桥不是 PHP：`getenv` 被 `nano-hygiene` 编译期拒绝，
     *   而"用户想要什么语言"是平台事实，与配置目录同一个归属。
     */
    public function uiLanguages(): array
    {
        return drift_x11_ui_languages();
    }

    /**
     * `flock` 锁文件 + `_NET_ACTIVE_WINDOW` 前置；窗口未建好时由
     * {@see FileInstanceLock} 有界重试。
     */
    public function instanceLock(string $id): ?InstanceLock
    {
        if (!\function_exists('drift_x11_instance_activate')) {
            return null;
        }
        $dir = $this->configDir();
        if ($dir === '') {
            return null;
        }

        return FileInstanceLock::acquire(
            $id,
            $dir,
            static fn (int $pid): bool => drift_x11_instance_activate($pid),
        );
    }
}
