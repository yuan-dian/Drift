<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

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
use Drift\Input\ThemeChangedEvent;
use Drift\Input\TrayActivatedEvent;
use Drift\Input\TrayActivation;
use Drift\Input\TrayMenuItemActivatedEvent;
use Drift\Input\WindowDeactivatedEvent;
use Drift\Platform\Clipboard;
use Drift\Platform\Dialog;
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

use function drift_win_config_dir;
use function drift_win_ime_caret;
use function drift_win_message_box;
use function drift_win_now_ms;
use function drift_win_pump;
use function drift_win_ui_languages;
use function drift_win_wait;

/**
 * Win32 平台实现：只做两件别处做不了的事 —— 装配六个子端口（谁持有谁），
 * 以及把桥的命名事件翻译成框架类型（translate() 里的那张表）。其余一律转发。
 * @api platform
 */
final class Win32Platform implements Platform
{
    private ?Win32WindowHost $window = null;

    private ?Win32PlatformHooks $hooks = null;

    /**
     * 按窗口句柄缓存的事件队列。句柄就是 key：队列是有状态对象，窗口是它的天然归属。
     * @var array<int, QueueInputSource>
     */
    private array $inputs = [];

    private ?Win32Clipboard $clipboard = null;

    private ?Win32Dialog $dialog = null;

    private ?Win32Tray $tray = null;

    private ?Win32Notifier $notifier = null;

    private ?Win32Launcher $launcher = null;

    /** @var array<int, Win32SurfaceProvider> 按窗口句柄缓存（同一窗口只造一个表面） */
    private array $surfaces = [];

    /**
     * waitEvents() 取到、还没派发的原始桥事件，由 pumpEvents() 消费；桥一次只回一条关心的事件，故上限 1 条。
     * @var list<array<string, mixed>>
     */
    private array $pending = [];

    /**
     * fatalBox() 记下的模态阻塞时间（毫秒）—— consumeModalBlockedMs() 取走。
     * 对话框那一份在 Win32Dialog 上；这里只放 fatalBox() 自己的。读后即清是其契约。
     */
    private float $modalBlockedMs = 0.0;

    /**
     * @param RenderBackend|null $renderer `null` = 默认（Skia，无桥时降级 Soft）。
     *   归组合根：换后端是部署形态，不是运行期配置。
     */
    public function __construct(
        private readonly ?RenderBackend $renderer = null,
    ) {
    }

    public function hooks(): PlatformHooks
    {
        return $this->hooks ??= new Win32PlatformHooks($this);
    }

    public function screen(int $windowHandle): Screen
    {
        return new Win32Screen($this->displayHost(), $windowHandle);
    }

    public function window(): WindowHost
    {
        return $this->displayHost();
    }

    private function displayHost(): Win32WindowHost
    {
        return $this->window ??= new Win32WindowHost();
    }

    public function surface(int $windowHandle): ?SurfaceProvider
    {
        if ($windowHandle <= 0) {
            return null;   // 没建窗 / 建窗失败 ⇒ 类型层面的"没有表面"
        }

        return $this->surfaces[$windowHandle] ??= new Win32SurfaceProvider($windowHandle, $this->renderer);
    }

    public function input(int $windowHandle): InputSource
    {
        return $this->inputOf($windowHandle);
    }

    /**
     * 某条事件该投进哪条队列（translate() 用；input() 不用它）。
     * `$windowHandle <= 0` = 应用级队列（无窗口归属：托盘 / 主题等），不回落主窗；
     * 窗口事件按各自句柄投，多窗口防串扰。
     */
    private function inputOf(int $windowHandle): QueueInputSource
    {
        return $this->inputs[\max(0, $windowHandle)] ??= new QueueInputSource();
    }

    public function fatalBox(string $title, string $body): void
    {
        // ★ MessageBoxW 是原生模态（用户看多久它就开多久）；它走桥的 MessageBoxW
        //   而非渲染栈 —— 渲染栈本身可能正是崩掉的那一环。
        $startedNs = \hrtime(true);
        try {
            drift_win_message_box($title, $body);
        } finally {
            $this->modalBlockedMs += (float) (\hrtime(true) - $startedNs) / 1e6;
        }
    }

    public function consumeModalBlockedMs(): float
    {
        $blocked = $this->modalBlockedMs;
        $this->modalBlockedMs = 0.0;

        // 对话框的账在 Win32Dialog 上（谁跑的模态谁记账），这里只做汇总。
        $dialog = $this->dialog;
        if ($dialog instanceof Win32Dialog) {
            $blocked += $dialog->consumeModalBlockedMs();
        }

        return $blocked;
    }

