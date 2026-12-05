<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 私有字段被**特征**读 ⇒ 活，`dead-widget-property` 不该响。
 *
 * ★ 读点范围只算本类体的话，`Widget.php` 那 22 个"被特征消费"的字段会整片报死。
 */
trait DeadWidgetPropertyReader
{
    public function readIt(): int
    {
        return $this->used;
    }
}

final class DeadWidgetPropertyTraitGood
{
    use DeadWidgetPropertyReader;

    private int $used = 3;
}
