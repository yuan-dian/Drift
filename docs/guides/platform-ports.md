# 平台能力端口

> 本篇解决：框架怎样通过 `Platform` 端口集合拿到窗口、表面、事件、DPI、主题与壳服务，Win32、X11 与 macOS 三侧壳在边界上各承担什么，以及哪些"没有"必须被显式处理。

`Platform` 是**能力端口的集合**，不是上帝接口：平台实现的选择收在框架 `PlatformFactory::create()` 一处，应用组合根只写它、不认识平台名，`src/` 其余部分只依赖端口。窗口级能力一律用不透明句柄参数化，有两套"指定窗口"的写法能力相同，多一层状态对象只会增加歧义；有状态的服务由平台按句柄缓存，句柄就是状态 key。

## 速览

- 三端共用一套端口；平台名只出现在 `PlatformFactory`，窗口级能力靠句柄参数化。
- 时间、主题、DPI、剪贴板、托盘、IME 都走端口；平台不支持就返回 `null` 或空，绝不伪造。
- Win32 最完整；X11 缺 Wayland / per-monitor DPI，macOS 缺材质，两端真机读屏未验。

## 平台现状

| 平台 | 状态 | 构建 / 验收入口 |
|---|---|---|
| Win32 x64 | 完整桌面实现 | `drift-build`（增量）+ `probe-window`；发版用 `--full` |
| Linux x64（X11） | 已过公开 CI 端到端门，桌面窗口能力齐全 | `bash probes/linux_x11/build.sh`（Xvfb + fluxbox + xclip + yad + Linux Skia `.a`） |
| macOS arm64（AppKit） | 已过编译 + 真窗口探针门（**未做人工真机验收，不作为稳定平台承诺**） | `bash probes/macos_apple/build.sh`（clang + Objective-C++ + macOS Skia `.a`）+ `probes/macos_apple/app-gate.sh`（hello 编译可达性）；CI 见 `macos-build.yml` |

## 能力支持矩阵

<!-- platform-matrix:start -->

三态口径：

- **支持**：原生实现符合端口契约；
- **退化**：可用但有明确让步——依赖外部助手、能力子集或运行时条件（括号注记）；
- **不支持**：显式 no-op，或端口恒 `null` / 空。

括号里的「真机未验」是验证状态，不改变三态。

| 能力 | Win32 x64 | Linux x64（X11） | macOS arm64（AppKit） | 端口 |
|---|---|---|---|---|
| 窗口生命周期（建 / 显 / 隐 / 聚焦 / 关闭守卫 / 销毁） | 支持 | 支持 | 支持 | `Platform::window()` |
| 全屏 / 最大化 / 最小化 / 置顶 | 支持 | 支持（依赖窗口管理器配合） | 支持 | `WindowHost::setFullscreen()` |
| 无边框与顶条拖动 | 支持 | 支持（EWMH `_NET_WM_MOVERESIZE`） | 支持 | `WindowHost::setFrameless()` |
| 标题 / 最小尺寸 / 窗口位置 | 支持 | 支持 | 支持 | `WindowHost::place()` |
| 多显示器枚举与工作区 | 支持（含每屏缩放与可用区） | 支持（含逐屏工作区） | 支持 | `Screen::monitors()` |
| DPI 缩放 | 支持（per-monitor） | 退化（每屏一值 `Xft.dpi`） | 支持（per-window） | `Screen::scale()` |
| 刷新率 | 支持（`EnumDisplaySettingsW`） | 支持（RandR CRTC 估算） | 支持（可变刷新回退 `maximumFramesPerSecond`） | `Screen::refreshRate()` |
| 系统主题跟随 | 支持（`WM_SETTINGCHANGE`） | 支持（XSettings 每 250ms 轮询 + 环境变量兜底） | 支持（`effectiveAppearance` + 通知） | `Screen::systemTheme()` |
| 高对比度与系统色 | 支持 | 退化（HC 用兜底配色，无系统色） | 支持（HC 读语义色） | `Screen::appearance()` |
| 多格式剪贴板 | 支持（`CF_UNICODETEXT` + `CF_HTML`） | 退化（`TARGETS` 读多格式，写仅 `text/plain`） | 支持（`NSPasteboard` String / HTML） | `Platform::clipboard()` |
| 原生对话框 | 支持 | 退化（zenity / yad 外部进程，缺则 `null`） | 支持（`NSOpenPanel` / `NSSavePanel` / `NSAlert`） | `Platform::dialog()` |
| 托盘与托盘菜单 | 支持（`Shell_NotifyIconW` + 原生菜单） | 退化（yad + XEmbed 宿主依赖） | 支持（`NSStatusItem` + `NSMenu`） | `Platform::tray()` |
| 系统通知 | 支持（`NIF_INFO` 气泡） | 退化（`notify-send`，缺则 `null`） | 退化（`UNUserNotificationCenter`，需 bundle id，裸可执行返回 `false`） | `Platform::notifier()` |
| 外部打开 URL | 支持 | 退化（`xdg-open`，缺则 `null`） | 支持（`NSWorkspace`） | `Platform::launcher()` |
| IME 组字与提交 | 支持（真机已验） | 退化（XIM；无输入法服务器退回键位表） | 支持（真机未验） | `Platform::imeCaret()` |
| 无障碍语义桥 | 支持（UIA，真机未验） | 支持（AT-SPI，真机未验） | 支持（NSAccessibility，真机未验） | `WindowHost::pushSemantics()` |
| 读屏实时播报（live region） | 支持（UIA Notification，真机未验） | 支持（AT-SPI Announcement，真机未验） | 支持（NSAccessibility AnnouncementRequested，真机未验） | `WindowHost::announce()` |
| 文件拖放 | 支持（`WM_DROPFILES`） | 支持（XDND v5，未真机） | 支持（`NSDraggingDestination`，未真机） | `InputSource` |
| 单实例与激活载荷 | 支持 | 支持（`flock` + 能力目录 mailbox） | 支持（`flock` + `NSRunningApplication`） | `Platform::instanceLock()` |
| 应用级原生菜单栏 | 不支持（仅托盘菜单） | 不支持（仅托盘菜单） | 不支持（仅 AppKit 默认应用菜单） | — |
| 全局快捷键（应用失焦时生效） | 不支持（应用内 `AcceleratorTable` 只在窗口聚焦时生效） | 不支持（应用内 `AcceleratorTable` 只在窗口聚焦时生效） | 不支持（应用内 `AcceleratorTable` 只在窗口聚焦时生效） | — |
| 应用链接 / 文件关联（deep link） | 不支持（单实例可带激活载荷，不解析协议 URL） | 不支持（单实例可带激活载荷，不解析协议 URL） | 不支持（单实例可带激活载荷，不解析协议 URL） | — |
| 窗口材质（透明 / 模糊 / 圆角） | 支持（按 `materialCapabilities()` 能力位，Win10/11 有差） | 不支持（no-op，能力位 0） | 不支持（no-op，能力位 0） | `WindowHost::applyMaterial()` |
| 光标形状 | 支持 | 支持（标准 cursor font） | 退化（`Wait` 回落箭头） | `WindowHost::setCursor()` |
| 系统语言 | 支持 | 支持 | 支持 | `Platform::uiLanguages()` |
| 致命错误框 | 支持（`MessageBoxW`） | 退化（先写 stderr，有 zenity / xmessage 才弹） | 支持（先写 stderr，`NSAlert` 可选） | `Platform::fatalBox()` |
| 触控 / 笔输入 | 不支持（未实现） | 不支持（未实现） | 不支持（未实现） | — |
| 零窗口后台循环（托盘常驻） | 支持 | 支持 | 支持 | `WindowSet::background()` |