    public function clipboard(): ?Clipboard
    {
        return $this->clipboard ??= new Win32Clipboard();
    }

    public function dialog(): ?Dialog
    {
        if ($this->dialog !== null) {
            return $this->dialog;
        }

        // 句柄在建窗前是 null，owner 必须每次现取 ⇒ 传窗口对象。
        // 本类造的是具体类，用 displayHost() 而非 window() 避免运行期才失败。
        $this->dialog = new Win32Dialog($this->displayHost());

        return $this->dialog;
    }

    public function tray(): ?Tray
    {
        return $this->tray ??= new Win32Tray();
    }

    public function notifier(): ?Notifier
    {
        return $this->notifier ??= new Win32Notifier();
    }

    public function launcher(): ?Launcher
    {
        return $this->launcher ??= new Win32Launcher();
    }

    /**
     * 等一条 OS 消息，最多 $timeoutMs；`< 0` = 无限等，返回为什么醒。
     * 超时用高精度可等待定时器（~1ms），不再用 `SetTimer` 的系统 tick（~15.6ms）——
     * 后者会把 16ms 请求落到 31ms，帧间隔只剩两档。
     */
    public function waitEvents(float $timeoutMs): WakeReason
    {
        $event = $timeoutMs >= 0.0
            ? drift_win_wait($timeoutMs)
            : drift_win_pump();

        $type = (string) ($event['type'] ?? 'quit');

        if ($type === 'quit') {
            return WakeReason::Quit;
        }

        if ($type === 'timeout') {
            return WakeReason::Timeout;
        }

        // 被 IO 线程叫醒：没有载荷，活在后端自己的完成队列里。
        // 不能落进下面的"暂存"分支 —— 那条路会把空事件压进 pending，下一轮再当"未知类型"丢掉。
        if ($type === 'wake') {
            return WakeReason::Woken;
        }

        // 只暂存，不派发：派发归 pumpEvents()。拆开是为了让"等"可被超时/唤醒打断无数次。
        $this->pending[] = $event;

        return WakeReason::Message;
    }

    /**
     * 把这轮唤醒取到的事件归一化并投给 input()，返回条数。
     * 先摘快照再翻译：翻译里会 push()，push 的实现不应被"正在遍历 pending"影响。
     */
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

