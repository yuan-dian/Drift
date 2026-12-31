<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Geometry\Point;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Input\CursorShape;
use Drift\Platform\WindowHost;
use Drift\Platform\WindowMaterial;
use Drift\Platform\WindowMaterialCapabilities;

use function drift_macos_begin_drag;
use function drift_macos_client_size;
use function drift_macos_create;
use function drift_macos_destroy;
use function drift_macos_a11y_announce;
use function drift_macos_a11y_push;
use function drift_macos_focus;
use function drift_macos_hide;
use function drift_macos_is_alive;
use function drift_macos_maximize_toggle;
use function drift_macos_minimize;
use function drift_macos_place_window;
use function drift_macos_set_close_guard;
use function drift_macos_set_cursor;
use function drift_macos_set_frameless;
use function drift_macos_set_fullscreen;
use function drift_macos_set_min_size;
use function drift_macos_set_topmost;
use function drift_macos_set_title;
use function drift_macos_show;
use function drift_macos_window_position;
use function drift_macos_window_state;

/**
 * macOS 窗口端口。建窗/存活/尺寸/标题/几何/最小化/最大化/全屏/置顶/光标/无边框拖拽走桥；
 * 材质、NSAccessibility 语义仍是显式 no-op，不是"平台支持但没生效"。
 *
 * ★ 逻辑↔物理换算统一走 {@see MacosDpr}，桥只收物理像素（与 Win32 同口径）。
 *   `createWindow()` 是唯一例外：桥按点建窗，入参本就是逻辑值。
 * ★ `close()` 是**请求**（`windowShouldClose:` 上报 close-requested），
 *   `destroy()` 是**执行**（不看守卫）；与 Win32 同分工，别混成一条。
 *
 * @internal 平台实现；应用只认 Drift\Platform\WindowHost
 */
final class MacosWindowHost implements WindowHost
{
    private ?int $handle = null;

    public function handle(): ?int
    {
        return $this->handle;
    }

    public function createWindow(string $title, int $width, int $height): int
    {
        $handle = drift_macos_create($title, $width, $height);
        if ($handle > 0) {
            $this->handle = $handle;
        }

        return $handle;
    }

    public function show(int $windowHandle): void
    {
        drift_macos_show($windowHandle);
    }

    public function hide(int $windowHandle): void
    {
        drift_macos_hide($windowHandle);
    }

    public function focus(int $windowHandle): void
    {
        drift_macos_focus($windowHandle);
    }

    public function close(int $windowHandle): void
    {
        // 请求关闭：桥只推 close-requested，窗口还在（应用可拒绝）。
        drift_macos_close($windowHandle);
    }

    public function destroy(int $windowHandle): void
    {
        drift_macos_destroy($windowHandle);
        if ($this->handle === $windowHandle) {
            $this->handle = null;
        }
    }

    public function isAlive(int $windowHandle): bool
    {
        // 存活由桥的窗口注册表回答（windowWillClose 里注销），PHP 侧不另记一份。
        return drift_macos_is_alive($windowHandle);
    }

    public function setCloseGuard(int $windowHandle, bool $armed): void
    {
        // 与 Win32 同语义：armed 时点标题栏红点只上报、不真关。
        drift_macos_set_close_guard($windowHandle, $armed);
    }

    public function setTitle(int $windowHandle, string $title): void
    {
        drift_macos_set_title($windowHandle, $title);
    }

    public function setMinSize(int $windowHandle, int $width, int $height): void
    {
        // 入参是逻辑像素；NSWindow 的 minSize 是点，桥再按 backing 除回去。
        $dpr = MacosDpr::of($windowHandle);

        drift_macos_set_min_size(
            $windowHandle,
            (int) round($width * $dpr),
            (int) round($height * $dpr),
        );
    }

    public function applyMaterial(int $windowHandle, WindowMaterial $material): void
    {
        // NSVisualEffectView 未接；不假装应用了材质。
    }

    public function materialCapabilities(int $windowHandle): WindowMaterialCapabilities
    {
        return WindowMaterialCapabilities::fromBits(0);
    }

    public function setFrameless(int $windowHandle, int $dragHeight): void
    {
        drift_macos_set_frameless(
            $windowHandle,
            (int) round($dragHeight * MacosDpr::of($windowHandle)),
        );
    }

    public function beginDrag(int $windowHandle): void
    {
        drift_macos_begin_drag($windowHandle);
    }

    public function minimize(int $windowHandle): void
    {
        drift_macos_minimize($windowHandle);
    }

    public function maximizeToggle(int $windowHandle): void
    {
        drift_macos_maximize_toggle($windowHandle);
    }

    public function clientSize(int $windowHandle): Size
    {
        $raw = drift_macos_client_size($windowHandle);
        $dpr = MacosDpr::of($windowHandle);

        return Size::of(
            (float) ((int) ($raw['w'] ?? 0)) / $dpr,
            (float) ((int) ($raw['h'] ?? 0)) / $dpr,
        );
    }

    public function position(int $windowHandle): ?Point
    {
        // 桥给屏幕左上角坐标系的物理像素；AppKit 的左下原点翻转在桥内做完。
        $raw = drift_macos_window_position($windowHandle);
        $x = $raw['x'] ?? null;
        $y = $raw['y'] ?? null;
        if ($x === null || $y === null) {
            return null;   // 查询失败（死句柄 / 窗口已注销）
        }

        $dpr = MacosDpr::of($windowHandle);

        return Point::of((float) $x / $dpr, (float) $y / $dpr);
    }

    public function place(int $windowHandle, Rect $rect, bool $maximized): void
    {
        $dpr = MacosDpr::of($windowHandle);

        drift_macos_place_window(
            $windowHandle,
            $rect->left * $dpr,
            $rect->top * $dpr,
            $rect->width * $dpr,
            $rect->height * $dpr,
            $maximized,
        );
    }

    public function isMaximized(int $windowHandle): bool
    {
        $state = drift_macos_window_state($windowHandle);

        return (bool) ($state['maximized'] ?? false);
    }

    public function setFullscreen(int $windowHandle, bool $on): void
    {
        drift_macos_set_fullscreen($windowHandle, $on);
    }

    public function isFullscreen(int $windowHandle): bool
    {
        return (bool) (drift_macos_window_state($windowHandle)['fullscreen'] ?? false);
    }

    public function setAlwaysOnTop(int $windowHandle, bool $on): void
    {
        drift_macos_set_topmost($windowHandle, $on);
    }

    public function setCursor(int $windowHandle, CursorShape $shape): void
    {
        // 枚举 value 即桥 ABI 编号；名字→NSCursor 的映射只在桥里一处。
        drift_macos_set_cursor($windowHandle, $shape->value);
    }

    public function pushSemantics(int $windowHandle, array $flatNodes): void
    {
        drift_macos_a11y_push($windowHandle, $flatNodes);
    }

    public function announce(int $windowHandle, string $message, bool $assertive): void
    {
        drift_macos_a11y_announce($windowHandle, $message, $assertive);
    }
}
