<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 字段只被 private 方法读 ⇒ 既不进盒也没暴露 ⇒ `box-field-alignment` 该响。
 * `dead-widget-property` 不该响：它确实被读了。
 */
final class BoxFieldAlignmentBad
{
    private float $orphan = 1.0;

    public function createRenderObject(): object
    {
        return new RenderProbeBox();
    }

    private function peek(): float
    {
        return $this->orphan;
    }
}
