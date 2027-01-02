<?php
declare(strict_types=1);

/**
 * macOS 桥的解释器替身（PHPUnit / smoke 共用）。
 *
 * ★ 只放窗口能力与壳服务；`drift_thread_id` / `drift_io_*` / `drift_image_decode`
 *   是平台无关核心，替身在别处，这里不重复定义（重复 = fatal redeclare）。
 * ★ 签名与 `cpp-src/macos/drift_macos.stub.php` 逐字一致，由 abi-check 机器校验。
 * ★ 只在函数不存在时定义 —— 真 AOT / 真桥下这些函数已存在，不被替身顶掉。
 */
if (!function_exists('drift_macos_dpi')) {
    function drift_macos_dpi(int $hwnd): float
    {
        return (float) ($GLOBALS['DRIFT_FAKE_MACOS_DPR'] ?? 1.0);
    }
}

if (!function_exists('drift_macos_create')) {
    function drift_macos_create(string $title, int $width, int $height): int
    {
        return (int) ($GLOBALS['DRIFT_FAKE_MACOS_HANDLE'] ?? 1);
    }

    function drift_macos_show(int $hwnd): void {}

    function drift_macos_a11y_push(int $hwnd, array $nodes): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_A11Y'][] = [$hwnd, $nodes];
    }

    function drift_macos_a11y_announce(int $hwnd, string $message, bool $assertive): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_A11Y_ANNOUNCE'][] = [$hwnd, $message, $assertive];
    }


    function drift_macos_hide(int $hwnd): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_HIDE'][] = $hwnd;
    }

    function drift_macos_focus(int $hwnd): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_FOCUS'][] = $hwnd;
    }

    function drift_macos_close(int $hwnd): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_CLOSE'][] = $hwnd;
    }

    function drift_macos_destroy(int $hwnd): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_DESTROY'][] = $hwnd;
    }

    function drift_macos_is_alive(int $hwnd): bool
    {
        return (bool) ($GLOBALS['DRIFT_FAKE_MACOS_ALIVE'] ?? true);
    }

    function drift_macos_set_close_guard(int $hwnd, bool $armed): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_GUARD'][] = [$hwnd, $armed];
    }

    function drift_macos_client_size(int $hwnd): array
    {
        return [
            'w' => $GLOBALS['DRIFT_FAKE_MACOS_W'] ?? 1600,
            'h' => $GLOBALS['DRIFT_FAKE_MACOS_H'] ?? 1200,
        ];
    }

    function drift_macos_set_title(int $hwnd, string $title): void {}

    function drift_macos_set_min_size(int $hwnd, int $w, int $h): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_MINSIZE'][] = [$hwnd, $w, $h];
    }

    function drift_macos_place_window(
        int $hwnd,
        float $x,
        float $y,
        float $w,
        float $h,
        bool $maximized,
    ): void {
        $GLOBALS['DRIFT_FAKE_MACOS_PLACE'][] = [$hwnd, $x, $y, $w, $h, $maximized];
    }

    function drift_macos_maximize_toggle(int $hwnd): void {}

    function drift_macos_minimize(int $hwnd): void {}

    function drift_macos_window_position(int $hwnd): array
    {
        return [
            'x' => $GLOBALS['DRIFT_FAKE_MACOS_X'] ?? 200,
            'y' => $GLOBALS['DRIFT_FAKE_MACOS_Y'] ?? 400,
        ];
    }

    function drift_macos_window_state(int $hwnd): array
    {
        return [
            'maximized' => (bool) ($GLOBALS['DRIFT_FAKE_MACOS_ZOOMED'] ?? false),
            'fullscreen' => (bool) ($GLOBALS['DRIFT_FAKE_MACOS_FULLSCREEN'][$hwnd] ?? false),
            'topmost' => (bool) ($GLOBALS['DRIFT_FAKE_MACOS_TOPMOST'][$hwnd] ?? false),
        ];
    }

    function drift_macos_wait(float $timeout_ms): array
    {
        if (!empty($GLOBALS['DRIFT_FAKE_MACOS_EVENTS'])) {
            return array_shift($GLOBALS['DRIFT_FAKE_MACOS_EVENTS']);
        }

        return ['type' => 'timeout'];
    }

    function drift_macos_present(int $hwnd, string $rgba, int $width, int $height): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_PRESENT'][] = [$hwnd, $width, $height];
    }

    function drift_macos_present_skia(int $hwnd, int $canvas): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA'][] = [$hwnd, $canvas];
    }

    function drift_macos_present_skia_rect(int $hwnd, int $canvas, int $x, int $y, int $w, int $h): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA_RECT'][] = [$hwnd, $canvas, $x, $y, $w, $h];
    }

    function drift_macos_now_ms(): float
    {
        return 0.0;
    }

    function drift_macos_config_dir(): string
    {
        return (string) ($GLOBALS['DRIFT_FAKE_MACOS_CONFIG_DIR'] ?? '');
    }

    function drift_macos_ui_languages(): array
    {
        return $GLOBALS['DRIFT_FAKE_MACOS_UI_LANGUAGES'] ?? [];
    }

    function drift_macos_system_appearance(): array
    {
        return [
            'dark' => (bool) ($GLOBALS['DRIFT_FAKE_MACOS_DARK'] ?? false),
            'high_contrast' => (bool) ($GLOBALS['DRIFT_FAKE_MACOS_HC'] ?? false),
        ];
    }

    function drift_macos_system_color(int $slot): int
    {
        return (int) ($GLOBALS['DRIFT_FAKE_MACOS_COLORS'][$slot] ?? -1);
    }

    function drift_macos_fatal_box(string $title, string $body, string $okLabel): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_FATAL'][] = [$title, $body, $okLabel];
    }
}

