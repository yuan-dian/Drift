<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\Point;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Rendering\BoxChrome;
use Drift\Rendering\BoxShadow;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Canvas;
use Drift\Rendering\Color;
use Drift\Rendering\ShadowPainter;

/**
 * 浮层面板的渲染盒：单子代理，给内容（菜单项 / 模态）加三层 chrome。
 *
 * ★ 投影画到自己矩形之外（BoxStyle 只管盒内）⇒ 盒尺寸 = 面板 + 2×shadowBlur，
 *   面板矩形内缩 shadowBlur；`Frame` 夹紧用的是面板矩形，不是含留白的盒。
 * ★ 统一宽 = max(minWidth, 最宽子项自然宽)：菜单项要整行可点，行内 `Spacer`
 *   只在有界宽下才撑得开 ⇒ 先量成统一宽，再以 tight 宽 / loose 高布局。
 *   量宽走 `intrinsicWidth()`，`Canvas` 没有 measureText。
 *
 * @api
 */
final class RenderPopupPanel extends RenderProxyBox
{
    /**
     * @param float $shadowBlur 投影模糊半径（**逻辑像素**，同时决定 `2×` 该值的盒内留白；
     *                          `0` = 不画投影）。与 `Elevation` 的浓度档位不是同一把尺子。
     */
    public function __construct(
        private readonly EdgeInsets $padding = new EdgeInsets(0.0, 0.0, 0.0, 0.0),
        private readonly float $minWidth = 0.0,
        private readonly float $shadowBlur = 6.0,
        private readonly BoxStyle $style = new BoxStyle(),
        private readonly float $maxHeight = 0.0,
    ) {
    }

    /** 面板矩形（**不含**投影留白）在盒内的位置与尺寸 —— `Frame` 夹紧用 */
    public function panelRect(): Rect
    {
        $size = $this->size ?? new Size(0.0, 0.0);
        $e = $this->shadowBlur;

        return Rect::fromLtrb($e, $e, max($e, $size->width - $e), max($e, $size->height - $e));
    }

    /** 内容原点（盒坐标系）—— 框选 / 调试用 */
    public function contentOrigin(): Point
    {
        return new Point(
            $this->shadowBlur + $this->padding->left,
            $this->shadowBlur + $this->padding->top,
        );
    }

    protected function performLayout(BoxConstraints $constraints): Size
    {
        $e = $this->shadowBlur;
        $child = $this->child;

        if ($child === null) {
            return $constraints->constrain(new Size(2.0 * $e, 2.0 * $e));
        }

        // 内容自然宽（不含内边距）⇒ 面板宽；再夹进"约束允许的盒宽 − 两倍投影留白"
        $contentW = max($this->minWidth, $child->intrinsicWidth(INF));
        $panelW = $contentW + $this->padding->horizontal() + 2.0 * $e;

        $boxW = min($panelW, $constraints->maxWidth);
        $innerW = max(0.0, $boxW - 2.0 * $e - $this->padding->horizontal());

        // ① 约束允许的内容高（投影 + 内边距都要从盒高里扣掉）
        $roomH = $constraints->maxHeight === INF
            ? INF
            : max(0.0, $constraints->maxHeight - 2.0 * $e - $this->padding->vertical());

        // ② 本盒声明的内容高上限（`0` = 不限）；与约束取小
        //   ★ 与 `$constraints->maxHeight` 取小是必须的：`placeEntry()` 的"超大退化"
        //     会给整个客户区高的紧约束，上限不能超出客户区。
        $cap = $this->maxHeight;
        if ($cap > 0.0 && $cap > $roomH) {
            $cap = $roomH;
        }

        if ($cap <= 0.0) {
            // 不限高：单次排版，无第二遍
            $child->layout(new BoxConstraints($innerW, $innerW, 0.0, $roomH));
            $child->setOffset($e + $this->padding->left, $e + $this->padding->top);

            return $constraints->constrain(new Size(
                $boxW,
                $child->size()->height + $this->padding->vertical() + 2.0 * $e,
            ));
        }

        // ── 限高：**先无界排一遍量自然高**，再决定"贴着内容"还是"按上限滚" ──
        // ★ 为什么不能在 Widget 侧按条目数猜：行高由主题与应用的字号定，猜错就是
        //   "明明只有 5 项却拖出 260px 的空面板"或反过来"6 项就溢出被裁掉"。
        //   ★ 为什么不能在 `RenderScrollView` 里 hug：视口的语义就是"父给多大占多大"
        //     （`BigListPage` 依赖它撑满）—— 改它会动到所有既有布局。
        //   ★ 第二遍只发生在"真的超高"时 ⇒ 常见路径（少选项）只多一次 intrinsic。
        $natural = $child->layout(new BoxConstraints($innerW, $innerW, 0.0, INF));
        $naturalH = $natural->height + $this->padding->vertical() + 2.0 * $e;

        if ($naturalH > $cap) {
            // 超高 ⇒ 内容按上限重排：`ScrollView` 的视口 = 上限 ⇒ 可滚；超出部分
            // 仍被它自己的视口裁剪（那是**滚动**，不是"点不到"）。
            $innerCap = max(0.0, $cap - 2.0 * $e - $this->padding->vertical());
            $child->layout(new BoxConstraints($innerW, $innerW, 0.0, $innerCap));
        }
        // 否则沿用第一遍的自然高（贴着内容，不凭空撑高一截空白）

        $child->setOffset($e + $this->padding->left, $e + $this->padding->top);

        return $constraints->constrain(new Size(
            $boxW,
            min($cap, $child->size()->height + $this->padding->vertical() + 2.0 * $e),
        ));
    }

    #[\Override]
    protected function paintContent(Canvas $canvas): void
    {
        if ($this->size === null) {
            return; // 没排过 ⇒ 无墨
        }

        $panel = $this->panelRect();

        // ① 投影：面板矩形上做一层真模糊（`blur` = 本盒的 shadowBlur 像素，落在
        //    `performLayout()` 预留的 `2×shadowBlur` 里 ⇒ 不溢出盒外）；没有
        //    `CAP_SHADOW` 时 `ShadowPainter` 自己降级，这里不再分岔。
        //    ★ 用 `$panel` 而不是整盒：盒的留白是给投影用的，阴影必须从面板边起算。
        if ($this->shadowBlur > 0.0) {
            ShadowPainter::paint($canvas, $panel, $this->style->radius, new BoxShadow(
                Color::fromRgba(0, 0, 0, 48),
                0.0,
                $this->shadowBlur * 0.35,
                $this->shadowBlur,
            ));
        }

        // ② 底 ③ 边框（按**面板矩形**换算，不是整盒 —— 盒的留白是给投影的）
        BoxChrome::paint($canvas, $panel, $this->style);

        $child = $this->child;
        if ($child === null) {
            return;
        }

        $this->paintChildAt($canvas, $child);
    }
}
