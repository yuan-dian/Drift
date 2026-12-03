<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\EdgeInsets;
use Drift\Geometry\Rect;

/**
 * 阴影的**唯一实现**：一层一次，有 `CAP_SHADOW` 走真模糊（Skia），没有就走
 * "三层递减外扩"软光栅。
 *
 * ★ 收成一处是为了防"多份实现漂移"：漏一处就退化成"某个控件还是假阴影"。
 * ★ 只画**一层**，多层由调用方按 `BoxShadow` 列表顺序循环（后画的盖前面）。
 * ★ 降级也收在这里（不像从前交给调用方）：两处调用方的留白模型虽不同（盒外 vs
 *   盒内已扣 `2×elevation`），但降级外扩量由 `blur` 推、最多 `blur` 像素，
 *   两种留白都装得下 ⇒ 没有理由留两份降级形状。
 *
 * @api
 */
final class ShadowPainter
{
    /**
     * 画一层阴影。
     *
     * @param Rect $rect 被投影形状的矩形（**盒坐标系**，与 `drawRect` 同口径）
     * @param float $radius 被投影形状的圆角半径（不是阴影自己的）
     */
    public static function paint(Canvas $canvas, Rect $rect, float $radius, BoxShadow $shadow): void
    {
        // spread 先改形状（与 Flutter 同序：先扩散再模糊）。圆角同步跟涨，
        // 否则扩散出去的四角会被原半径"拉直"，看起来像贴了块方纸。
        if ($shadow->spread !== 0.0) {
            $rect = $rect->inflate(EdgeInsets::all($shadow->spread));
            $radius = \max(0.0, $radius + $shadow->spread);
        }

        if (($canvas->capabilities() & CanvasCapabilities::CAP_SHADOW) !== 0) {
            // 真模糊。`dx`/`dy` 交给 `Shadow` 原语（它自己就有这两个字段，
            // 在这里再 translate 一次等于两套偏移口径）。
            $canvas->drawShadow(new Shadow(
                $rect,
                $shadow->color,
                $radius,
                $shadow->dx,
                $shadow->dy,
                $shadow->blur,
            ));

            return;
        }

        self::paintFallback($canvas, $rect, $radius, $shadow);
    }

    /**
     * 降级（软光栅 / 未来后端）：三层递减外扩。
     *
     * 单层实心矩形看起来像描边（"生硬"），三层叠出过渡带才像影子；总外扩 ≈ `blur`，
     * 与真模糊同量级 —— 不会从"贴地的一点点"变成"炸开的大投影"。
     */
    private static function paintFallback(Canvas $canvas, Rect $rect, float $radius, BoxShadow $shadow): void
    {
        $rect = $rect->translate($shadow->dx, $shadow->dy);

        // 硬边：一层就够（`Shadow` 的注释里也是这个约定）
        if ($shadow->blur <= 0.0) {
            $canvas->drawRect($rect, Paint::fill($shadow->color), $radius);

            return;
        }

        // [外扩占 blur 的比例, 浓度权重]，从最外到最内画 ⇒ 后画的内层盖住外层，
        // 叠出"中心实、边缘虚"的过渡带。
        $bands = [[1.0, 0.35], [2.0 / 3.0, 0.60], [1.0 / 3.0, 1.00]];
        $alpha = $shadow->color->a;

        foreach ($bands as [$ratio, $weight]) {
            $grow = $shadow->blur * $ratio;
            $canvas->drawRect(
                new Rect(
                    $rect->left - $grow,
                    $rect->top - $grow,
                    $rect->width + 2.0 * $grow,
                    $rect->height + 2.0 * $grow,
                ),
                Paint::fill($shadow->color->withAlpha(\max(1, (int) \round($alpha * $weight)))),
                $radius + $grow,
            );
        }
    }
}