if (!function_exists('drift_macos_set_fullscreen')) {
    function drift_macos_set_fullscreen(int $hwnd, bool $on): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_FULLSCREEN'][$hwnd] = $on;
    }

    function drift_macos_set_topmost(int $hwnd, bool $on): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_TOPMOST'][$hwnd] = $on;
    }

    function drift_macos_monitors(): array
    {
        return $GLOBALS['DRIFT_FAKE_MACOS_MONITORS'] ?? [];
    }

    function drift_macos_refresh_rate(int $hwnd): float
    {
        return (float) ($GLOBALS['DRIFT_FAKE_MACOS_REFRESH_RATE'] ?? 0.0);
    }

    function drift_macos_instance_activate(int $pid): bool
    {
        $GLOBALS['DRIFT_FAKE_MACOS_ACTIVATE'][] = $pid;

        return (bool) ($GLOBALS['DRIFT_FAKE_MACOS_ACTIVATE_OK'] ?? true);
    }

    function drift_macos_open_file(int $hwnd, string $title, string $filters, string $defaultName): string
    {
        $GLOBALS['DRIFT_FAKE_MACOS_DIALOG'][] = ['open_file', $hwnd, $title, $filters, $defaultName];

        return (string) ($GLOBALS['DRIFT_FAKE_MACOS_OPEN_FILE'] ?? '');
    }

    function drift_macos_open_files(int $hwnd, string $title, string $filters): string
    {
        $GLOBALS['DRIFT_FAKE_MACOS_DIALOG'][] = ['open_files', $hwnd, $title, $filters];

        return (string) ($GLOBALS['DRIFT_FAKE_MACOS_OPEN_FILES'] ?? '');
    }

    function drift_macos_save_file(int $hwnd, string $title, string $filters, string $defaultName): string
    {
        $GLOBALS['DRIFT_FAKE_MACOS_DIALOG'][] = ['save_file', $hwnd, $title, $filters, $defaultName];

        return (string) ($GLOBALS['DRIFT_FAKE_MACOS_SAVE_FILE'] ?? '');
    }

    function drift_macos_alert(int $hwnd, string $title, string $body, string $okLabel): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_DIALOG'][] = ['alert', $hwnd, $title, $body, $okLabel];
    }

    function drift_macos_confirm(
        int $hwnd,
        string $title,
        string $body,
        string $yesLabel,
        string $noLabel,
    ): bool {
        $GLOBALS['DRIFT_FAKE_MACOS_DIALOG'][] = ['confirm', $hwnd, $title, $body, $yesLabel, $noLabel];
        // 测试钩子：模拟用户在内层循环里停留，用来验 `consumeModalBlockedMs()` 真的记账。
        $sleepMs = (int) ($GLOBALS['DRIFT_FAKE_MACOS_DIALOG_SLEEP_MS'] ?? 0);
        if ($sleepMs > 0) {
            \usleep($sleepMs * 1000);
        }

        return (bool) ($GLOBALS['DRIFT_FAKE_MACOS_CONFIRM'] ?? true);
    }

    function drift_macos_notify(string $title, string $body, string $icon): bool
    {
        $GLOBALS['DRIFT_FAKE_MACOS_NOTIFY'][] = [$title, $body, $icon];

        return (bool) ($GLOBALS['DRIFT_FAKE_MACOS_NOTIFY_OK'] ?? true);
    }
}

