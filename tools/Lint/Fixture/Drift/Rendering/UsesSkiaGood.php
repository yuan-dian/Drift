<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Rendering;

use Drift\Rendering\SkiaCanvas;

/** 夹具：**不该响**。Rendering 层是 Skia 子树的允许来源（后端选择在这里）。 */
final class UsesSkiaGood
{
    public function canvas(): SkiaCanvas
    {
        return new SkiaCanvas(10, 10, null, 1.0, null, null);
    }
}
