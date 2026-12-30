<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Errors;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderSpinner;
use Drift\Rendering\ColorToken;

/**
 * 加载指示器 —— `AsyncValue` 四态里 `loading` 那一态的画法（用 `fold()` 画）。
 *
 * ★ 是 `StatefulWidget`：动画相位是纯 UI 态且要跨 build 活 ⇒ 住 `State`；Widget 只持直径。
 * ★ 有态 + 有盒 + 无子的控件走 `createRenderObjectFromState()`，State 直接产盒，省掉一层
 *   Box；有子的（`TextField` / `ScrollView`）继续走 `build()`。
 * ★ 相位由 `Application::frame()` 每帧调 `tickFrame()` 推进，返回 true 让帧时钟不停 ⇒
 *   自己转，卸载后自动停。同步 IO 后端下同栈无帧可渲染，`loading` 态画不出来。
 *
 * @api
 */
final class Spinner extends StatefulWidget
{
    private float $diameter = 24.0;

    public static function make(): self
    {
        return new self();
    }

    /** 逻辑直径（DIP）。约束比它小 ⇒ 按实际盒尺寸缩小绘制，不报 C6 */
    public function diameter(float $diameter): static
    {
        $this->mutate();
        $this->diameter = $diameter;

        return $this;
    }

    public function createState(): State
    {
        return new SpinnerState();
    }

    /**
     * 从 State 直接产盒：无子 ⇒ 走叶子路径。
     *
     * ★ 颜色在这里解析：`Drift\Layout` 不许碰 Theme。
     * ★ `$state` 静态类型是 `State`（签名由基类定死，PHP 不允许收窄），配错不可能发生
     *   （框架按 `createState()` 配对），但 AOT 下不 `instanceof` 窄化就编译不过。
     */
    #[\Override]
    public function createRenderObjectFromState(BuildContext $context, State $state): ?RenderBox
    {
        if (!$state instanceof SpinnerState) {
            Errors::report('SpinnerState 只能配 Spinner（框架内部不变量被破坏）');
        }

        $step = $state instanceof SpinnerState ? $state->step() : 0;

        return new RenderSpinner(
            $this->diameter,
            $step,
            $context->color(ColorToken::Accent),
        );
    }

    /**
     * 直径与颜色不变 ⇒ 复用同一盒、只推进绘制步进（动画不再每帧换盒 + 重排父级）。
     */
    #[\Override]
    public function updateRenderObjectFromState(RenderBox $box, BuildContext $context, State $state): bool
    {
        if (!$box instanceof RenderSpinner || !$state instanceof SpinnerState) {
            return false;
        }

        if (!$box->matchesConfiguration($this->diameter, $context->color(ColorToken::Accent))) {
            return false;
        }

        $box->setStep($state->step());

        return true;
    }
}