    /**
     * 把一条原始桥事件翻译成框架类型并投出去，返回投进 input() 的条数。
     * 桥给的每条事件都带 hwnd，翻译结果投进该窗口的队列（多窗口防串扰）。
     * quit 在 waitEvents() 已变 WakeReason::Quit，这里防御性返回 0；
     * timer / dpi 无载荷，返回 0；其余按类型造对应事件。
     * ★ resize 必须同时喂表面：Screen::viewport() 读桥里已变的客户区尺寸，
     *   表面像素尺寸要显式 resize() 才跟上 ⇒ 漏掉会"窗口拉大后画面贴左上角、
     *   右边全白"，不报错。
     */
    private function translate(array $event): int
    {
        $type = (string) ($event['type'] ?? 'quit');

        if ($type === 'quit') {
            return 0;   // 见 `waitEvents()`：quit 不进 pending
        }

        // 归属窗口：桥给每条事件都带 hwnd，翻译结果要投进这个窗口的队列。
        // 缺字段 ⇒ 0 ⇒ 由 inputOf() 归主窗。
        $handle = (int) ($event['hwnd'] ?? 0);

        if ($type === 'resize') {
            $target = $handle;
            if ($target === 0) {
                $target = $this->displayHost()->handle() ?? 0;
            }
            $this->applyResize($target, (int) ($event['w'] ?? 0), (int) ($event['h'] ?? 0));

            return 0;
        }

        if ($type === 'timer' || $type === 'dpi') {
            // 两者都"没有载荷要翻译"，waitEvents() 的返回值就是信号本身。
            return 0;
        }

        if ($type === 'theme') {
            // 明暗 / HC / 系统色都在这一份快照里；事件侧不查、消费侧也不查。
            $this->inputOf($handle)->push(new ThemeChangedEvent(
                $this->screen($handle)->appearance()
            ));

            return 1;
        }

        if ($type === 'deactivate') {
            // WM_ACTIVATE 且 WA_INACTIVE：消费者收口指针手势（capturePointer 的释放路径）。
            // 只发失活、不发对称激活。
            $this->inputOf($handle)->push(new WindowDeactivatedEvent());

            return 1;
        }

        if ($type === 'tray') {
            // 桥的字符串在唯一入口解析；未知或缺失都说明 C++ 与 enum 漂移，报出来而不是当 click
            $wire = $event['action'] ?? null;
            $action = \is_string($wire) ? TrayActivation::tryFrom($wire) : null;
            if ($action === null) {
                $shown = \is_string($wire) ? $wire : '(缺失)';
                Errors::report('未知托盘 action：' . $shown . '（桥与 TrayActivation 不同步）', Errors::DIAGNOSTIC);

                return 0;
            }
            // 托盘是应用级（无窗口归属）：按主窗队列投递（`hwnd = 0` 回落主窗）
            $this->inputOf($handle)->push(new TrayActivatedEvent($action));

            return 1;
        }

        if ($type === 'tray-menu') {
            // 菜单项 id（`setMenu()` 下发时自带）：非负整数，否则说明桥与平台不同步
            $id = $event['id'] ?? null;
            if (!\is_int($id) || $id < 0) {
                Errors::report('托盘菜单事件缺少合法 id（桥与平台不同步）', Errors::DIAGNOSTIC);

                return 0;
            }
            $this->inputOf($handle)->push(new TrayMenuItemActivatedEvent($id));

            return 1;
        }

        if ($type === 'close-requested') {
            // 只有声明了守卫的窗口才会走到这里。它进 input() 队列而不是当场问应用：
            // 关闭的决策要在帧边界做（典型实现是弹模态确认框），在 WndProc 里问就是消息泵重入。
            $this->inputOf($handle)->push(new CloseRequestedEvent());

            return 1;
        }

        if ($type === 'files-dropped') {
            // 桥给 '\n' 分隔的多路径原始串 + 客户区物理坐标（除 dpr 转逻辑）。
            $dpr = Dpr::of($handle);
            $this->inputOf($handle)->push(new FilesDroppedEvent(
                (string) ($event['paths'] ?? ''),
                (float) ((int) ($event['x'] ?? 0)) / $dpr,
                (float) ((int) ($event['y'] ?? 0)) / $dpr,
            ));

            return 1;
        }

        $input = $this->inputOf($handle);

        if ($type === 'a11y-invoke') {
            // 在壳里一次 PHP 都不进（WndProc 只入队 + 叫醒泵）。
            // id ≤ 0 = 坏载荷（不该发生）⇒ 不投事件、返回 0：泵的职责是"处理完这条消息"。
            $id = (int) ($event['id'] ?? 0);
            if ($id > 0) {
                $input->push(new SemanticsInvokeEvent($id));

                return 1;
            }

            return 0;
        }

        if ($type === 'a11y-expand') {
            // §65：`Expand()` / `Collapse()` 带方向（不是 toggle）。
            $id = (int) ($event['id'] ?? 0);
            if ($id > 0) {
                $input->push(new SemanticsExpandEvent($id, (bool) ($event['expand'] ?? false)));

                return 1;
            }

            return 0;
        }

        if ($type === 'a11y-set-value') {
            // 载荷是字符串（数值型已由壳 %.17g 格式化）。
            $id = (int) ($event['id'] ?? 0);
            if ($id > 0) {
                $input->push(new SemanticsSetValueEvent($id, (string) ($event['value'] ?? '')));

                return 1;
            }

            return 0;
        }

        if ($type === 'a11y-scroll') {
            // 载荷是 "h,v" 两轴目标百分比（-1 = 该轴不动）。
            $id = (int) ($event['id'] ?? 0);
            if ($id > 0) {
                $parts = explode(',', (string) ($event['scroll'] ?? ''), 2);
                $input->push(new SemanticsScrollEvent(
                    $id,
                    (float) ($parts[0] ?? -1.0),
                    (float) ($parts[1] ?? -1.0),
                ));

                return 1;
            }

            return 0;
        }

        if ($type === 'pointer') {
            // 桥给 phase（0=down 1=move 2=up 3=leave，与 PointerPhase 同值），坐标除 dpr 转逻辑单位。
            $dpr = Dpr::of($handle);
            $input->push(PointerEvent::fromBridge(
                (float) ((int) ($event['x'] ?? 0)) / $dpr,
                (float) ((int) ($event['y'] ?? 0)) / $dpr,
                (int) ($event['button'] ?? 0),
                (int) ($event['phase'] ?? 0),
                // 修饰键：壳从 GetKeyState 读三个位再拆成布尔。
                // 缺了它 Ctrl/Shift+点击在 Input 层无法表达 ⇒ 表格多选退化成"点一下切换"。
                (bool) ($event['ctrl'] ?? false),
                (bool) ($event['alt'] ?? false),
                (bool) ($event['shift'] ?? false),
            ));

            return 1;
        }

        if ($type === 'wheel') {
            // 坐标除 dpr 转逻辑单位；delta 是桥给的原始 WHEEL_DELTA 倍数（一格 = 120），这里收成"格"。
            // axis 缺省 = 纵向（壳只在横向时才发该字段）。
            $dpr = Dpr::of($handle);
            $input->push(ScrollEvent::make(
                (float) ((int) ($event['x'] ?? 0)) / $dpr,
                (float) ((int) ($event['y'] ?? 0)) / $dpr,
                (float) ((int) ($event['delta'] ?? 0)) / 120.0,
                ($event['axis'] ?? '') === 'horizontal' ? Axis::Horizontal : Axis::Vertical,
            ));

            return 1;
        }

        if ($type === 'key') {
            $name = (string) ($event['key'] ?? '');
            if ($name !== '') {
                $input->push(KeyEvent::down(KeyChord::make(
                    $name,
                    (bool) ($event['ctrl'] ?? false),
                    (bool) ($event['alt'] ?? false),
                    (bool) ($event['shift'] ?? false),
                )));

                return 1;
            }

            return 0;
        }

        if ($type === 'ime') {
            // 偏移已是 UTF-8 字节（桥内把 UTF-16 码元下标换完）。
            $phase = \is_string($event['phase'] ?? null) ? ImePhase::tryFrom($event['phase']) : null;
            if ($phase === null) {
                Errors::report('未知 IME phase（桥与 ImePhase 不同步）', Errors::DIAGNOSTIC);

                return 0;
            }
            $text = (string) ($event['text'] ?? '');
            $input->push($phase === ImePhase::Commit
                ? ImeEvent::commit($text)
                : ImeEvent::preedit($text, (int) ($event['caret'] ?? 0), (int) ($event['selection'] ?? 0)));

            return 1;
        }

        if ($type === 'char') {
            $text = (string) ($event['text'] ?? '');
            if ($text !== '') {
                $input->push(KeyEvent::character($text));

                return 1;
            }

            return 0;
        }

        return 0;
    }

