<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Platform\Monitor;
use Drift\Platform\Screen;
use Drift\Platform\SystemColor;
use Drift\Rendering\Color;
use Drift\Theme\SystemAppearance;
use Drift\Theme\SystemTheme;

use function drift_win_high_contrast;
use function drift_win_monitors;
use function drift_win_refresh_rate;
use function drift_win_system_color;
use function drift_win_system_dark;

/**
 * Win32 屏幕端口：DPI / 视口 / 系统主题。
 *
 * ★ 不缓存 `scale()`：跨屏拖动 DPI 会变，缓存要配失效逻辑；而读 DPI 只是一次
 *   `GetDpiForWindow`，便宜调用不值得换一致性风险。无状态 ⇒ 每次新建即可。
 * ★ 句柄是构造参数而非问 `Win32WindowHost::handle()`：后者是"最后建的窗"，
 *   多窗口下会读到同一份 DPI / 客户区。
 * ★ `viewport()` 是逻辑像素的紧约束；物理量化只在 `RenderSurface::resize()` 一处。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\Screen`
 */
final class Win32Screen implements Screen
{
    /**
     * @param Win32WindowHost $windows 只为复用它的 `clientSize()`（已含逻辑像素换算）
     * @param int $handle 这块屏幕属于**哪个窗口**
     */
    public function __construct(
        private readonly Win32WindowHost $windows,
        private readonly int $handle,
    ) {
    }

    public function scale(): float
    {
        // 句柄无效 / 桥读不到 DPI 的兜底都在 `Dpr::of()` 里（唯一入口）。
        return Dpr::of($this->handle);
    }

    public function viewport(): BoxConstraints
    {
        if ($this->handle <= 0) {
            return BoxConstraints::tight(Size::zero());
        }

        // clientSize() 已经是逻辑像素（换算在 Win32WindowHost 里走 Scale）
        $size = $this->windows->clientSize($this->handle);

        // "最小化 ⇒ 0×0"由平台侧保证（`drift_win_client_size` 对 `IsIconic` 报 0×0）：
        // 不能指望 `GetClientRect` 给 0 —— 无边框窗最小化后客户区是整窗 160×28，
        // 据此布局会让顶条文字溢出而 Fatal。夹到 0 也避免约束收到负数。
        return BoxConstraints::tight(Size::of(
            max(0.0, $size->width),
            max(0.0, $size->height),
        ));
    }

    public function systemTheme(): SystemTheme
    {
        return drift_win_system_dark() ? SystemTheme::Dark : SystemTheme::Light;
    }

    public function appearance(): SystemAppearance
    {
        $theme = drift_win_system_dark() ? SystemTheme::Dark : SystemTheme::Light;
        if (!drift_win_high_contrast()) {
            return new SystemAppearance($theme, false);
        }

        // HC 时才问系统色：官方要求用 GetSysColor() 的用户选择色，不是应用硬编码。
        return new SystemAppearance(
            $theme,
            true,
            $this->systemColor(SystemColor::WINDOW),
            $this->systemColor(SystemColor::WINDOW_TEXT),
            $this->systemColor(SystemColor::BUTTON_FACE),
            $this->systemColor(SystemColor::HOTLIGHT),
        );
    }

    /** 桥给 0xRRGGBB（COLORREF 的 BGR→RGB 转换在 C++ 侧做完），失败 -1 ⇒ null。 */
    private function systemColor(int $slot): ?Color
    {
        $rgb = drift_win_system_color($slot);
        if ($rgb < 0) {
            return null;
        }

        return Color::fromRgb(($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
    }

    public function refreshRate(): ?float
    {
        if ($this->handle <= 0 || !\function_exists('drift_win_refresh_rate')) {
            return null;
        }
        $hz = drift_win_refresh_rate($this->handle);

        return \is_finite($hz) && $hz > 1.0 ? $hz : null;
    }

    /**
     * 枚举显示器：桥给**物理**像素 + 每屏 DPI，这里只组装值对象。
     *
     * ★ 不在这里除 `scale`：`Monitor` 的契约是"物理像素 + 该屏缩放"，
     *   换算归调用方（全屏要物理、布局要逻辑，一个除好的值满足不了两方）。
     */
    public function monitors(): array
    {
        $out = [];
        foreach (drift_win_monitors() as $raw) {
            $out[] = new Monitor(
                new Rect(
                    (float) ($raw['x'] ?? 0),
                    (float) ($raw['y'] ?? 0),
                    (float) ($raw['w'] ?? 0),
                    (float) ($raw['h'] ?? 0),
                ),
                new Rect(
                    (float) ($raw['wx'] ?? 0),
                    (float) ($raw['wy'] ?? 0),
                    (float) ($raw['ww'] ?? 0),
                    (float) ($raw['wh'] ?? 0),
                ),
                (float) ($raw['scale'] ?? 1.0),
                (bool) ($raw['primary'] ?? false),
            );
        }

        return $out;
    }
}
