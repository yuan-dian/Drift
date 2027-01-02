<?php

/**
 * Drift 的 macOS（AppKit）桥接 ABI。
 *
 * ★ 与 `drift_win32.stub.php` / `drift_x11.stub.php` 同一条纪律：本文件是唯一事实源，
 *   函数体为空；实现住在同目录 `drift_macos.mm`，函数名加 `php_` 前缀。
 *   `tools/abi-check.php` 校验 stub / 实现 / 解释器替身三边签名一致。
 *
 * ★ 只传原语（`int` / `float` / `string` / `bool` / `array`），跨边界后不解引用
 *   AppKit 对象；句柄是**不透明 int**（桥内部映射到 NSWindow，不是指针截断）。
 * ★ 零回调、零闭包跨边界：NSEvent 一律先转成命名事件，由 `drift_macos_wait()` 取出。
 *
 * ★ 坐标口径：**ABI 边界一律物理像素**（与 win32 / x11 同口径），点换算只在桥内
 *   按 `backingScaleFactor` 做一次；PHP 侧照 Win32Platform 的做法除 dpr。
 * ★ 第一里程碑（M1）范围：窗口 / 事件 / 贴帧 / DPI / 主题 / 剪贴板 / 外部打开 / 错误框，
 *   外加 `NSStatusItem` 托盘与原生右键菜单。原生对话框、通知、完整 IME、
 *   无障碍（NSAccessibility）尚未接，PHP 侧对应端口返回 `null` —— 契约里
 *   "平台没接"的合法写法，不是静默降级。
 */

// ---- 窗口生命周期 ----

/** 建主窗口，返回不透明句柄；`0` = 失败。宽高是**逻辑**像素客户区。 */
function drift_macos_create(string $title, int $width, int $height): int {}

/** 让窗口可见并激活（`makeKeyAndOrderFront` + `activateIgnoringOtherApps`）。 */
function drift_macos_show(int $hwnd): void {}

/** 推语义树（NSAccessibility 代理元素）；节点字段与 Win32 UIA 推送同一份扁平数组。 */
function drift_macos_a11y_push(int $hwnd, array $nodes): void {}

/** 读屏实时播报（NSAccessibility `AnnouncementRequested`）；窗口不存在时静默忽略。 */
function drift_macos_a11y_announce(int $hwnd, string $message, bool $assertive): void {}

/** 隐藏窗口但不销毁（`orderOut:`）。 */
function drift_macos_hide(int $hwnd): void {}

/** 请求置前；被系统拒绝时请求用户注意（Dock 弹跳）。 */
function drift_macos_focus(int $hwnd): void {}

/** **请求**关闭：只推 `close-requested` 事件，窗口还在（应用可拒绝）。 */
function drift_macos_close(int $hwnd): void {}

/** **执行**关闭：不看守卫，销毁窗口。 */
function drift_macos_destroy(int $hwnd): void {}

/** 句柄还是不是活窗口。 */
function drift_macos_is_alive(int $hwnd): bool {}

/** 关闭守卫：置位时点标题栏红点只推事件、不真关。 */
function drift_macos_set_close_guard(int $hwnd, bool $armed): void {}

/** 客户区逻辑尺寸：`['w' => int, 'h' => int]`。 */
function drift_macos_client_size(int $hwnd): array {}

function drift_macos_set_title(int $hwnd, string $title): void {}

/** 最小尺寸（逻辑像素；桥按 backingScaleFactor 换算成点）。 */
function drift_macos_set_min_size(int $hwnd, int $w, int $h): void {}

/** 摆窗：屏幕左上角坐标系，逻辑像素。 */
function drift_macos_place_window(int $hwnd, float $x, float $y, float $w, float $h, bool $maximized): void {}

function drift_macos_maximize_toggle(int $hwnd): void {}

function drift_macos_minimize(int $hwnd): void {}

/** 窗口位置：`['x','y','w','h']`（屏幕左上角坐标系）；查不到空数组。 */
function drift_macos_window_position(int $hwnd): array {}

