<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 造盒点位的落点。W1/W2 只认 `Render*` 前缀与 `createRenderObject` 方法名，
 * 不需要真实的盒 —— 这三条判据是 token 级的。
 */
final class RenderProbeBox
{
    public function __construct(public float $value = 0.0)
    {
    }
}
