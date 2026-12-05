<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

use Drift\Rendering\BoxStyle;

/**
 * 有态产盒控件走 `createRenderObjectFromState()` —— 另一条工厂路径也要判。
 */
final class BoxStyleStorageStateBad
{
    private BoxStyle $style;

    public function createRenderObjectFromState(): ?object
    {
        return $this->style->isBlank() ? null : new RenderProbeBox();
    }
}
