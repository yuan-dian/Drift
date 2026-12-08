<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Theme\SystemAppearance;
use Drift\Theme\SystemTheme;

use function drift_macos_system_appearance;

/**
 * macOS 系统外观快照的一次进程内缓存。
 *
 * ★ 两轴各有独立来源：暗色读 `NSApp.effectiveAppearance`（跟随 App 级 override，
 *   比 `NSAppearance.currentDrawingAppearance` 更接近"用户选了什么"）；
 *   高对比度读 `NSWorkspace.accessibilityDisplayShouldIncreaseContrast`
 *   （对应系统设置里的「增强对比度」）。
 * ★ 缓存是为了不让 `appearance()` 每帧过桥；失效由 MacosPlatform 收到 `theme`
 *   事件时调用 {@see invalidate()}，不是定时器重试。纯 PHP 单测里桥函数不存在，
 *   返回 Light —— 未实现 ≠ 系统就是浅色。
 *
 * @internal 平台实现；应用只认 SystemAppearance
 */
final class MacosAppearance
{
    private static ?SystemAppearance $snapshot = null;

    public static function current(): SystemAppearance
    {
        if (self::$snapshot === null) {
            /** @var array{dark?: mixed, high_contrast?: mixed} $raw */
            $raw = \function_exists('drift_macos_system_appearance')
                ? (array) drift_macos_system_appearance()
                : [];
            self::$snapshot = self::fromBridge($raw);
        }

        return self::$snapshot;
    }

    public static function invalidate(): void
    {
        self::$snapshot = null;
    }

    /**
     * 桥数组 → 框架类型。纯函数，允许单测直接喂变异体。
     *
     * @param array{dark?: mixed, high_contrast?: mixed} $raw
     */
    public static function fromBridge(array $raw): SystemAppearance
    {
        $dark = (bool) ($raw['dark'] ?? false);
        $highContrast = (bool) ($raw['high_contrast'] ?? false);

        // 与 X11 同口径：不编造用户没选过的系统色；HC 时由 ThemeData 的
        // forced-colors 兜底配色接住。
        return new SystemAppearance(
            $dark ? SystemTheme::Dark : SystemTheme::Light,
            $highContrast,
        );
    }
}
