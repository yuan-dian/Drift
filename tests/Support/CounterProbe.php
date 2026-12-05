<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Support;

use Drift\Widget\State;
use Drift\Widget\StatefulWidget;

/** @internal 判据夹具：把 {@see CounterState} 挂进树里 */
final class CounterProbe extends StatefulWidget
{
    public function createState(): State
    {
        return new CounterState();
    }
}
