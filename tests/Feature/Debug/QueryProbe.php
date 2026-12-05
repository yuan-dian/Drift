<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Debug;

use Drift\Widget\State;
use Drift\Widget\StatefulWidget;

/** @internal 判据夹具：把 {@see QueryState} 挂进树里 */
final class QueryProbe extends StatefulWidget
{
    public function createState(): State
    {
        return new QueryState();
    }
}
