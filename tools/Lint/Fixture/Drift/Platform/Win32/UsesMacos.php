<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Platform\Win32;

use Drift\Platform\Macos\MacosPlatform;

/** 夹具：**该响**。同层 OS 实现目录仍不得跨 OS 互引（Win32 不得用 Macos）。 */
final class UsesMacos
{
    public function platform(): ?MacosPlatform
    {
        return null;
    }
}
