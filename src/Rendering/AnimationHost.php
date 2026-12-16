<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Core\Pipeline;

/**
 * 动画宿主的最小能力：报出自己所属管线。
 *
 * ★ 起飞时从宿主反查管线，不读 `Pipeline::current()` —— 后者由帧入口切换，
 *   多窗交错时会把 A 窗节点登记进 B 窗活跃表（动画静默不推进）。
 * @internal
 */
interface AnimationHost
{
    public function pipelineOf(): Pipeline;
}