/** 窗口状态：`['maximized' => bool, 'fullscreen' => bool, 'topmost' => bool]`。 */
function drift_macos_window_state(int $hwnd): array {}

/** 全屏：保存样式 / frame / 应用 presentationOptions，退出时恢复；幂等。 */
function drift_macos_set_fullscreen(int $hwnd, bool $on): void {}

/** 置顶：`NSFloatingWindowLevel` ⇄ `NSNormalWindowLevel`。 */
function drift_macos_set_topmost(int $hwnd, bool $on): void {}

// ---- 事件与帧 ----

/**
 * 取一条事件，最多等 `$timeoutMs`（`-1.0` = 无限等）。
 * 返回 `['type' => ...]`：resize / close-requested / deactivate / theme / wheel /
 * pointer / key / char / quit / timeout / wake。
 * ★ 只取不派发：PHP 侧暂存后由 `pumpEvents()` 归一化。
 */
function drift_macos_wait(float $timeout_ms): array {}

/** 贴一帧 RGBA（设备像素；桥内部按 backingScaleFactor 映射到点）。 */
function drift_macos_present(int $hwnd, string $rgba, int $width, int $height): void {}

/**
 * 直贴：从 Skia 位图取像素，不经过 PHP 字符串。
 *
 * ★ 免掉 `read_pixels` 的逐像素 swizzle 与 4MB PHP 字符串；桥内维护每窗持久帧缓冲，
 *   `view.image` 直接引用这份缓冲（不复制），整帧只拷整幅并整窗重画。
 * ★ Skia N32 是小端 BGRA premul ⇒ `kCGImageAlphaPremultipliedFirst | 32Little` 直接认。
 */
function drift_macos_present_skia(int $hwnd, int $canvas): void {}

/**
 * 直贴局部：只把损伤矩形（物理像素）从 Skia 位图拷进持久帧缓冲并只重画该矩形。
 * 首次 / 尺寸变化 / 缓冲缺失时桥内退化为整帧，矩形两轴夹空时为 no-op（见 A317）。
 */
function drift_macos_present_skia_rect(int $hwnd, int $canvas, int $x, int $y, int $w, int $h): void {}

/** 单调毫秒时钟（帧时间戳唯一来源）。 */
function drift_macos_now_ms(): float {}

/** 基础配置目录（`~/Library/Application Support`），不含应用身份。 */
function drift_macos_config_dir(): string {}

/** 用户界面语言（BCP 47，最想要的在前）。 */
function drift_macos_ui_languages(): array {}

/**
 * 显示器列表（左上原点）：`['x','y','w','h','wx','wy','ww','wh','scale','primary']`。
 * ★ 全局几何按主屏 `backingScaleFactor` 统一折算（混合缩放下各屏位置才在同一
 *   空间），`scale` 仍报本屏真实 factor。
 */
function drift_macos_monitors(): array {}

/** 窗口所在显示器刷新率（Hz）；`0` = 未知（无屏 / 查询失败）。 */
function drift_macos_refresh_rate(int $hwnd): float {}

/** 窗口当前 DPR（backingScaleFactor；1.0 = 非 Retina）。 */
function drift_macos_dpi(int $hwnd): float {}

/** 系统外观：`['dark' => bool, 'high_contrast' => bool]`。 */
function drift_macos_system_appearance(): array {}

/** 系统色槽位（`Drift\Platform\SystemColor`）→ `0xRRGGBB`；未知槽位 / 解析失败 ⇒ -1。 */
function drift_macos_system_color(int $slot): int {}

/** 光标形状：`Drift\Input\CursorShape` 的 value。 */
function drift_macos_set_cursor(int $hwnd, int $shape): void {}

/**
 * IME 插入符矩形（窗口**逻辑点**坐标：`(x, y, h)`，y 向下）；`visible=false` 收掉。
 * 组字期内由 `firstRectForCharacterRange:` 转屏幕坐标给输入法定位候选窗。
 */
function drift_macos_ime_set_caret(int $hwnd, bool $visible, float $x, float $y, float $h): void {}

