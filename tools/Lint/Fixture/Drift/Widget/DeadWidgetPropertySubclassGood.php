<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * protected 被**传递子类**读 ⇒ 活，`dead-widget-property` 与 `box-field-alignment`
 * 都不该响（第三条出路：基类声明、子类消费 —— `ToggleBase::$radioGroup` 的形状）。
 */
abstract class DeadWidgetPropertyBaseGood
{
    protected int $shared = 0;

    public function createRenderObject(): object
    {
        return new RenderProbeBox();
    }
}

final class DeadWidgetPropertyChildGood extends DeadWidgetPropertyBaseGood
{
    public function doubled(): int
    {
        return $this->shared * 2;
    }
}
