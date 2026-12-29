<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\App;

use Drift\Platform\Win32\Win32Platform;

/** 夹具：**该响**。App 层只认 Platform 端口，具体平台实现只有 PlatformFactory 能选。 */
final class UsesWin32
{
    public function platform(): ?Win32Platform
    {
        return null;
    }
}
