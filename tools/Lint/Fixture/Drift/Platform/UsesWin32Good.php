<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Platform;

use Drift\Platform\Win32\Win32Platform;

/** 夹具：**不该响**。Platform 层是平台实现的允许来源（PlatformFactory 在这里选）。 */
final class UsesWin32Good
{
    public function platform(): ?Win32Platform
    {
        return null;
    }
}
