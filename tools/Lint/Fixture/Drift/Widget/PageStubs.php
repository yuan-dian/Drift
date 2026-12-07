<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * `page-self-widget` 的谱系桩：`Page` 是 `State` 的子类，`widget()` 返回宿主壳。
 *
 * @api
 */
abstract class State
{
    public function widget(): object
    {
        return $this;
    }
}

/**
 * @api
 */
abstract class Page extends State
{
}
