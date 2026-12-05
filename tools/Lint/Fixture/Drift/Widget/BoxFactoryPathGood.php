<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 两条合法造盒路径各一处 ⇒ `box-factory-path` 一条都不该响。
 *
 * ★ 同文件的 `BoxFactoryPathSidecar` 不造盒：造盒点位没按类区间归属时，
 *   上面那两个 `new` 会被它认领成"不在 createRenderObject 内"。
 */
final class BoxFactoryPathGood
{
    public function createRenderObject(): object
    {
        return new RenderProbeBox();
    }

    public function createRenderObjectFromState(): ?object
    {
        return new RenderProbeBox();
    }
}

final class BoxFactoryPathSidecar
{
    public string $label = 'no box here';
}
