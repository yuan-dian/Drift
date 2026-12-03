<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;

/**
 * 一层盒阴影的**声明**（与 `Shadow` 的分工：本类不含矩形 —— 声明期还不知道盒多大，
 * 画的时候才配上 `Rect`）。
 *
 * 形状对齐 CSS `box-shadow` / Flutter `BoxShadow`：颜色 + 偏移 + 模糊 + 扩散。
 * 多层由 `Widget::shadow(BoxShadow ...$layers)` 声明，列表顺序即绘制顺序（先画在下）。
 *
 * ★ `color` 的 alpha **就是**浓度，不是额外乘算。
 * ★ `blur` 让边缘变软，`spread` 让形状本身变大（四边同扩、发生在模糊之前）——
 *   两者不是一回事，别用 `blur` 代替 `spread`（会得到一个"变大又发虚"的糊影）。
 * ★ `blur = 0` ⇒ 硬边（等价于偏移后的实心矩形），绘制层走单次 `drawRect` 捷径。
 * ★ 浓度 → 几何的换算只在 `elevation()` 一处；绘制层不再推第二次，否则两套公式会漂移。
 *
 * @api
 */
final readonly class BoxShadow
{
    public function __construct(
        public Color $color,
        public float $dx = 0.0,
        public float $dy = 0.0,
        public float $blur = 0.0,
        public float $spread = 0.0,
    ) {
        if ($blur < 0.0) {
            Errors::report('BoxShadow：模糊半径不能为负，收到 ' . (string) $blur);
        }
        if ($color->a === 0) {
            Errors::report('BoxShadow：颜色透明 ⇒ 这层阴影什么都不会留下，请直接去掉它');
        }
    }

    /**
     * 按**浓度**推几何的默认阴影（`Elevation` 的档位就喂这里）。
     *
     * 公式 `blur = 3 + 9t`、`dy = 1 + 3t`：浓度越高影子越大也越散，调用点只有一个
     * 数要调，不会"改大了模糊忘了改下移"。
     *
     * ★ 返回**非空**：`t <= 0` 给一层 1/255 的零端（`blur = dy = spread = 0`），
     *   视觉上不存在，但它让 `Flat → Raised` 的插值是纯数值插值（同层数），
     *   而不是"层数从 0 长到 1"那种跳变。
     * ★ 为什么不做成 `?self`：纯 DX —— `elevation(0)` 是合法输入（`Elevation::Flat`），
     *   用 null 表达会让每个调用点都判空。**不是因为可空返回不安全**：`?Obj` 返回值
     *   在 AOT 下是已解禁的（`aot-constraints.md` 第六节），生成 `php::Object` 是正常形态。
     *   真要一个像素都不画：别调 `shadow()`。
     */
    public static function elevation(float $alpha01): self
    {
        $t = \min(1.0, $alpha01);
        if ($t <= 0.0) {
            return new self(new Color(0, 0, 0, 1));
        }

        return new self(
            new Color(0, 0, 0, \max(1, (int) \round(255.0 * $t))),
            0.0,
            1.0 + 3.0 * $t,
            3.0 + 9.0 * $t,
        );
    }

    /**
     * 逐字段插值（`Modifier::lerp()` 用）。
     *
     * ★ 不走 `__construct` 之外的路径：本类 readonly ⇒ 只能新建实例，字段全可插值
     *   （没有"图案没有中间态"那一类），所以不需要像 `BoxStyle::lerp()` 那样挑字段。
     */
    public static function lerp(self $a, self $b, float $t): self
    {
        return new self(
            Color::lerp($a->color, $b->color, $t),
            $a->dx + ($b->dx - $a->dx) * $t,
            $a->dy + ($b->dy - $a->dy) * $t,
            $a->blur + ($b->blur - $a->blur) * $t,
            $a->spread + ($b->spread - $a->spread) * $t,
        );
    }
}