<!-- platform-matrix:end -->

## 桌面整合边界口径

原生菜单栏、全局快捷键与应用链接尚未接入（矩阵里三端都是「不支持」）；实现时沿用同一套边界值，不另起口径。这些常数是三端实现的共同约束，也是将来端口化时测试要覆盖的边界（已有的拖放 / 窗口几何等能力以现有实现与端口契约为准，不并入本表）：

| 能力 | 边界 |
|---|---|
| 应用级菜单 | 一个窗口一次只显示一组菜单，最多 16 项；预设名与标题非空，标题不含 NUL；项 `id` 形如 `^[a-z][a-z0-9_.-]{0,63}$`，`label` 非空、≤ 256 字节、不含 NUL；空字符串表示移除菜单；只允许主窗口设置 |
| 全局快捷键 | 单应用至多一个全局快捷键；具体键位在落地裁决里选定，不得与 A303 已禁的 `Ctrl+Alt`（AltGr 同形）冲突；默认关闭，只允许主窗口注册；被系统或其他应用占用时返回失败而不抛异常；Wayland 等不支持原生全局热键的平台按退化处理；主窗口关闭时释放 |
| 应用链接（deep link） | scheme 形如 `^[a-z][a-z0-9+.-]{1,31}$`，禁止 `http` / `https` / `file` / `data` / `javascript`；只接受 `scheme://` 前缀、可见 ASCII、≤ 2048 字节的 URL；队列 ≤ 16 条，取走即删；框架不改系统默认关联，协议注册由安装包或应用配置（Linux `x-scheme-handler` + `%u`、Windows URL Protocol + 带引号的 `%1`、macOS `CFBundleURLTypes`） |

## 平台细节

> 矩阵只给三态；各平台已接能力与已知缺口的展开备注看下表。

