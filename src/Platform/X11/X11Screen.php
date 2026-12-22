<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Platform\Monitor;
use Drift\Platform\Screen;
use Drift\Theme\SystemAppearance;
use Drift\Theme\SystemTheme;

use function drift_x11_monitors;
use function drift_x11_refresh_rate;

/**
 * X11 屏幕端口。缩放读 Xft.dpi / XSETTINGS（每屏一值，非 per-monitor），
 * 视口按客户区现读；换算统一走 {@see X11Dpr}。
 *
 * ★ 主题走 XSettings（暗色 / 高对比度两轴）+ 环境变量兜底，变化由
 *   X11Platform 的 `theme` 事件触发失效；详见 {@see X11Appearance}。
 *   没有系统色 API 时不伪造颜色，HC 时由 ThemeData 的 forced-colors 兜底配色接住。
 *
 * @internal 平台实现；应用只认 Drift\Platform\Screen
 */
final class X11Screen implements Screen
{
    public function __construct(
        private readonly X11WindowHost $windows,
        private readonly int $handle,
    ) {
    }

    public function scale(): float
    {
        return X11Dpr::of($this->handle);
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
        return X11Appearance::current()->theme;
    }

    public function appearance(): SystemAppearance
    {
        return X11Appearance::current();
    }

    public function refreshRate(): ?float
    {
        if ($this->handle <= 0 || !\function_exists('drift_x11_refresh_rate')) {
            return null;
        }
        $hz = drift_x11_refresh_rate($this->handle);

        return \is_finite($hz) && $hz > 1.0 ? $hz : null;
    }

    /**
     * 枚举 RandR 1.5 / Xinerama，缺失时退到 root 单屏。
     *
     * ★ `workArea` 由桥逐屏扣面板 strut（`_NET_WM_STRUT_PARTIAL`），无 strut 时退
     *   `_NET_WORKAREA` 与每屏求交；两者都没有才是 bounds。
     *
     * @return list<Monitor>
     */
    public function monitors(): array
    {
        if (!\function_exists('drift_x11_monitors')) {
            return [];
        }

        $out = [];
        foreach (drift_x11_monitors() as $row) {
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
