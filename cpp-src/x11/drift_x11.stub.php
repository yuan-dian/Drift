<?php
declare(strict_types=1);

/**
 * X11 平台桥声明。只给 Linux 工程引入；与 win32 stub 不可同时进 sources。
 */
function drift_x11_create(string $title, int $width, int $height): int {}
function drift_x11_show(int $hwnd): void {}
/** 推语义树（AT-SPI；缺 libdbus / 无会话总线时静默关闭）。 */
function drift_x11_a11y_push(int $hwnd, array $nodes): void {}
/** 读屏实时播报（AT-SPI `Announcement` 事件；缺 libdbus / 窗口未注册时静默忽略）。 */
function drift_x11_a11y_announce(int $hwnd, string $message, bool $assertive): void {}
/** AT-SPI 桥是否可用。 */
function drift_x11_a11y_available(): bool {}
function drift_x11_hide(int $hwnd): void {}
function drift_x11_focus(int $hwnd): void {}
function drift_x11_destroy(int $hwnd): void {}
function drift_x11_is_alive(int $hwnd): bool {}
function drift_x11_client_size(int $hwnd): array {}
function drift_x11_set_title(int $hwnd, string $title): void {}
function drift_x11_set_min_size(int $hwnd, int $w, int $h): void {}
function drift_x11_place_window(int $hwnd, float $x, float $y, float $w, float $h, bool $maximized): void {}
function drift_x11_maximize_toggle(int $hwnd): void {}
function drift_x11_set_fullscreen(int $hwnd, bool $on): void {}
function drift_x11_set_topmost(int $hwnd, bool $on): void {}
function drift_x11_minimize(int $hwnd): void {}
function drift_x11_window_position(int $hwnd): array {}
/** 窗口状态：min_w/min_h/w/h/max_v/max_h/fullscreen/topmost/iconic。 */
function drift_x11_window_state(int $hwnd): array {}

/** 显示器列表（物理像素、左上原点）：['x','y','w','h','wx','wy','ww','wh','scale','primary']。 */
function drift_x11_monitors(): array {}

/** 窗口所在显示器刷新率（Hz，RandR mode 估算）；`0` = 未知（无 RandR / 查询失败）。 */
function drift_x11_refresh_rate(int $hwnd): float {}

/** 按 pid 找顶层窗口并 `_NET_ACTIVE_WINDOW` 前置；找不到返回 false。 */
function drift_x11_instance_activate(int $pid): bool {}
function drift_x11_wait(float $timeout_ms): array {}

/**
 * 托盘事件通道：桥建 FIFO 并把它并进 `drift_x11_wait()` 的 select 集合。
 *
 * yad 的 click / 菜单 action 是外部进程执行的 shell 命令，写一行到这个 FIFO：
 * `click` ⇒ `tray` 事件；`menu:N` ⇒ `tray-menu` 事件。没有这条通道时外部助手
 * 的事件无法叫醒 PHP 泵，只能等下一条 X 事件才被取走（同 Win32 同步回调坑）。
 */
function drift_x11_tray_watch(string $path): bool {}
function drift_x11_tray_unwatch(): void {}

function drift_x11_present(int $hwnd, string $rgba, int $width, int $height): void {}

/**
 * 直贴：直接从 Skia 位图取像素上屏，不经过 PHP 字符串。
 *
 * ★ Skia N32 在小端是 BGRA，XImage 的 32bpp `0xAARRGGBB` 在内存里也是 B,G,R,A
 *   ⇒ 逐字节同布局，指针直接交给 `XCreateImage`，不复制、不打包。
 * ★ `$canvas` 无效（0 或已释放）⇒ 这一帧不贴，不是错误。
 */
function drift_x11_present_skia(int $hwnd, int $canvas): void {}

/**
 * 局部直贴：只把 Skia 位图的损伤矩形（物理像素）贴到窗口对应位置。
 * 越界部分自动夹掉；`$w/$h <= 0` 不贴。
 */
function drift_x11_present_skia_rect(int $hwnd, int $canvas, int $x, int $y, int $w, int $h): void {}
function drift_x11_now_ms(): float {}
function drift_x11_config_dir(): string {}
/** 用户想要的界面语言（BCP 47，最想要的在前；没设任何语言环境变量 ⇒ 空数组）。 */
function drift_x11_ui_languages(): array {}

// 平台无关的核心桥：Linux 侧的空实现在 drift_x11.cc，避免把 win32.cc 拖进来。
function drift_thread_id(): int {}
function drift_io_start(int $threads): int {}
function drift_io_submit(int $id, string $handler, int $intArg, string $strArg): bool {}
function drift_io_poll(): string {}
function drift_io_threads(): int {}
function drift_io_handled(): int {}
function drift_io_stop(): int {}

// 图片解码（Skia codec；与 win32/WIC 同名同契约，平台二选一编入）。
// 返回 ['w'=>int, 'h'=>int, 'rgba'=>string]，解不出时空数组（不抛）。
function drift_image_decode(string $path, int $maxWidth = 0): array {}

// 剪贴板多格式（与 win32 / macos 同名同契约，平台二选一编入）。
// 读按 MIME 选 target（text/plain → UTF8_STRING，text/html → text/html）；
// 写只支持 text/plain（xclip 一次只当一个 target 的 owner）；空 / 无 owner / 超时 ⇒ 空串。
function drift_x11_clipboard_formats(): array {}
function drift_x11_clipboard_read_format(string $format): string {}
function drift_x11_clipboard_write_formats(array $formats): bool {}

// 系统外观：XSettings 的亮/暗与高对比度两轴；桥不返回系统色（X11 没有统一 API）。
// 返回 ['dark' => bool, 'high_contrast' => bool]。
function drift_x11_system_appearance(): array {}

// IME：XIM 组字与候选窗定位（spot location）。visible=false 表示无插入符，桥销毁 XIC。
// 预编辑串与候选窗由输入法自绘；提交串在 KeyPress 经 Xutf8LookupString 取回（框架侧无 ImeEvent）。
function drift_x11_ime_set_caret(int $hwnd, bool $visible, float $x, float $y, float $h): void {}

// DPI：窗口当前每屏 DPI（96 ⇒ 1.0），来自 Xft.dpi / XSETTINGS / 环境兜底。
// ★ X11 没有 per-monitor DPI，$hwnd 保留只为接口对齐 Win32，桥忽略它取全局值。
function drift_x11_dpi(int $hwnd): float {}

// 光标形状：shape 是 Drift\Input\CursorShape 的 value（0..7），名字→XC_* 只在桥内一处。
function drift_x11_set_cursor(int $hwnd, int $shape): void {}

// 无边框 + 拖拽：Motif hints 去装饰 + EWMH _NET_WM_MOVERESIZE；dragHeight 是物理像素。
function drift_x11_set_frameless(int $hwnd, int $dragHeight): void {}
function drift_x11_begin_drag(int $hwnd): void {}
