<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use function drift_macos_dpi;

/**
 * 窗口 → DPR。macOS 版，与 Win32 / X11 同职责。
 *
 * ★ 全仓唯一换算入口：clientSize / position / setMinSize / scale / resize 事件
 *   都走这里，不许各写 `/ 1.0` 字面量。
 * ★ 桥返回的已经是 **backingScaleFactor 本身**（1.0 = 非 Retina，2.0 = Retina），
 *   不是 DPI —— AppKit 的度量单位天然是点，没有"每英寸多少像素"这一层。
 *   故这里不做 `Scale::fromDpi()` 折算，只做兜底。
 * ★ 不缓存：窗口在 Retina 与外接屏之间拖动时 backingScaleFactor 会变，
 *   缓存就得配失效逻辑。
 *
 * @internal 平台实现；业务代码用 Screen::scale()
 */
final class MacosDpr
{
    /** 读不到桥（纯 PHP 单测）/ 无效句柄 ⇒ 1.0 */
    public static function of(int $windowHandle): float
    {
        if ($windowHandle <= 0 || !\function_exists('drift_macos_dpi')) {
            return 1.0;
        }

        return self::fromBacking((float) drift_macos_dpi($windowHandle));
    }

    /** backingScaleFactor → DPR，带兜底；独立出来只为可测（桥函数注入不进去）。 */
    public static function fromBacking(float $backing): float
    {
        return $backing > 0.0 ? $backing : 1.0;
    }
}
