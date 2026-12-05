<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Support;

use Drift\Widget\BuildContext;
use Drift\Widget\State;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/** @internal 判据夹具：唯一的状态节点，用例经 {@see CounterApplication::state()} 取用 */
final class CounterState extends State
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
        return Text::make('count=' . $this->count);
    }
}