| 平台 | 已知缺口与实现细节 |
|---|---|
| Win32 x64 | 触控 / 笔未做；`tray()` / `notifier()` 已接（`Shell_NotifyIconW`；回调走 `NOTIFYICON_VERSION_4`，Explorer 重启按 `TaskbarCreated` 重加图标；通知走 `NIF_INFO` 气泡，未装托盘时自动补默认图标；托盘右键菜单 `Tray::setMenu()` 走原生 `TrackPopupMenuEx`，设了菜单后右键不再发 `context`）；`Screen::monitors()` 已接（含每屏缩放与可用区） |
| Linux x64（X11） | 无 Wayland / per-monitor DPI（每屏一值）；AT-SPI 语义桥已接（dlopen libdbus，真机未验）；IME 走 XIM（回调风格由框架画预编辑串，position 回退系统自绘，提交串已接；surrounding / 选区替换未接）；单实例激活载荷走能力目录 mailbox；全屏 / 置顶 / 单实例锁 / 显示器枚举（含逐屏工作区）/ XDND 文件拖放已接并经门探针验（单实例的跨进程唤起与拖放未真机验证）；系统色靠 HC 兜底配色；材质空实现；剪贴板经 `TARGETS` 枚举可读多格式、写仅 `text/plain`，对话框/托盘/打开地址/系统通知分别依赖 zenity 或 yad、托盘宿主、xdg-open、notify-send（缺失时 `notifier()` 为 `null`）；`fatalBox()` 先写 stderr，有 zenity/xmessage 时再弹助手；托盘右键菜单已接（`Tray::setMenu()` 走 yad 原生菜单 + 桥内 FIFO 回灌；仍是 XEmbed/GtkStatusIcon，无 XEmbed 宿主的桌面不保证图标出现） |
| macOS arm64（AppKit） | 键位已收口 ⌘/⌃ 分离、方向键名、`⌘←/→` 行首行尾与 `⌥` 特殊字符、`⌃` Emacs 键、编辑动作走 `TextIntent`；`⌃Y` 未接（kill ring）；菜单快捷键按平台显示；渲染已接 Skia CPU 光栅（`CanvasSurface` + `MacosPresenter` 直读 Skia 位图指针，省掉逐像素 swizzle 与 PHP 字符串；桥内每窗持久帧缓冲、`view.image` 直接引用它不复制，局部帧只拷损伤行 + `setNeedsDisplayInRect:`（A317，真机未验）；不做 Metal 直贴，deps 包未开 Ganesh）；`dialog()` 走同步 `NSOpenPanel` / `NSSavePanel` / `NSAlert`（`runModal`，模态时长入 `consumeModalBlockedMs()`）；`notifier()` 走 `UNUserNotificationCenter`（需 bundle id，裸可执行文件 `notify()` 返回 `false`）；`tray()` 已接 `NSStatusItem + NSMenu` 原生托盘与右键菜单，与 Win32 / X11 共用五键 IR（含框架分配的 `id`）与 `tray` / `tray-menu` 事件；`instanceLock()` 走 `flock` 文件锁 + `NSRunningApplication` 唤起；全屏保存 / 恢复 styleMask 与 frame（`NSApp.presentationOptions` 按窗口引用计数）而非 `toggleFullScreen:`（避免嵌套 runloop）；置顶走 `NSFloatingWindowLevel`；`Screen::monitors()` 读 `NSScreen.screens`；文件拖放走 `NSDraggingDestination`（`text/uri-list` 等价的文件 URL，客户区物理坐标）；IME 的 preedit / commit 已接（`NSTextInputClient` + `firstRectForCharacterRange:`），surrounding / 替换范围未接；`imeCaret()` 已接；`NSAccessibility` 语义桥已接（代理元素，真机未验）；材质空实现；`Wait` 光标回落箭头（macOS 无公开的 busy 光标 API） |

## 光栅后端怎么选

后端由组合根显式决定，不读环境变量。`Drift\Rendering\RenderBackend` 是公开 enum，
经 `Drift\Platform\PlatformFactory::create()` 的尾参传入：

```php
use Drift\Platform\PlatformFactory;
use Drift\Rendering\RenderBackend;

PlatformFactory::create();                     // 默认 Skia；无桥时自动 Soft
PlatformFactory::create(RenderBackend::Soft);  // 确定性软光栅（golden / conformance）
PlatformFactory::create(RenderBackend::Skia);  // 强制 Skia；无桥时降级 Soft
```

`SurfaceProvider` 按平台装配 `CanvasSurface`（生命周期）+ `Win32Presenter` / `X11Presenter` / `MacosPresenter`（贴屏）。三平台的 Skia 都走直读位图指针的快路，软光栅才走 RGBA。解析后的后端由 `CanvasSurface::backend()` 回答，供探针与诊断；它不是运行期配置。

## 端口集合与"没有"的三种写法

每平台必有的五类子端口（+ `fatalBox` / `hooks`）：

- `screen($windowHandle)`：`Screen`，给该窗口的 DPI / 视口 / 系统主题 / 刷新率，每次现读、不缓存。
- `window()`：`WindowHost`，管窗口"生"与"活"——`createWindow()` 给句柄，`show()` / `hide()` / `focus()` 管可见与置前，`close()` 是请求（`PostMessageW(WM_CLOSE)`，可被应用拒绝），`destroy()` 才是执行。
- `surface($windowHandle)`：`?SurfaceProvider`，渲染表面提供者。
- `input($windowHandle)`：`InputSource`，该窗口的原始事件队列。
- `hooks()`：`PlatformHooks`，进程级静态钩子（fatal box / resize pump）的装配口，由 `WindowSet` 代管安装与卸载。
- `fatalBox($title, $body)`：不依赖渲染栈的原生错误框（渲染栈本身可能正是崩掉的那一环）。

循环三入口：`waitEvents($timeoutMs)` 只取不派发，`pumpEvents()` 把这次唤醒带来的事件归一化投给 `input()`，`now()` 是单调毫秒时钟（帧时间戳唯一来源，绝不能用会被系统调时的 `microtime()`）。

"没有"在这里有三种互不相同的写法，调用方必须分清：