if (!function_exists('drift_macos_set_cursor')) {
    function drift_macos_set_cursor(int $hwnd, int $shape): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_CURSOR'][] = [$hwnd, $shape];
    }
}

if (!function_exists('drift_macos_ime_set_caret')) {
    function drift_macos_ime_set_caret(int $hwnd, bool $visible, float $x, float $y, float $h): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_IME_CARET'][] = [$hwnd, $visible, $x, $y, $h];
    }
}

if (!function_exists('drift_macos_set_frameless')) {
    function drift_macos_set_frameless(int $hwnd, int $drag_height): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_FRAMELESS'][] = [$hwnd, $drag_height];
    }
}

if (!function_exists('drift_macos_begin_drag')) {
    function drift_macos_begin_drag(int $hwnd): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_DRAG'][] = $hwnd;
    }
}

if (!function_exists('drift_macos_clipboard_formats')) {
    /** @return list<string> */
    function drift_macos_clipboard_formats(): array
    {
        $data = $GLOBALS['DRIFT_FAKE_MACOS_CLIPBOARD'] ?? [];
        if (!is_array($data)) {
            $data = [];
        }
        $out = [];
        foreach (['text/plain', 'text/html'] as $mime) {
            if (array_key_exists($mime, $data)) {
                $out[] = $mime;
            }
        }

        return $out;
    }

    function drift_macos_clipboard_read_format(string $format): string
    {
        $data = $GLOBALS['DRIFT_FAKE_MACOS_CLIPBOARD'] ?? [];
        if (!is_array($data)) {
            return '';
        }

        return (string) ($data[strtolower($format)] ?? '');
    }

    function drift_macos_clipboard_write_formats(array $formats): bool
    {
        $data = [];
        foreach ($formats as $mime => $body) {
            if (!is_string($mime) || !is_string($body)) {
                continue;
            }
            $normalized = strtolower($mime);
            if ($normalized === 'text/plain' || $normalized === 'text/html') {
                $data[$normalized] = $body;
            }
        }
        if ($data === []) {
            return false;
        }
        $GLOBALS['DRIFT_FAKE_MACOS_CLIPBOARD'] = $data;

        return true;
    }

    function drift_macos_open_url(string $url): bool
    {
        $GLOBALS['DRIFT_FAKE_MACOS_URL'][] = $url;

        return (bool) ($GLOBALS['DRIFT_FAKE_MACOS_URL_OK'] ?? true);
    }

    function drift_macos_tray_install(string $tooltip, string $icon): bool
    {
        $GLOBALS['DRIFT_FAKE_MACOS_TRAY'][] = ['install', $tooltip, $icon];

        return (bool) ($GLOBALS['DRIFT_FAKE_MACOS_TRAY_OK'] ?? true);
    }

    function drift_macos_tray_remove(): void
    {
        $GLOBALS['DRIFT_FAKE_MACOS_TRAY'][] = ['remove'];
    }

    function drift_macos_tray_set_menu(array $items): bool
    {
        $GLOBALS['DRIFT_FAKE_MACOS_TRAY'][] = ['set-menu', $items];

        return (bool) ($GLOBALS['DRIFT_FAKE_MACOS_TRAY_OK'] ?? true);
    }
}

/** @return list<array> */
function macosTrayCalls(): array
{
    return $GLOBALS['DRIFT_FAKE_MACOS_TRAY'] ?? [];
}

/** @param list<array<string, mixed>> $events */
function macosFakeEvents(array $events): void
{
    $GLOBALS['DRIFT_FAKE_MACOS_EVENTS'] = $events;
}

/** @return list<int> */
function macosCloseCalls(): array
{
    return $GLOBALS['DRIFT_FAKE_MACOS_CLOSE'] ?? [];
}

/** @return list<array{int, int, int}> */
function macosMinSizeCalls(): array
{
    return $GLOBALS['DRIFT_FAKE_MACOS_MINSIZE'] ?? [];
}

/** @return list<array{int, float, float, float, float, bool}> */
function macosPlaceCalls(): array
{
    return $GLOBALS['DRIFT_FAKE_MACOS_PLACE'] ?? [];
}

/** @return list<array{int, int}> */
function macosCursorCalls(): array
{
    return $GLOBALS['DRIFT_FAKE_MACOS_CURSOR'] ?? [];
}

