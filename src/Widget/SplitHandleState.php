<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Errors;
use Drift\Geometry\Axis;
use Drift\Geometry\FlexAlign;
use Drift\Geometry\MainAlign;
use Drift\Input\CursorShape;
use Drift\Input\PointerEvent;
use Drift\Rendering\ColorToken;

/**
 * `SplitHandle` 的渲染态：悬停高亮 + 拖动位移。
 *
 * ★ 位移用**上次位置差**而不是 `absoluteOrigin`：增量本来就不需要原点，而算原点
 *   要沿父链累加（`Slider` 那样做是因为它要"点在轨道上的绝对位置"）。
 * ★ 线用 `Row` / `Column` 的 `main(Center)` 居中，不新造渲染盒 —— 一条线不值得
 *   再开一个 `RenderDivider` 的纵向分支。
 *
 * @api
 */
final class SplitHandleState extends State
{
    private bool $hovered = false;

    /** 上一次指针位置（主轴坐标）；`null` = 没在拖 */
    private ?float $last = null;

    public function build(BuildContext $ctx): Widget
    {
        $handle = $this->widget();
        if (!$handle instanceof SplitHandle) {
            Errors::report('SplitHandleState 只能配 SplitHandle（框架内部不变量被破坏）');

            return SizedBox::make();
        }

        $horizontal = $handle->axisValue() === Axis::Horizontal;
        $lineThickness = $handle->lineThicknessValue();
        $thickness = $handle->thicknessValue();

        $line = SizedBox::make()
            ->background($ctx->color($this->hovered ? ColorToken::Accent : ColorToken::Border));
        if ($horizontal) {
            $line->width($lineThickness);
        } else {
            $line->height($lineThickness);
        }

        // 可拖区吃满主轴、线在中间：`main(Center)` 定位置，`cross(Stretch)` 让线
        //   贯通交叉轴（横排分隔条的高度 = 两侧内容的高度）。
        if ($horizontal) {
            return $this->wire(
                Row::make()
                    ->main(MainAlign::Center)
                    ->cross(FlexAlign::Stretch)
                    ->children([$line])
                    ->width($thickness),
                true,
            );
        }

        return $this->wire(
            Column::make()
                ->main(MainAlign::Center)
                ->cross(FlexAlign::Stretch)
                ->children([$line])
                ->height($thickness),
            false,
        );
    }

    /** 挂光标 / 悬停 / 拖动。`$horizontal` 由调用方给，免得每处重算轴向 */
    private function wire(Widget $root, bool $horizontal): Widget
    {
        $handle = $this->widget();

        // 没人接位移 ⇒ 整条交互链都不挂：光标是"这里能拖"的承诺，空许比不能拖更像 bug。
        if (!$handle instanceof SplitHandle || $handle->dragHandler() === null) {
            return $root;
        }

        $root->cursor($horizontal ? CursorShape::SizeWE : CursorShape::SizeNS);

        $root->hover(function (bool $entered): void {
            if ($this->hovered !== $entered) {
                $this->setState(function () use ($entered): void {
                    $this->hovered = $entered;
                });
            }
        });

        $root->pointer(function (PointerEvent $event, Element $self) use ($horizontal): ?CursorShape {
            return $this->track($event, $horizontal);
        }, ownsPress: true);

        return $root;
    }

    private function track(PointerEvent $event, bool $horizontal): ?CursorShape
    {
        $cursor = $horizontal ? CursorShape::SizeWE : CursorShape::SizeNS;

        if ($event->isDown()) {
            $this->last = $horizontal ? $event->x : $event->y;

            return $cursor;
        }

        if ($event->isMove()) {
            $current = $horizontal ? $event->x : $event->y;
            $last = $this->last;

            if ($last === null) {
                // 没接过按下就收到 move（捕获丢了 / 刚重建）：重新起算，不猜位移
                $this->last = $current;

                return $cursor;
            }

            $this->last = $current;
            $delta = $current - $last;

            if ($delta !== 0.0) {
                $this->emit($delta);
            }

            return $cursor;
        }

        if ($this->last !== null) {
            $this->last = null;
            $this->finish();
        }

        return null;
    }

    private function emit(float $delta): void
    {
        $handle = $this->widget();
        if (!$handle instanceof SplitHandle) {
            return;
        }

        $handler = $handle->dragHandler();
        if ($handler !== null) {
            $handler($delta);
        }
    }

    private function finish(): void
    {
        $handle = $this->widget();
        if (!$handle instanceof SplitHandle) {
            return;
        }

        $handler = $handle->dragEndHandler();
        if ($handler !== null) {
            $handler();
        }
    }
}
