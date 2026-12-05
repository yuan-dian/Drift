<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 两个类有**同名字段**，一个死一个活 ⇒ 只该报死的那一个。
 *
 * ★ 反例：读点按字段名全仓收集，`$dup` 会被下面那个活字段救活，死字段静默变绿。
 */
final class DeadWidgetPropertyDupDead
{
    private int $dup = 0;

    public function label(): string
    {
        return 'dead';
    }
}

final class DeadWidgetPropertyDupAlive
{
    private int $dup = 1;

    public function value(): int
    {
        return $this->dup;
    }
}