/** @return list<array{int, bool, float, float, float}> */
function macosImeCaretCalls(): array
{
    return $GLOBALS['DRIFT_FAKE_MACOS_IME_CARET'] ?? [];
}

/** @return list<array{int, int}> */
function macosFramelessCalls(): array
{
    return $GLOBALS['DRIFT_FAKE_MACOS_FRAMELESS'] ?? [];
}

/** 清空所有 macOS 桥调用记录，供测试间隔离。 */
function macosFakeReset(): void
{
    unset(
        $GLOBALS['DRIFT_FAKE_MACOS_HANDLE'],
        $GLOBALS['DRIFT_FAKE_MACOS_ALIVE'],
        $GLOBALS['DRIFT_FAKE_MACOS_CLOSE'],
        $GLOBALS['DRIFT_FAKE_MACOS_DESTROY'],
        $GLOBALS['DRIFT_FAKE_MACOS_GUARD'],
        $GLOBALS['DRIFT_FAKE_MACOS_MINSIZE'],
        $GLOBALS['DRIFT_FAKE_MACOS_PLACE'],
        $GLOBALS['DRIFT_FAKE_MACOS_PRESENT'],
        $GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA'],
        $GLOBALS['DRIFT_FAKE_MACOS_PRESENT_SKIA_RECT'],
        $GLOBALS['DRIFT_FAKE_MACOS_CURSOR'],
        $GLOBALS['DRIFT_FAKE_MACOS_IME_CARET'],
        $GLOBALS['DRIFT_FAKE_MACOS_FRAMELESS'],
        $GLOBALS['DRIFT_FAKE_MACOS_DRAG'],
        $GLOBALS['DRIFT_FAKE_MACOS_FATAL'],
        $GLOBALS['DRIFT_FAKE_MACOS_CLIPBOARD'],
        $GLOBALS['DRIFT_FAKE_MACOS_URL'],
        $GLOBALS['DRIFT_FAKE_MACOS_URL_OK'],
        $GLOBALS['DRIFT_FAKE_MACOS_TRAY'],
        $GLOBALS['DRIFT_FAKE_MACOS_TRAY_OK'],
        $GLOBALS['DRIFT_FAKE_MACOS_EVENTS'],
        $GLOBALS['DRIFT_FAKE_MACOS_DPR'],
        $GLOBALS['DRIFT_FAKE_MACOS_W'],
        $GLOBALS['DRIFT_FAKE_MACOS_H'],
        $GLOBALS['DRIFT_FAKE_MACOS_X'],
        $GLOBALS['DRIFT_FAKE_MACOS_Y'],
        $GLOBALS['DRIFT_FAKE_MACOS_ZOOMED'],
        $GLOBALS['DRIFT_FAKE_MACOS_DARK'],
        $GLOBALS['DRIFT_FAKE_MACOS_HC'],
        $GLOBALS['DRIFT_FAKE_MACOS_COLORS'],
        $GLOBALS['DRIFT_FAKE_MACOS_FULLSCREEN'],
        $GLOBALS['DRIFT_FAKE_MACOS_TOPMOST'],
        $GLOBALS['DRIFT_FAKE_MACOS_MONITORS'],
        $GLOBALS['DRIFT_FAKE_MACOS_ACTIVATE'],
        $GLOBALS['DRIFT_FAKE_MACOS_ACTIVATE_OK'],
        $GLOBALS['DRIFT_FAKE_MACOS_DIALOG'],
        $GLOBALS['DRIFT_FAKE_MACOS_OPEN_FILE'],
        $GLOBALS['DRIFT_FAKE_MACOS_OPEN_FILES'],
        $GLOBALS['DRIFT_FAKE_MACOS_SAVE_FILE'],
        $GLOBALS['DRIFT_FAKE_MACOS_CONFIRM'],
        $GLOBALS['DRIFT_FAKE_MACOS_DIALOG_SLEEP_MS'],
        $GLOBALS['DRIFT_FAKE_MACOS_NOTIFY'],
        $GLOBALS['DRIFT_FAKE_MACOS_NOTIFY_OK'],
        $GLOBALS['DRIFT_FAKE_MACOS_CONFIG_DIR'],
        $GLOBALS['DRIFT_FAKE_MACOS_UI_LANGUAGES'],
        $GLOBALS['DRIFT_FAKE_MACOS_A11Y_ANNOUNCE'],
    );
}
