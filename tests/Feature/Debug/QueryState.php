<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Debug;

use Drift\Widget\BuildContext;
use Drift\Widget\State;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/** @internal 判据夹具：`build()` 每次产出新的 `Text`，于是子元素走 update → rebuild */
final class QueryState extends State
{
    public int $count = 0;

    public function increment(): void
    {
        $this->setState(function (): void {
            ++$this->count;
        });
    }

    public function build(BuildContext $ctx): Widget
    {
        return Text::make('q=' . $this->count);
    }
}
