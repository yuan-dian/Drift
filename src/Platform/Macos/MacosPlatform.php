<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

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

use function drift_macos_config_dir;
use function drift_macos_fatal_box;
use function drift_macos_ime_set_caret;
use function drift_macos_now_ms;
use function drift_macos_ui_languages;
use function drift_macos_instance_activate;
use function drift_macos_wait;

/**
 * macOS 平台实现：装配六个子端口，把桥的命名事件翻译成框架类型。
 *
 * ★ 与 Win32Platform 同构：桥 ABI 一律物理像素，指针 / 滚轮坐标在这里除 dpr
 *   转逻辑单位，窗口几何的换算留在 {@see MacosWindowHost}（那里每个方法都要用）。
 * ★ 壳服务：clipboard / launcher / tray / dialog（`NSOpenPanel` / `NSAlert`）/ notifier
 *   （`UNUserNotificationCenter`）都是原生实现；桥函数缺失（纯 PHP 单测）才退回 null。
 * ★ 关闭链与 Win32 一致：`windowShouldClose:` 只在守卫置位时上报，销毁走
 *   `windowWillClose:` → `quit` 事件；X11 那条 `WM_DELETE_WINDOW` 恒上报的差异
 *   不搬过来。
 *
 * @api platform
 */
final class MacosPlatform implements Platform
{
    private ?MacosWindowHost $window = null;

    private ?MacosPlatformHooks $hooks = null;

    /** @var array<int, QueueInputSource> */
    private array $inputs = [];

    /** @var array<int, MacosSurfaceProvider> */
    private array $surfaces = [];

    /** 壳服务懒建：不支持的是 null，不拿空对象冒充 */
    private ?MacosClipboard $clipboard = null;

    private ?MacosLauncher $launcher = null;

    private ?MacosTray $tray = null;

    private ?MacosDialog $dialog = null;

    private ?MacosNotifier $notifier = null;

    /** @var list<array<string, mixed>> */
    private array $pending = [];

    /** @param RenderBackend|null $renderer 光栅后端偏好，见 `RenderBackend::resolve()` */
    public function __construct(
        private readonly ?RenderBackend $renderer = null,
    ) {
    }

    public function hooks(): PlatformHooks
    {
        return $this->hooks ??= new MacosPlatformHooks($this);
    }

    public function screen(int $windowHandle): Screen
    {
        return new MacosScreen($this->displayHost(), $windowHandle);
    }

    public function window(): WindowHost
    {
        return $this->displayHost();
    }

    private function displayHost(): MacosWindowHost
    {
        return $this->window ??= new MacosWindowHost();
    }

