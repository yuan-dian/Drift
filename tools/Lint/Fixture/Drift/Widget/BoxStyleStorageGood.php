<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

use Drift\Rendering\BoxStyle;

/**
 * 两个反例：`box-style-storage` 都不该响。
 * ① 产盒控件的 BoxStyle 只作方法返回类型（派生，不是存储）；
 * ② 非产盒控件即使持有 BoxStyle 字段也不归这条管 —— 它没有第二份**盒**样式可写。
 */
final class BoxStyleStorageGood
{
    public function createRenderObject(): object
    {
        return new RenderProbeBox();
    }

    public function resolveBoxStyle(): BoxStyle
    {
        return new BoxStyle();
    }
}

final class BoxStyleStorageNonBoxGood
{
    private BoxStyle $style;

    public function __construct()
    {
        $this->style = new BoxStyle();
    }
}
