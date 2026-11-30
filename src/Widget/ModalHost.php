<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Layout\RenderBox;
use Drift\Layout\RenderModalHost;
use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;

/**
 * 模态宿主（`Modal::build()` 的产物）：盖满客户区 + 画遮罩（`RenderModalHost`）。
 *
 * 面板落位交给子层（`Center`）—— "居中 / 偏上 / 靠右"是组合，不是本控件的开关。
 *
 * @internal `Modal` 的中间层；应用写 `Modal`，不写这个
 */
final class ModalHost extends SingleChildRenderObjectWidget
{
    private ?Color $barrier = null;

    public function __construct(Widget $kid)
    {
        parent::__construct($kid);
    }

    public static function make(Widget $kid): self
    {
        return new self($kid);
    }

    /** 遮罩色（**必须带 alpha**，否则下面全看不见）。 */
    public function barrier(Color $color): static
    {
        $this->mutate();
        $this->barrier = $color;

        return $this;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderModalHost($this->barrier ?? $context->color(ColorToken::Scrim));
    }
}
