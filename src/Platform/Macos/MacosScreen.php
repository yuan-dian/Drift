<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Platform\Monitor;
use Drift\Platform\Screen;
use Drift\Platform\SystemColor;
use Drift\Rendering\Color;
use Drift\Theme\SystemAppearance;
use Drift\Theme\SystemTheme;

use function drift_macos_monitors;
use function drift_macos_refresh_rate;
use function drift_macos_system_color;

/**
 * macOS 屏幕端口。缩放读窗口的 backingScaleFactor（per-window：拖到外接
 * 非 Retina 屏会变），视口按客户区现读；换算统一走 {@see MacosDpr}。
 *
 * ★ 主题两轴来自 NSApp.effectiveAppearance + 增强对比度设置，变化由
 *   MacosPlatform 的 `theme` 事件触发失效；详见 {@see MacosAppearance}。
 *   系统色只在 HC 时问（与 Win32 同口径），非 HC 不读，避免把外观色当主题色。
 *
 * @internal 平台实现；应用只认 Drift\Platform\Screen
 */
final class MacosScreen implements Screen
{
    public function __construct(
        private readonly MacosWindowHost $windows,
        private readonly int $handle,
    ) {
    }

    public function scale(): float
    {
        return MacosDpr::of($this->handle);
    }

    public function viewport(): BoxConstraints
    {
        if ($this->handle <= 0) {
            return BoxConstraints::tight(Size::zero());
        }

        $size = $this->windows->clientSize($this->handle);

        return BoxConstraints::tight(Size::of(
            max(0.0, $size->width),
            max(0.0, $size->height),
        ));
    }

    public function systemTheme(): SystemTheme
    {
        return MacosAppearance::current()->theme;
    }

    public function appearance(): SystemAppearance
    {
        $appearance = MacosAppearance::current();
        if (!$appearance->highContrast || !\function_exists('drift_macos_system_color')) {
            return $appearance;
        }

        // HC 时才问系统色：官方要求用用户选的颜色，不是应用硬编码（与 Win32 同口径）。
        return new SystemAppearance(
            $appearance->theme,
            true,
            $this->systemColor(SystemColor::WINDOW),
            $this->systemColor(SystemColor::WINDOW_TEXT),
            $this->systemColor(SystemColor::BUTTON_FACE),
            $this->systemColor(SystemColor::HOTLIGHT),
        );
    }

    /** 桥给 0xRRGGBB，失败 -1 ⇒ null（不把黑当系统色，让 forced-colors 兜底）。 */
    private function systemColor(int $slot): ?Color
    {
        $rgb = drift_macos_system_color($slot);
        if ($rgb < 0) {
            return null;
        }

        return Color::fromRgb(($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
    }

    public function refreshRate(): ?float
    {
        if ($this->handle <= 0 || !\function_exists('drift_macos_refresh_rate')) {
            return null;
        }
        $hz = drift_macos_refresh_rate($this->handle);

        return \is_finite($hz) && $hz > 1.0 ? $hz : null;
    }

    /**
     * 枚举 `NSScreen.screens`：桥给左上原点像素（bounds + visibleFrame）。
     *
     * ★ 混合缩放（主屏 1x + 副屏 2x）下位置 / 尺寸统一按主屏 factor 折算（同一
     *   全局空间），`scale` 仍报本屏真实 factor —— 详见 {@see Monitor} 的例外说明。
     *
     * @return list<Monitor>
     */
    public function monitors(): array
    {
        if (!\function_exists('drift_macos_monitors')) {
            return [];
        }

        $out = [];
        foreach (drift_macos_monitors() as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $out[] = new Monitor(
                new Rect(
                    (float) ($row['x'] ?? 0),
                    (float) ($row['y'] ?? 0),
                    (float) ($row['w'] ?? 0),
                    (float) ($row['h'] ?? 0),
                ),
                new Rect(
                    (float) ($row['wx'] ?? ($row['x'] ?? 0)),
                    (float) ($row['wy'] ?? ($row['y'] ?? 0)),
                    (float) ($row['ww'] ?? ($row['w'] ?? 0)),
                    (float) ($row['wh'] ?? ($row['h'] ?? 0)),
                ),
                (float) ($row['scale'] ?? 1.0),
                (bool) ($row['primary'] ?? false),
            );
        }

        return $out;
    }
}
