<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * `lane-owner` 的桩：判据只数 `new ScrollLane(` 的顶层逗号，不需要真实实现。
 *
 * ★ 构造器**不用**提升参数：`dead-widget-property` 会把"声明了没读"的属性报红，
 *   而这里的参数本来就没人读。
 *
 * @api
 */
final class ScrollLane
{
    public function __construct(float $start = 0.0, ?object $fade = null, ?object $owner = null)
    {
    }
}
