<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 平台 = 能力端口的集合，不是上帝接口。五类必有子端口（`screen` / `window` / `surface` /
 * `input` / `hooks`）、五项可空壳服务、循环与时钟四项、进程级事实三项、`fatalBox` / `imeCaret`
 * 各一项 —— 共 19 个方法，方法集由 `PlatformContractTest` 钉住。
 * 新增平台 = 实现本接口 + 五类子端口；业务层只经 `Environment` 消费能力。
 * 窗口级能力一律句柄参数化（句柄即状态 key），不另造对象。
 *
 * @api platform
 */
interface Platform
{
    /**
     * 该窗口的 DPI / 视口 / 系统主题。
     * ★ 带 `$windowHandle`：scale() 是 per-monitor DPI、viewport() 是那个窗口客户区，
     *   两窗跨不同 DPI 屏时值不同；改动前读"最后建的窗"，多窗口下静默用错比例。
     * 返回对象不持状态，每次现读，无需缓存。
     */
    public function screen(int $windowHandle): Screen;

    /** 窗口生命周期与运行期控制（"生"与"活"分开） */
    public function window(): WindowHost;

    /**
     * 按窗口给出渲染表面；平台不支持渲染 ⇒ `null`。
     * @param int $windowHandle `window()->createWindow()` 给的不透明句柄
     */
    public function surface(int $windowHandle): ?SurfaceProvider;

    /**
     * 该窗口的原始事件队列。
     * ★ 带 `$windowHandle`：pumpEvents() 按事件自带 hwnd 投递、EventLoop 按窗口抽干；
     *   改动前只有一条队列，多窗口下两个应用会重复消费同一条事件。
     * ★ `$windowHandle = 0` = **应用级队列**（无窗口归属：托盘激活 / 托盘菜单 / 主题等），
     *   由 `EventLoop` 交给后台应用或首个窗口应用；不再回落主窗（零窗口后台循环要靠它收事件）。
     */
    public function input(int $windowHandle): InputSource;

    /**
     * Fatal 中止序列第 ② 步：弹一个原生错误框。
     * 走平台端口而非直调 MessageBoxW，是不破坏"平台名只出现在组合根"。
     * 它不依赖渲染栈 —— 渲染栈本身可能正是崩掉的那一环。
     */
    public function fatalBox(string $title, string $body): void;

    /** 壳服务：不支持 ⇒ `null`（调用方必须处理，不许当空操作吞掉） */
    public function clipboard(): ?Clipboard;

    public function dialog(): ?Dialog;

    public function tray(): ?Tray;

    /** 系统通知（一次性 OS 提醒）；不支持 ⇒ `null` */
    public function notifier(): ?Notifier;

    /**
     * 把 http(s) 地址交给系统默认处理器；不支持 ⇒ `null`（调用方必须处理）。
     *
     * ★ 不是 `Dialog` 的一部分：那是模态选文件并返回路径，这里是发射后不管。
     *   混在一起会让"选文件"和"开网页"共用一个端口，能力发现也说不清。
     */
    public function launcher(): ?Launcher;

    /**
     * 原生模态这段时间阻塞了循环多久（毫秒；读后即清）。
     * ★ 读后即清：调用方每轮读一次、交给 FrameClock::advance() 剔除；
     *   不清会把同一段模态时间反复剔除，把真卡顿也剔没了。无模态 ⇒ 0.0。
     */
    public function consumeModalBlockedMs(): float;

    /**
     * 等一条 OS 消息，最多 `$timeoutMs`，返回为什么醒。
     * `$timeoutMs` 三态：-1.0 无限等、0.0 只探、>0 等到点。
     * 本方法只取不派发：取到先暂存，pumpEvents() 才归一化投进 input()；派发了却不跑帧 = 队列涨、画面不动，不报错。
     * 不返回 bool —— 见 {@see WakeReason}。
     */
    public function waitEvents(float $timeoutMs): WakeReason;

