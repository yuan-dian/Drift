<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 造盒抽到 helper 里 ⇒ `box-factory-path` 该响（第二条造盒路径）。
 */
final class BoxFactoryPathBad
{
    public function createRenderObject(): object
    {
        return $this->elsewhere();
    }

    private function elsewhere(): object
    {
        return new RenderProbeBox();
    }
}
