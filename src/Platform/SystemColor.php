<?php
declare(strict_types=1);

namespace Drift\Platform;

/**
 * 系统色槽位（`drift_win_system_color()` / `drift_macos_system_color()` 的入参）。
 *
 * ★ 值是 Drift 自己的槽号，不是 Win32 的 `COLOR_*` 宏值：C++ 侧 switch 把槽号
 *   映射到各平台的颜色 API，换平台时 PHP 侧不用改数字。桥解析失败（未知槽位 /
 *   取不到色）返回 `-1`，端口层折成 `null` 走 forced-colors 兜底。X11 没有标准
 *   系统色来源，不实现本槽位。
 *
 * @api platform
 */
final class SystemColor
{
    public const int WINDOW = 0;
    public const int WINDOW_TEXT = 1;
    public const int BUTTON_FACE = 2;
    public const int HOTLIGHT = 3;
}