    public function surface(int $windowHandle): ?SurfaceProvider
    {
        if ($windowHandle <= 0) {
            return null;
        }

        // 传同一个窗口宿主：表面创建时要现读客户区尺寸（attach 的同步首帧早于 resize 事件）。
        return $this->surfaces[$windowHandle] ??= new MacosSurfaceProvider(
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
        // 桥有 NSAlert 版本；但走到这一步时渲染栈多半已经崩了，NSAlert 要的
        // 是一个活着的 AppKit —— 两件事互不担保，故先写 stderr 再尝试弹框。
        \fwrite(\STDERR, "[FATAL] {$title}: {$body}\n");

        if (\function_exists('drift_macos_fatal_box')) {
            drift_macos_fatal_box($title, $body, MacosDialog::systemButtonLabels()['ok']);
        }
    }

    public function clipboard(): ?Clipboard
    {
        // 桥函数缺失 = 纯 PHP 单测（没有 AOT 产物），退回 null 让调用方走降级。
        if (!\function_exists('drift_macos_clipboard_formats')) {
            return null;
        }

        return $this->clipboard ??= new MacosClipboard();
    }

    public function dialog(): ?Dialog
    {
        if (!\function_exists('drift_macos_open_file')) {
            return null;
        }

        return $this->dialog ??= new MacosDialog($this->displayHost());
    }

    public function tray(): ?Tray
    {
        // 桥函数缺失 = 纯 PHP 单测（没有 AOT 产物），退回 null 让调用方走降级。
        if (!\function_exists('drift_macos_tray_install')) {
            return null;
        }

        return $this->tray ??= new MacosTray();
    }

    public function notifier(): ?Notifier
    {
        if (!\function_exists('drift_macos_notify')) {
            return null;
        }

        return $this->notifier ??= new MacosNotifier();
    }

    public function launcher(): ?Launcher
    {
        if (!MacosLauncher::available()) {
            return null;
        }

        return $this->launcher ??= new MacosLauncher();
    }

    public function consumeModalBlockedMs(): float
    {
        return $this->dialog?->consumeModalBlockedMs() ?? 0.0;
    }

    public function waitEvents(float $timeoutMs): WakeReason
    {
        $event = drift_macos_wait($timeoutMs);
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
            // `applicationShouldTerminate` 已被桥取消并投递到这里；询问与收尾归 EventLoop。
            ExitHookState::note(ExitReason::ApplicationQuit);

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
            // 与 Win32 / X11 同口径：显式发 ThemeChangedEvent（带一次外观快照），
            // AppShell 据此换主题 + 全树重建；事件不进命中链/加速键。
            MacosAppearance::invalidate();
            $appearance = $handle > 0
                ? $this->screen($handle)->appearance()
                : MacosAppearance::current();
            $this->inputOf($handle)->push(new ThemeChangedEvent($appearance));

            return 1;
        }

        if ($type === 'resize') {
            // 桥给的 w/h 已是物理像素（点 × backing），与表面分配口径一致。
            $target = $handle > 0 ? $handle : ($this->displayHost()->handle() ?? 0);
            $provider = $this->surfaces[$target] ?? null;
            if ($provider !== null) {
                $provider->surface()->resize(
                    max(0, (int) ($event['w'] ?? 0)),
                    max(0, (int) ($event['h'] ?? 0)),
                    MacosDpr::of($target),
                );
            }

            return 0;
        }

        if ($type === 'tray') {
            // 与 Win32 同一 wire：bridge 的 action 字符串在此唯一解析点收敛成 enum。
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
            // 窗口失焦：与 Win32Platform 同口径，收口进行中的指针手势
            // （capture/gesture/drag），不动浮层。
            $this->inputOf($handle)->push(new WindowDeactivatedEvent());

            return 1;
        }

        if ($type === 'files-dropped') {
            $dpr = MacosDpr::of($handle);
            $this->inputOf($handle)->push(new FilesDroppedEvent(
                (string) ($event['paths'] ?? ''),
                (float) ((int) ($event['x'] ?? 0)) / $dpr,
                (float) ((int) ($event['y'] ?? 0)) / $dpr,
            ));

            return 1;
        }

        if ($type === 'wheel') {
            // 桥给的是 WHEEL_DELTA 倍数（一格 = 120），这里收成"格"；
            // 坐标除 dpr 转逻辑单位，轴与方向已由桥定好，PHP 只做归一化。
            $dpr = MacosDpr::of($handle);
            $this->inputOf($handle)->push(ScrollEvent::make(
                (float) ((int) ($event['x'] ?? 0)) / $dpr,
                (float) ((int) ($event['y'] ?? 0)) / $dpr,
                (float) ((int) ($event['delta'] ?? 0)) / 120.0,
                ($event['axis'] ?? '') === 'horizontal' ? Axis::Horizontal : Axis::Vertical,
            ));

            return 1;
        }

        if ($type === 'pointer') {
            // 桥给 phase（0=down 1=move 2=up 3=leave，与 PointerPhase 同值），
            // 坐标除 dpr 转逻辑单位 —— 与 Win32Platform 同口径。
            $dpr = MacosDpr::of($handle);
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
            if ($name === '') {
                return 0;
            }

            // ⌘↑/↓、⌥←/→ 在 macOS 上是文档两端与按词移动，统一在这里落成语义键位。
            $mapped = MacosKeymap::normalize(
                $name,
                (bool) ($event['ctrl'] ?? false),
                (bool) ($event['alt'] ?? false),
            );
            $this->inputOf($handle)->push(KeyEvent::down(KeyChord::make(
                $mapped['key'],
                $mapped['ctrl'],
                $mapped['alt'],
                (bool) ($event['shift'] ?? false),
                (bool) ($event['control'] ?? false),
            )));

            return 1;
        }

        if ($type === 'ime') {
            // 偏移已是 UTF-8 字节（桥内把 NSRange 的 UTF-16 下标换完）。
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
        // 候选窗位置交给 `DriftView` 的 `firstRectForCharacterRange:`；无插入符 = 不收候选窗。
        if (!\function_exists('drift_macos_ime_set_caret')) {
            return;
        }
        if ($rect === null) {
            drift_macos_ime_set_caret($windowHandle, false, 0.0, 0.0, 0.0);

            return;
        }
        // 框架给逻辑像素（点），macOS 的 AppKit 同样用点 —— 不再乘 dpr。
        drift_macos_ime_set_caret(
            $windowHandle,
            true,
            (float) ($rect[0] ?? 0.0),
            (float) ($rect[1] ?? 0.0),
            (float) ($rect[2] ?? 0.0),
        );
    }

    public function now(): float
    {
        return drift_macos_now_ms();
    }

    public function configDir(): string
    {
        // `~/Library/Application Support`，不含应用身份（与 X11 / Win32 同契约）。
        return ProfileDir::resolve(drift_macos_config_dir());
    }

    /**
     * @return list<string> 空数组 = 系统答不上来（不是错误）
     *
     * ★ 读语言偏好的是桥不是 PHP：`NSLocale.preferredLanguages` 是平台事实，
     *   与配置目录同一个归属。
     */
    public function uiLanguages(): array
    {
        return drift_macos_ui_languages();
    }

    /**
     * 文件锁 + `NSRunningApplication` 前置。`.app` 正常双击由 LaunchServices
     * 保证单实例，这里兜住裸可执行文件与 `open -n`。
     */
    public function instanceLock(string $id): ?InstanceLock
    {
        if (!\function_exists('drift_macos_instance_activate')) {
            return null;
        }
        $dir = $this->configDir();
        if ($dir === '') {
            return null;
        }

        return FileInstanceLock::acquire(
            $id,
            $dir,
            static fn (int $pid): bool => drift_macos_instance_activate($pid),
        );
    }
}
