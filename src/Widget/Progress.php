<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Input\SemanticsRole;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderProgress;
use Drift\Rendering\ColorToken;
use Drift\Rendering\ProgressStyle;

/**
 * 进度条：确定性进度读数（`0..1` 夹取）。
 *
 * ★ 受控值，不自持状态：值由应用给，控件不接管"任务跑完"；不知道该转多久用 `Spinner`。
 * ★ 值转成千分比整数再进渲染盒（跨平台确定性优先）。夹取而非报错：浮点尾巴
 *   `1.0 + 1e-16` 不该让整页崩掉；负数与 NaN 归零，≥1 归满。
 * ★ 语义给 `role=progress` + `value=「37%」`：读屏 / UIA 要能报进度。
 * ★ 默认吃满授予宽度，`width()` 给固定宽度（与 `Divider` 同规则）。
 *
 * @api
 */
final class Progress extends RenderBoxWidget
{
    /** 千分比（0..1000）—— 渲染盒读这个，不是读 0..1 的 float */
    private int $permille = 0;

    private float $height = 8.0;

    /** `<= 0` = 吃满授予宽度 */
    private float $width = 0.0;

    public function __construct(float $value = 0.0)
    {
        // ★ 必须调：`Widget::__construct()` 里初始化 `$mods`（修饰值对象，永远非空）。
        parent::__construct();

        $this->setPermille($value);
        $this->refreshSemantics();
    }

    public static function make(float $value = 0.0): self
    {
        return new self($value);
    }

    /** 进度（`0..1`，超出即夹取） */
    public function value(float $value): static
    {
        $this->mutate();
        $this->setPermille($value);
        $this->refreshSemantics();

        return $this;
    }

    /** 条高（逻辑像素，默认 8） */
    public function height(float $height): static
    {
        $this->mutate();
        $this->height = $height;

        return $this;
    }

    /** 固定宽度；`<= 0`（默认）= 吃满授予宽度 */
    public function width(float $width): static
    {
        $this->mutate();
        $this->width = $width;

        return $this;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderProgress(
            new ProgressStyle(
                $context->color(ColorToken::Accent),
                $context->color(ColorToken::Border),
                $this->height,
            ),
            $this->permille,
            $this->width,
        );
    }

    private function setPermille(float $value): void
    {
        if (!($value > 0.0)) {
            $this->permille = 0; // 负数 / 0 / NaN 一律归零

            return;
        }
        if ($value >= 1.0) {
            $this->permille = RenderProgress::SCALE; // 满

            return;
        }

        $this->permille = (int) round($value * RenderProgress::SCALE);
    }

    /**
     * 语义：`role=progress`，`value` = "37%" 这种读数。
     * name 给 null：进度条是裸读数；要语境由调用方包进带 name 的父控件
     * （不做语义合并，不预先发明"父子拼名字"的规则）。
     */
    private function refreshSemantics(): void
    {
        $percent = (int) round($this->permille / 10.0);
        $this->semantics(SemanticsRole::Progress, null, $percent . '%');
    }
}
