<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

use Drift\Widget\ScrollLane;

/**
 * 构造滚动轴少传宿主：滚过之后没人 requestFrame()，条永远全亮。
 */
final class LaneOwnerBad
{
    public function lane(): ScrollLane
    {
        return new ScrollLane(0.0, null);
    }
}
