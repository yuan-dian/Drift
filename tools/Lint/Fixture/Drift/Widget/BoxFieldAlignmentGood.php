<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 两条出路各一条正例（进盒 / 经 public 方法暴露）⇒ `box-field-alignment` 不该响。
 * 第三条出路（protected 被传递子类读）见 `DeadWidgetPropertySubclassGood.php`。
 */
final class BoxFieldAlignmentGood
{
    private float $inFactory = 1.0;
    private float $exposed = 2.0;

    public function createRenderObject(): object
    {
        return new RenderProbeBox($this->inFactory);
    }

    public function exposed(): float
    {
        return $this->exposed;
    }
}
