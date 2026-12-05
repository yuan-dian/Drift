<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 私有字段没人读 ⇒ `dead-widget-property` 该响。
 */
final class DeadWidgetPropertyBad
{
    private int $dead = 0;

    public function label(): string
    {
        return 'dead';
    }
}
