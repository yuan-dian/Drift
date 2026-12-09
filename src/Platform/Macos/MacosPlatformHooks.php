<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Platform\AbstractPlatformHooks;

/**
 * macOS 没有模态尺寸循环的同步回叫：`windowDidResize:` 走正常事件泵，
 * 重绘由 `EventLoop` 驱动，所以 resize pump 这一槽是空实现。
 */
final class MacosPlatformHooks extends AbstractPlatformHooks
{
    public function setResizePump(?\Closure $pump): void
    {
    }
}