| 写法 | 语义 | 调用方该做什么 |
|---|---|---|
| 壳服务返回 `null` | `dialog()` / `tray()` / `launcher()` / `notifier()` 会返回它，**三种成因要分开**：平台整个没接（`HeadlessPlatform`）、平台接了但外部依赖不在（X11 的托盘宿主 / zenity / yad / notify-send / xdg-open）。`clipboard()` 在 Win32 / X11 / macOS 三边都已实现；Win32 的 `dialog()` / `tray()` / `notifier()` 已由原生 API 实现；macOS 的 `dialog()` / `tray()` / `notifier()` 均按桥函数是否存在懒建 | 必须处理，不能当空操作吞掉；**也别按平台名硬编码"有没有托盘"** —— 同一个 `tray()` 在不同平台的返回值含义不同 |
| `surface()` 返回 `null` | 平台**没有渲染能力** | 与"provider 在、但表面还没 resize"分开；后者是第二种状态 |
| 值域里的哨兵 | `configDir()` 空串 = 没有这个概念；`uiLanguages()` 空数组 = 平台答不上来（与"用户没偏好"同一处理）；`position()` 为 `null` = 最小化、位置不可信；`imeCaret()` 为 `null` = 无插入符；`waitEvents` 的 `-1 / 0 / >0` = 无限等 / 只探 / 等到点 | 消费者跳过对应能力，不要报成错误 |

`configDir()` 只给**平台基础目录**（Win32 `%APPDATA%` / X11 `$XDG_CONFIG_HOME`），不含应用身份——框架名不进用户目录，多个 Drift 应用不会互撞。组合根把应用名交给 `WindowSet`，框架经 `AppPaths` 拼出 `<base>/<app>/window.state`；单实例激活载荷也放在同一应用身份目录，读完即删；分隔符按平台自动处理。这个两层模型与 Qt 的 `setApplicationName()`、Electron 的 `package.json` `name`、Tauri 的 `bundleIdentifier` 一致。整个基础目录可被 `DRIFT_PROFILE_DIR` 代换（A310）：设了非空路径后所有状态与单实例锁都落到该 profile 下，探针/自检/多 profile 用它隔离，普通启动不设则行为不变。

