<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Platform\Win32;

use Drift\Platform\Win32\Win32Platform;

/** 夹具：**不该响**。同 OS 目录内的实现互引是允许的。 */
final class UsesWin32Self
{
    public function platform(): ?Win32Platform
    {
        return null;
    }
}
