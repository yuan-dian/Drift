<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

use Drift\Rendering\SkiaContext;

/**
 * 夹具：**该响**。Widget 层不得依赖 Skia 子树的任何类型 —— 这里用 `SkiaContext`
 * （不是 `SkiaCanvas`，与 `backend-branch` 的短名射程不重叠）。
 */
final class UsesSkia
{
    public function context(): SkiaContext
    {
        return new SkiaContext();
    }
}