    public function now(): float
    {
        return drift_win_now_ms();
    }

    /**
     * 平台基础配置目录 —— %APPDATA%，壳只给路径不创建。
     * 不含应用身份；应用名由组合根声明，`WindowSet` 经 `AppPaths` 拼入。
     * 空字符串 = 平台答不出来（SHGetKnownFolderPath 失败：极少见）⇒
     *   WindowStateStore 静默跳过持久化，不是静默崩在别处。
     */
    public function configDir(): string
    {
        return ProfileDir::resolve(drift_win_config_dir());
    }

    /** @return list<string> 空数组 = 精简版系统没装语言包（不是错误） */
    public function uiLanguages(): array
    {
        return drift_win_ui_languages();
    }

    /**
     * 不缓存锁对象：唯一真相在壳里（`g_instances` 按 id 幂等，重复 acquire 不会
     * 把自己判成"已有实例"）。PHP 侧再存一份，`release()` 之后就会与壳不同步 ——
     * `isPrimary()` 报旧值，而锁其实已经没了。
     */
    public function instanceLock(string $id): ?InstanceLock
    {
        // 命名 mutex 不走文件路径：profile 覆盖时把基础目录哈希进锁 id，
        // 隔离 profile 的探针/实例不与真实用户实例抢同一把锁。
        return new Win32InstanceLock(ProfileDir::lockId($id, $this->configDir()));
    }

    public function imeCaret(int $windowHandle, ?array $rect): void
    {
        // 空 = 无插入符（(-1,-1,0) 是 C++ 侧的哨兵值）。
        if ($rect === null) {
            drift_win_ime_caret($windowHandle, -1.0, -1.0, 0.0);
            return;
        }

        [$x, $y, $h] = $rect;
        // 用该窗口的 DPI（不是最后建的窗的 scale）：跨 DPI 屏用错会按错误比例放候选框。
        $scale = Dpr::of($windowHandle);
        drift_win_ime_caret(
            $windowHandle,
            (float)$x * $scale,
            (float)$y * $scale,
            (float)$h * $scale,
        );
    }

    /**
     * 把客户区的物理尺寸交给表面（唯一一次量化）。
     * @param int $windowHandle 这条 resize 来自哪个窗口
     */
    private function applyResize(int $windowHandle, int $width, int $height): void
    {
        if ($windowHandle === 0 || $width <= 0 || $height <= 0) {
            return;
        }

        $provider = $this->surfaces[$windowHandle] ?? null;
        if ($provider === null) {
            return;   // 表面还没被 `attach()` 要过 ⇒ 等它来时 `resize()` 会带上尺寸
        }

        $provider->surface()->resize($width, $height, Dpr::of($windowHandle));
    }
}