    /**
     * 把这次唤醒带来的事件全部归一化并投给 input()，返回投出去的条数。
     * 非阻塞、不等。桌面只取一条、在此翻译；移动端只能 poll；唤醒被 wake() 打断时条数 0 是正常返回值。
     */
    public function pumpEvents(): int;

    /**
     * IME 光标上报。`null` = 无插入符；`[x, y, h]` = 逻辑像素窗口坐标。
     * 平台侧负责量化（× dpr）：框架永远给逻辑值。
     * 带 `$windowHandle`：插入符是线程级资源，"贴哪个窗口"必须由调用方指定。
     *
     * @internal 只有 `EventLoop` 调（应用侧给 `Application::imeCaretRect()`）
     */
    public function imeCaret(int $windowHandle, ?array $rect): void;

    /**
     * 单调毫秒时钟（帧时间戳的唯一来源）。
     * 必须单调：microtime() 会被系统时间调整 ⇒ 动画倒放。绝对原点无意义，只做减法。
     * 分辨率是契约：不能退回"秒/时钟中断级"时钟源（QPC 为 100ns 计数）。
     */
    public function now(): float;

    /**
     * 平台基础配置目录（Win32 `%APPDATA%` / X11 `$XDG_CONFIG_HOME`）。
     * ★ **不含应用身份**：框架名不进路径，多个第三方应用共用同一框架时不会互撞；
     *   应用身份由组合根声明一次，`WindowSet` 经 `AppPaths` 拼成 `<base>/<appname>/<file>`。
     * 每个平台都有，且不随窗口/表面/输入而变；"没有这个概念"用空字符串（消费者跳过持久化），不用 null。
     * getenv('APPDATA') 在 PHP 侧被禁 ⇒ 只能由平台实现回答。只给路径，不创建目录。
     * ★ 生效值可被 `DRIFT_PROFILE_DIR` 覆盖（{@see ProfileDir}，供探针 / 自检 / 多 profile
     *   隔离）；三端实现统一先过 `ProfileDir::resolve(native)`，覆盖后锁与 mailbox 随之隔离。
     */
    public function configDir(): string;

    /**
     * 用户想要的界面语言（BCP 47 标签，最想要的在前）。
     *
     * ★ **进程级**：与窗口无关，同一台机器上所有窗口共用一份偏好（对比 `screen()`
     *   是 per-window 的 DPI / 视口）。
     * ★ 空数组 = 平台答不上来，与"用户没偏好"同一处理（协商时都用应用默认）——
     *   不为它另开可空壳服务：一个 `?Xxx` 包装只为了区分两种导致同一结果的情况，
     *   等于给每个调用方多一个分支。
     * ★ 只回答"想要什么"，不回答"有哪些可挑"：可挑的那份是应用的（它有表）。
     *   挑选规则在 `Drift\Text\LocaleNegotiator`，平台不掺和。
     */
    public function uiLanguages(): array;

    /**
     * 单实例锁（进程级互斥 + 唤起已有实例）；平台没接 ⇒ `null`。
     *
     * ★ `$id` 是**应用身份**（组合根给），不是框架名：多个第三方应用共用同一框架
     *   时互不相撞 —— 与 `configDir()` 的两层模型同一条纪律。
     * ★ 只有**进程级**事实才进本接口（同 `uiLanguages()`）；窗口级能力一律句柄参数化。
     * ★ 平台没接时返回 `null` 而不是"永远拿得到的锁"：调用方据此跳过单实例检查
     *   （多开），而不是被一把假锁挡住启动。
     */
    public function instanceLock(string $id): ?InstanceLock;

    /**
     * 进程级静态钩子的装配端口（fatal box / resize pump）。
     * 由平台实现自己 new 并缓存，`WindowSet` 代管 install/release；
     * 组合根不直接碰，也不写平台判断。
     */
    public function hooks(): PlatformHooks;
}