/** 无边框（M1：去标题栏；拖动区按整窗）。 */
function drift_macos_set_frameless(int $hwnd, int $drag_height): void {}

function drift_macos_begin_drag(int $hwnd): void {}

/** 不依赖渲染栈的原生错误框（NSAlert）；`$okLabel` 空串回落 `OK`。 */
function drift_macos_fatal_box(string $title, string $body, string $okLabel): void {}

// ---- 对话框 / 通知 / 单实例 ----

/**
 * 原生打开对话框（同步 `NSOpenPanel runModal`）；取消返回空串。
 * `$filters` 是 `\n` 分隔的扩展名表（空串 = 不过滤）；`$defaultName` 仅保存框使用。
 */
function drift_macos_open_file(int $hwnd, string $title, string $filters, string $defaultName): string {}

/** 多选打开；返回 `\n` 连接的路径串，取消返回空串。 */
function drift_macos_open_files(int $hwnd, string $title, string $filters): string {}

/** 保存对话框；取消返回空串。 */
function drift_macos_save_file(int $hwnd, string $title, string $filters, string $defaultName): string {}

/** 单确认框（同步 `NSAlert runModal`）；`$okLabel` 空串回落 `OK`。 */
function drift_macos_alert(int $hwnd, string $title, string $body, string $okLabel): void {}

/** 是否确认；取消 / 关闭窗口返回 false。`$yesLabel` / `$noLabel` 空串回落 `Yes` / `No`。 */
function drift_macos_confirm(int $hwnd, string $title, string $body, string $yesLabel, string $noLabel): bool {}

/** 系统通知（`UNUserNotificationCenter`）；无 bundle id（裸 exe）返回 false。 */
function drift_macos_notify(string $title, string $body, string $icon): bool {}

/** 按 pid 激活已有实例；找不到进程返回 false。 */
function drift_macos_instance_activate(int $pid): bool {}

// ---- 剪贴板 / 外部打开（§5.1 壳服务） ----

/** 可用格式（MIME：text/plain ↔ NSPasteboardTypeString；text/html ↔ NSPasteboardTypeHTML）。 */
function drift_macos_clipboard_formats(): array {}

/** 读指定格式；无内容 / 无该格式 ⇒ 空串。 */
function drift_macos_clipboard_read_format(string $format): string {}

/** 一次写多格式（MIME => 字节）；不支持的忽略，至少写进一种 ⇒ true。 */
function drift_macos_clipboard_write_formats(array $formats): bool {}

/**
 * 交给系统默认程序打开 URL。`false` = 系统拒绝（NSWorkspace 的同步返回值），
 * 不是"没实现"——与 X11 的 `xdg-open` 后台派发同职责，差别是这里拿得到拒绝。
 */
function drift_macos_open_url(string $url): bool {}

// ---- 托盘（NSStatusItem / NSMenu） ----

/** 装上（或更新）托盘图标；`false` = 系统没有状态栏。菜单已设则一并挂上。 */
function drift_macos_tray_install(string $tooltip, string $icon): bool {}

/** 移除图标；幂等。已设菜单保留，下次 install 仍挂（同 Win32 / Qt）。 */
function drift_macos_tray_remove(): void {}

/**
 * 设置右键菜单；空数组 = 清除（右键回到 `context` 事件）。
 * 项形状与 Win32 相同：`id / label / enabled / checked / separator` 五键。
 */
function drift_macos_tray_set_menu(array $items): bool {}

// ---- 平台无关核心（与 win32/x11 同名同契约） ----

function drift_thread_id(): int {}
function drift_io_start(int $threads): int {}
function drift_io_submit(int $id, string $handler, int $intArg, string $strArg): bool {}
function drift_io_poll(): string {}
function drift_io_threads(): int {}
function drift_io_handled(): int {}
function drift_io_stop(): int {}

/**
 * 图片解码（ImageIO/CoreGraphics）。返回 `['w'=>int,'h'=>int,'rgba'=>string]`；
 * 解不出时空数组（不抛）。`$maxWidth > 0` 时等比缩到该宽。
 */
function drift_image_decode(string $path, int $maxWidth = 0): array {}
