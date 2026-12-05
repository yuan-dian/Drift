<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * protected 有子类，但子类不读 ⇒ 仍然死，`dead-widget-property` 该响。
 */
abstract class DeadWidgetPropertyBaseBad
{
    protected int $unread = 0;
}

final class DeadWidgetPropertyChildBad extends DeadWidgetPropertyBaseBad
{
    public function label(): string
    {
        return 'child';
    }
}