`uiLanguages()` 是第二个**进程级**查询（同样不收句柄）：BCP 47 列表、用户最想要的在前。它不返回壳服务也不返回 `?Locale` —— 是平台事实，不是策略；挑哪门语言由应用在组合根协商（`LocaleNegotiator`，见 [文本、主题与字体](./text-and-theme.md#系统语言从哪来)）。

`SurfaceProvider::surface()` 对同一 provider 反复调用返回**同一个** `RenderSurface` 实例；应用持 surface，每帧 `beginFrame()` / `endFrame()`。**渲染对象树不认识 surface**：测试里手搓一个 `RasterCanvas` 就能跑完整布局 + 绘制。这层间接是为了让"换绘制后端"不必先改平台接口。

## 壳的职责：Win32 / X11 / macOS

壳（C++ 侧）负责 OS 侧那一段：建窗与销毁、消息泵与唤醒窗、原生剪贴板 / 对话框 / 托盘 / 系统通知、DPI 或缩放信号、系统主题信号，以及把桥函数暴露成稳定的 ABI。PHP 侧只通过 `Platform` 端口发命令、收事件。两侧的实现边界不同，但端口形状不变：

- **Win32**：`PostMessageW` 唤醒、`HWND` 句柄、`WM_SETTINGCHANGE` 主题、`PER_MONITOR_AWARE_V2` DPI、UIA 语义树；对话框与托盘是原生通道，剪贴板走系统 API。
- **X11**：`XConnectionNumber` + `poll()` 唤醒、窗口句柄为 `Window`、X11 selection 由独立 `xclip` 进程持有（桥内自实现会在同一 connection 上自死锁）；按 `TARGETS` 枚举可用 MIME、`formats()` / `has()` / `read()` 读 `text/plain` 与 `text/html`，写只 `text/plain`（xclip 一次只当一个 target 的 owner）。系统外观读 XSettings owner（`_XSETTINGS_S0`）并用环境变量兜底，变化吐 `theme` 事件推 `ThemeChangedEvent`；DPI 读 `Xft.dpi`（每屏一值）；光标走标准 cursor font，无边框走 Motif hints、拖拽走 EWMH `_NET_WM_MOVERESIZE`。显示器经 `dlopen` 调 RandR 1.5 `XRRGetMonitors`，退 Xinerama 再退 root 单屏；工作区逐屏扣面板 strut（`_NET_WM_STRUT_PARTIAL`），无 strut 退 `_NET_WORKAREA` 与每屏求交，都没有才等于 bounds；全屏 / 置顶走 EWMH `_NET_WM_STATE_*`；单实例用 `flock` 文件锁，唤起按 `_NET_CLIENT_LIST` + `_NET_WM_PID` 找窗发 `_NET_ACTIVE_WINDOW`（无 EWMH 退 `XQueryTree` + `XMapRaised`）；文件拖放实现 XDND v5（`XdndAware` / `XdndSelection` 取 `text/uri-list` 解析路径）。对话框与托盘交给 zenity/yad 独立进程，外部打开交给 `xdg-open`，缺失时返回 `null`；`fatalBox()` 先写 stderr，有 zenity/xmessage 时再尝试弹框。IME 走 XIM：编辑态建 XIC、`XFilterEvent` 过滤组字中的键、`Xutf8LookupString` 取提交串；优先 `XIMPreeditCallbacks`（框架画预编辑串），不支持退 `XIMPreeditPosition`（输入法自绘候选窗），无输入法服务器（Xvfb）时退回键位表；surrounding / 选区替换未接；最大化 / 最小化依赖 WM 处理。AT-SPI 语义桥走 dlopen libdbus（真机未验）；材质仍是显式 no-op。

- **macOS**：`CFRunLoop` + 自管道唤醒（IO 线程 `ioWakeNotify()` 必须同时写管道并 `CFRunLoopWakeUp(CFRunLoopGetMain())` —— 只写管道叫不醒阻塞在 `nextEventMatchingMask:` 上的主线程）；句柄是桥内自增 `int`，映射到 `NSWindow`（**不是指针截断**：64 位指针截成 int 在真机上会撞句柄）。坐标口径统一为「**ABI 边界一律物理像素**」—— AppKit 的 `bounds` / `frame` / 事件坐标都是点，桥内按 `backingScaleFactor` 进出各换算一次，`src/Platform/Macos/` 侧照 Win32 的做法除 dpr。`place()` 与 `position()` 都按**客户区**左上角，往返自洽（这是"桥内左下↔左上翻转写对没有"的直接判据）。主题读 `NSApp.effectiveAppearance` + `accessibilityDisplayShouldIncreaseContrast`，变化由 `AppleInterfaceThemeChangedNotification` 推 `theme` 事件；DPI 即 `backingScaleFactor`（per-window，拖到外接非 Retina 屏会变）。剪贴板走 `NSPasteboard`（同步，不需要 X11 那种 selection owner 子进程）；外部打开走 `NSWorkspace openURL:`（**拿得到系统拒绝**，比 `xdg-open` 后台派发准确）。关闭链与 Win32 同分工：`windowShouldClose:` 只在守卫置位时上报，`windowWillClose:` 推 `wake` 事件叫醒循环（不自动退出，退出策略归框架 `EventLoop`）。托盘走 `NSStatusItem + NSMenu`（进程级，关窗后仍在），菜单是系统原生菜单而非窗口浮层：设菜单后左键 / 右键弹 `NSMenu`，清空后左键 / 双击 / 右键回灌 `tray` 事件；菜单项按下发时自带的 `id` 回灌 `tray-menu`，与 Win32 共用 `TrayActivation` wire。对话框走同步 `NSOpenPanel` / `NSSavePanel` / `NSAlert`（`runModal`，阻塞时长记入 `consumeModalBlockedMs()`）；通知走 `UNUserNotificationCenter`（无 bundle id 返回 `false`）；全屏保存 / 恢复 styleMask 与 frame 并调 `NSApp.presentationOptions`（按窗口引用计数），不复用 `toggleFullScreen:`；置顶切 `NSFloatingWindowLevel`；显示器读 `NSScreen.screens`（全局几何按主屏 factor 折算）；文件拖放走 `NSDraggingDestination`，落点按 `backingScaleFactor` 转物理像素；单实例用 `flock` 文件锁 + `NSRunningApplication` 唤起，激活载荷走能力目录 mailbox；窗口隐藏 / 聚焦走 `orderOut:` / `makeKeyAndOrderFront`。NSAccessibility 语义桥走代理元素树（真机未验）；材质仍是显式 no-op。

以下几条是 Win32 专属的实现纪律：

- 消息泵阻塞等待由 `waitEvents()` 完成，超时用高精度可等待定时器（约毫秒级），不用 `SetTimer` 的系统 tick——后者会把短等待量化到下个 tick。
- `needsPolling()` 为 `false` 的后端靠 worker 的 `PostMessageW` 叫醒 UI；"说能叫醒却叫不醒"就是挂死，所以这是后端的能力声明，不是实现细节。
- 原生模态期间用 `consumeModalBlockedMs()` 读一次、读后即清，交给 `FrameClock::advance()` 从帧间隔里剔除；不清会把同一段模态时间反复剔除，连真卡顿也剔没。

窗口级能力的两条通用纪律：

- IME 光标由 `EventLoop` 调 `imeCaret($windowHandle, $rect)` 上报，`null` 表示无插入符；框架永远给逻辑像素，量化（× DPI / 转屏幕坐标）在平台侧做（Win32 / X11 / macOS 三端都随 IME 组字接入，A289；macOS 用逻辑点并由 `firstRectForCharacterRange:` 转屏幕坐标）。插入符是线程级资源，"贴哪个窗口"必须由调用方指定。
- `applyMaterial()` 可 `no-op`：不支持的旋钮不报错，要问走 `materialCapabilities()` 的能力位，应用据此自适应（例如亚克力不支持就退回模糊）。X11 材质恒空、能力位为 0；Win32 / X11 两端的 `setFrameless()` / `beginDrag()` / `setCursor()` 都已真接，不是空实现。能力位是 ABI，改位值必须与 C++ 实现同步。

## 表面与 surface 选择

`Platform::surface($windowHandle)` 由组合根拿到 provider，再交给 `Application::attach()` 持住 `RenderSurface`。同一进程多窗口时句柄不同、表面不同；按窗口取，不要在改动前拿"最后建的窗"的表面。

`WindowMaterial` 是**值对象**：一次应用窗口外观材质，三个互斥 / 耦合的旋钮收在一个值里，而不是三个 setter。像素归表面，窗口端口只收"模式"。

**显示时机（Win32）**：组合根先 `attach()`（内含首帧，帧进 `WindowSlot::frame` 缓存）再 `show()`，`show()` 里 `InvalidateRect` + `UpdateWindow` 把缓存那一帧贴出来。先 show 后 attach ⇒ 显示时缓存还是空的，`WM_PAINT` 无内容可贴，客户区停在**未绘制**状态（自绘窗口的 `WM_ERASEBKGND` 返回 1，不擦背景）—— 这就是"黑窗闪一下再出内容"。两半都要：缓存要有内容，显示时要真贴一次。X11 走 `CanvasSurface` + `X11Presenter` 的呈现路径，没有 `WM_PAINT` 这一段。

## DPI 与缩放

`Screen::scale()` 是 DPR（1.0 = 96dpi，125% → 1.25），分数缩放**全程保留小数**。

- **唯一入口**：每个平台各有一个全仓唯一入口（Win32 `Dpr::of()` / X11 `X11Dpr::of()` / macOS `MacosDpr::of()`）；量化只在 `Scale::quantizeRect()` / `RenderSurface::resize()` 发生。
- **兜底**：句柄无效或桥读不到时为 `1.0`，避免 `0.0` 传进除法后变成 NaN 铺满整棵布局且不报错。
- **不缓存**：Win32 跨屏拖动会变 DPI，X11 的 XSETTINGS dpi 可被用户中途改，macOS 取 `backingScaleFactor`（每窗一值，跨屏会变）。
- **X11 口径**：**每屏一值**（`Xft.dpi`），非 per-monitor，跨屏拖动不换 DPR。
- **复用**：该入口还被 clientSize / position / setMinSize / place / imeCaret / resize 事件复用——窗口级逻辑↔物理换算只此一处，别再写 `/ 1.0` 字面量。

`Screen::viewport()` 是根约束的**唯一出处**：窗口客户区的逻辑尺寸、紧约束。物理像素的换算只发生在表面 resize 里。`scale()` 变化会产生 `DpiChanged` 事件，触发**全树重建**（不是 relayout）——它改的是 `build()` 的输入，字号与间距 token 都会变。

`Screen::refreshRate()` 给当前窗口所在显示器的刷新率（Hz，近似值；`null` = 未知，调用方按 60Hz 兜底）。按窗口查询才能支持多屏不同刷新率；Win32 取 `EnumDisplaySettingsW`，X11 按 RandR CRTC mode 估算，macOS 取 `CGDisplayModeGetRefreshRate`（可变刷新屏回退 `maximumFramesPerSecond`）。它只作帧节奏提示，不是 vsync 相位；`EventLoop` 每秒重查并注入每窗 `FrameClock`。

Win32 启动阶段的 DPI 感知级别必须是 `PER_MONITOR_AWARE_V2`：旧式进程级感知跨屏会被系统位图拉伸、画面发糊，而且收不到 `WM_DPICHANGED`。这条只能在真机上验（见[测试](./testing.md)）。

## 深色主题跟随

`Screen::systemTheme()` 给明暗，`appearance()` 给完整快照（明暗 + 高对比度 + 用户选的系统色）。

- **Win32**：`WM_SETTINGCHANGE`（`lParam == "ImmersiveColorSet"`）或启动时读注册表，每次现读。
- **X11**：XSettings manager（`_XSETTINGS_S0` 的 owner 属性）加 `GTK_THEME` / `GTK_COLOR_SCHEME` 等环境兜底；桥每 250ms 轮询，变了才吐 `theme` 事件，`X11Platform` 丢缓存并推 `ThemeChangedEvent`（带一次外观快照），与 Win32 同走 `AppShell` 换主题 + 全树重建，事件不进命中链 / 加速键。
- **无统一系统色时**：X11 在 `highContrast` 时不伪造颜色，由 `ThemeData` 的 forced-colors 配色接住；macOS 在 `highContrast` 时从 AppKit 语义色读四槽（`windowBackgroundColor` / `controlTextColor` / `controlBackgroundColor` / `controlAccentColor`），非 HC 不读。
- **口径**：新代码用 `appearance()`，别让高对比度状态散在第二个通道里。

## 剪贴板、对话框、托盘、通知、IME

壳服务按平台不同：

- **剪贴板多格式（A297）**：`Clipboard` 按 MIME 协商——`formats()` 列可用格式，`has/read/write`（`Clipboard::TEXT` = `text/plain`、`Clipboard::HTML` = `text/html`）。Win32 走 `CF_UNICODETEXT` + `RegisterClipboardFormat("HTML Format")`（写 CF_HTML 头、读剥头取片段）；macOS 走 `NSPasteboardTypeString` / `NSPasteboardTypeHTML`；X11 读经 `TARGETS` 枚举并可按 `text/html` 读，**写只 `text/plain`**（xclip 一次只当一个 target 的 owner，其它格式忽略）。`Environment` 投影成值（`clipboardText` / `clipboardRead(string)` / `setClipboard(array)`）；`TextEditingBridge` 的 Ctrl+C/V/X 仍只读写 `text/plain`，表格等应用把 `Table::tsvToHtml()` 一起写进 `text/html`。
- **Win32**：剪贴板 / 对话框 / 托盘（`Shell_NotifyIconW`）懒建具体实现；系统通知走同一枚图标的 `NIF_INFO` 气泡（未装托盘时自动补默认图标）。
- **X11**：剪贴板由 `xclip` 子进程实现（`TARGETS` 枚举 / 按格式读、写只 `text/plain`），对话框走 zenity / yad，托盘走 yad `--notification`，系统通知走独立进程 `notify-send`。助手或托盘宿主不在时对应端口返回 `null`——"没有剪贴板/对话框"不是"空串/空操作"，静默吞掉只会让用户以为操作成功了。
- **托盘事件**：`click` / `double-click` / `context` 与窗口级系统事件同路：WndProc 入队 → `Input\TrayActivatedEvent` → `Application::onTrayActivated()`。
- **托盘菜单**：由 `Environment::setTrayMenu()` 下发（系统原生菜单、非窗口内浮层；X11 经 yad 菜单，缺 yad / 托盘宿主时返回 `false`）；选中项回灌 `Input\TrayMenuItemActivatedEvent`（带 `id`，框架分配，不依赖列表下标），由 `AppShell` 查应用侧回调表调用，设了菜单时右键不再发 `context`。
- **macOS**：托盘与菜单同走原生，`NSStatusItem` 进程级存活，`NSMenu` 由 AppKit 管跟踪（不在 PHP 泵里造嵌套 RunLoop）；系统通知走 `UNUserNotificationCenter`（无 bundle id 的裸可执行文件返回 `false`）。

- **模态计时**：三个平台的原生对话框都阻塞调用线程，`consumeModalBlockedMs()` 把这段时间从卡顿统计里剔除（Win32 / macOS 同线程原生模态，X11 由外部助手进程跑内层循环、不占宿主 X connection）。
- **IME 统一 wire**：三端桥把原生事件译成 `type=ime`（`preedit` / `commit`，偏移 UTF-8 字节）→ `Drift\Input\ImeEvent`；Win32 读 `IMM` 的 `GCS_COMPSTR` / `GCS_CURSORPOS` / `GCS_RESULTSTR`，X11 优先 XIM `XIMPreeditCallbacks`（不支持则回退 `XIMPreeditPosition` 系统自绘），macOS 用 `NSTextInputClient` + `firstRectForCharacterRange:`。预编辑串渲染、提交、撤销与失焦收口由框架统一处理。
- **真机验收**：Windows 输入法已由用户验证可用（2026-12-21）；macOS / Linux 输入法人工门未跑，不能因为单测与探针绿就宣称三端 IME 完整。
- **边界细化**：组字中 Esc 只取消组字（表格不退出编辑），每次 IME 提交独立撤销；Win32 高 DPI 下 `SetCaretPos` 用逻辑坐标、`ClientToScreen` / `IMECHARPOSITION` 用设备坐标；macOS `setMarkedText` 按 `selectedRange` 末端映射光标、左侧区间映射选区。

窗口位置持久化用客户区左上角屏幕坐标，窗口销毁后 `position()` 返回**最后已知几何**（非 `null`），否则退出路径上写不回"记住窗口位置"；`place()` 一次原子还原几何与最大化态。

## 单实例激活载荷与窗口生命周期

`SingleInstance::claim()` 可带 `ActivationPayload`（参数、工作目录、可选 token）。第二实例把载荷短寿命写入能力目录 `<configDir>/<safeId>/activation.json` 后请求已有实例前置；主实例在 `EventLoop` 每轮唤醒取走一次，交给应用级收件人（后台应用优先，否则首个窗口的 `Application::activateFromPayload()`），应用覆写 `onActivation()` 处理打开文件 / 参数。默认空实现，不处理也不会崩；平台没接单实例时直接放行。

`WindowHost` 的 `hide()` / `focus()` 是窗口级能力：Win32 用 `SW_HIDE` / `SetForegroundWindow`（前台锁拒绝则闪烁），X11 用 `XUnmapWindow` / `_NET_ACTIVE_WINDOW`，macOS 用 `orderOut:` / `makeKeyAndOrderFront`。`Window` 提供同名包装；隐藏不等于销毁，托盘应用仍需菜单或激活入口恢复窗口。

## 零窗口后台循环（托盘常驻）

循环的存续不绑在窗口数上。组合根用 `WindowSet::background($app)` 登记一个**独立后台 `Application` 实例**（不 `attach()`、不建树），`EventLoop::run()` 第三参接收它。组合根、菜单、命令与退出的可照抄写法见[后台应用使用指南](background-app.md)。

- **循环**：没有窗口（或最后一窗关闭后）仍留在循环里，调用后台应用的 `tickBackground()`（`pumpIo` / `pumpTasks` / `pumpTimers`，不排版不绘制）；等待时长取 `nextDeadlineMs()`（`after()`）与 `hasPolledAsync()`（只能轮询的后台任务 / IO / HTTP）较早者；`Application::quit()` 请求退出，`WindowSet::run()` 的 `finally` 照常写回几何并释放钩子。**没有窗口也没有后台应用 ⇒ `EventLoop::run()` 立即返回**（不进 `waitEvents(-1)`，不会挂死）。
- **应用级事件队列**：`Platform::input(0)` 是独立的**应用级队列**（不再回落主窗）。托盘激活 / 托盘菜单 / 无窗口归属的主题事件投这里，`EventLoop` 交给后台应用（优先）或首个窗口应用；单实例激活载荷同口径。`CloseRequestedEvent` 必须带窗口句柄，进队列 0 会被报 `DIAGNOSTIC` 丢弃。Win32 托盘回调的 `hwnd` 已改为 `NULL`（与 X11 / macOS 同口径）。
- **壳的退出职责收回到框架**：Win32 最后一窗 `WM_DESTROY` 不再 `PostQuitMessage(0)`，改调 `requestWake()` 叫醒泵；macOS `windowWillClose` 不再推 `quit` / 置 `g_quit`，改推 `wake` 事件（`php_drift_macos_wait()` 开头补 `ensureApp()` 以支持零窗口等待）；X11 本就无自动退出。三端一致：关窗只让 `EventLoop` 摘掉死窗，`$apps === [] && $background === null` 才退出。
- **后台应用能做什么**：`attachBackground()` 注册 `commands()` / 门控、装配异步端口与 `after()` 时基；`handleSystemEvent()` 收托盘 / 菜单 / 主题（不再要求 `root !== null`）；`environment()` 可装托盘图标 / 菜单。仍是同一个 `Application` 基类，不另造一套后台 API。
- **已知边界**：后台应用不能同时作为窗口应用（`attachBackground()` 对已挂载实例报错）；动态 `WindowSet::open()`（运行中新建窗口）不在本轮范围，托盘唤起窗口可用 `WindowHost::hide()` / `show()` 保留已有窗口；Win32 主题事件仍由窗口过程上报，零窗口时没有窗口收 `WM_SETTINGCHANGE` 广播。

## 应用侧怎么拿到端口

组合根把端口装进 `AppScope`（`setDialog()` / `setClipboard()` / `setTray()` / `setNotifier()` / `setTaskHost()`），应用侧一律从 `Application::environment()` 取 —— 它是 `Drift\Widget\Environment` 的唯一实现。分两层看：

- **Widget 与 Store 只认识 `Environment`**。它是 `Drift\Widget` 的**接口**，不是 `Drift\App` 的类 —— 契约必须住下层，否则 `Widget → App` 成环，而那意味着控件能 import 帧循环。
- **端口方法在门面上被投影成值参数**：`openFile(string, array): ?string`、`clipboardText(): ?string`、`clipboardRead(string): ?string`、`setClipboard(array): bool`。`Dialog` / `Clipboard` 住 `Drift\Platform`，把它们写进签名等于为"控件能拿平台实现"放开整层；投影之后 `Widget` 层的 Platform 依赖仍是 0。

缺端口不算异常：`?T` 返回 `null`、`array` 返回 `[]`、`bool` 返回 `false`，同时留**一条** Diagnostic（只报一次，反复刷会把别的线索挤出环形缓冲）。"平台确实没有"与"越界"是两件事，前者不该崩。

窗口拖动也走门面：组合根建窗后 `environment()->setWindowDrag($drag)`，控件用 `supportsWindowDrag()` 决定"顶条画不画三个自绘按钮"、用 `startWindowDrag()` 真的拖。一个注册点、两件事，写不出"拖得动但关不掉"。

## 多窗口状态归属

`WindowSet` 管活窗口表；事件按事件自带的 hwnd 投递、`EventLoop` 按窗口抽干，输入队列也按窗口取——单队列时两个应用会重复消费同一条事件。三端语义树按窗口各一份（Win32 UIA 挂 HWND、macOS 代理元素挂视图、X11 AT-SPI 对象挂窗口路径）；`pushSemantics()` 收扁平节点数组，空数组表示无障碍关闭。

`AppScope` 每进程一份、多窗口共享：后台端口、图片服务这类长命服务与任务端口同生命期，不随窗口建毁重建；窗口级状态（标题、最小尺寸、材质、光标、关闭守卫、位置几何）才归各窗口。

## ABI 契约与构建期校验

跨层桥函数的 stub（`.stub.php`）是**唯一事实源**：tpc 直接拿它生成声明，C++ 实现与解释器替身都是被校验方。不另立 IDL / 生成清单——stub 本身就带契约文档，多一份清单就多一个同步点。

校验只看 ABI 实际关心的维度：函数名、参数个数、顺序、类型、返回类型；参数名与默认值不进 ABI。**校验只在构建期做**（`abi-check.php`，与 C++ 桥接结构对账一起挂在验证的 static 层），运行期不做握手。校验口径有 schema 版本，变化时抬版本，避免新旧指纹长得一样。

## 相关

- [帧管线](../concepts/frame-pipeline.md)
- [语义与无障碍](./semantics.md)
- [诊断与错误码](../reference/diagnostics.md)
- [环境搭建](../contributing/setup.md)
