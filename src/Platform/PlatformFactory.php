<?php
declare(strict_types=1);

namespace Drift\Platform;

use Drift\Platform\Macos\MacosPlatform;
use Drift\Platform\Win32\Win32Platform;
use Drift\Platform\X11\X11Platform;
use Drift\Rendering\RenderBackend;

/**
 * 当前平台实现的选择（A263）：全框架唯一提到具体平台实现类的地方。
 *
 * 应用组合根只写 `PlatformFactory::create()`，不认识平台名；换平台 = 换产物里编进来的桥。
 * 按桥函数探测而不是 `PHP_OS_FAMILY`：问的是"这套产物里编进了哪套桥"，与
 * `RenderBackend::resolve()` 同手法。三套桥都没有（纯解释器 / 漏编桥）⇒ 抛异常。
 *
 * ★ AOT 下只有当前平台的实现目录进 sources，其余两个 `new` 只留在死分支里
 *   （tpc 不校验未注册类的 `new`，运行期按类名查找；A263 已记）。
 *
 * @api platform
 */
final class PlatformFactory
{
    public static function create(?RenderBackend $renderer = null): Platform
    {
        if (\function_exists('drift_win_create')) {
            return new Win32Platform($renderer);
        }

        if (\function_exists('drift_x11_create')) {
            return new X11Platform($renderer);
        }

        if (\function_exists('drift_macos_create')) {
            return new MacosPlatform($renderer);
        }

        throw new \LogicException(
            '没有可用的平台桥（' . \PHP_OS_FAMILY . '）—— 产物未编入 win32 / x11 / macos 任一桥',
        );
    }
}
