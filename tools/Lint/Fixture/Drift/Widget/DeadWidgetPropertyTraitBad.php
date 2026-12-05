<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * use 了特征，但特征不读它 ⇒ 仍然死，`dead-widget-property` 该响。
 *
 * ★ 反例：把"类里有 use"当成"字段被读"就会静默变绿。
 */
trait DeadWidgetPropertyIdleTrait
{
    public function unrelated(): int
    {
        return 0;
    }
}

final class DeadWidgetPropertyTraitBad
{
    use DeadWidgetPropertyIdleTrait;

    private int $orphan = 0;
}
