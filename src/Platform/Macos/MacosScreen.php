<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Platform\Screen;
use Drift\Theme\SystemAppearance;
use Drift\Theme\SystemTheme;

/**
 * macOS 屏幕端口。缩放读窗口的 backingScaleFactor（per-window：拖到外接
 * 非 Retina 屏会变），视口按客户区现读；换算统一走 {@see MacosDpr}。
 *
 * ★ 主题两轴来自 NSApp.effectiveAppearance + 增强对比度设置，变化由
 *   MacosPlatform 的 `theme` 事件触发失效；详见 {@see MacosAppearance}。
 *   没有系统色 API 时不伪造颜色，HC 时由 ThemeData 的 forced-colors 兜底配色接住。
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
        return MacosAppearance::current();
    }

    /**
     * 未接（M1）：`NSScreen.screens` 要 ObjC++ 桥；等 macOS 真机验收时一起接。
     * 空数组 = 平台没接（契约如此），调用方退化到"只有当前窗口所在屏"。
     */
    public function monitors(): array
    {
        return [];
    }
}
