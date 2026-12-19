<?php
declare(strict_types=1);

namespace Drift\Geometry;

/**
 * 显示缩放：`dpr = dpi / 96.0`，逻辑单位 → 设备像素的**唯一换算入口**。
 *
 * 三类量各有出口（口径见 `docs/guides/layout.md`）：
 * - 位置量：`deviceX()` / `deviceY()` / `deviceRect()`（加偏移再乘 dpr；矩形一次量化）
 * - 长度量：`deviceLength()`（只乘 dpr，不偏移、不取整）
 * - 量化：`quantize()` / `quantizeRect()`（`round(logical * dpr)`；落点取整由绘制侧调用）
 *
 * 画布实现里不许再出现裸 `* $dpr` —— 位置与长度都从这里过。
 *
 * @api
 */
final readonly class Scale
{
    public const float BASE_DPI = 96.0;

    public function __construct(public float $dpr = 1.0)
    {
    }

    public static function identity(): self
    {
        return new self();
    }

    public static function of(float $dpr): self
    {
        return new self($dpr);
    }

    public static function fromDpi(float $dpi): self
    {
        return new self($dpi / self::BASE_DPI);
    }

    public function isIdentity(): bool
    {
        return $this->dpr === 1.0;
    }

    /** 布局值量化：`physical = round(logical * dpr)` */
    public function quantize(float $logical): float
    {
        return round($logical * $this->dpr);
    }

    public function toLogical(float $physical): float
    {
        return $physical / $this->dpr;
    }

    /**
     * 矩形量化：**两条边各自取整**，不是"左边取整 + 宽度取整"。
     *
     * 后者会让相邻盒错开半像素（各自的宽度独立舍入）—— 这正是"矩形不错开
     * 半像素"这条规则要消灭的形态。返回的矩形在**物理像素**空间。
     */
    public function quantizeRect(Rect $rect): Rect
    {
        $left = round($rect->left * $this->dpr);
        $top = round($rect->top * $this->dpr);
        $right = round($rect->right() * $this->dpr);
        $bottom = round($rect->bottom() * $this->dpr);

        return Rect::fromLtrb($left, $top, $right, $bottom);
    }

    /**
     * 逻辑矩形 → 设备矩形：**先加偏移，再一次量化**。
     *
     * ★ 顺序是契约：`round((x + dx) * dpr)` 与 `round(x * dpr) + round(dx * dpr)`
     *   在 `dpr ≠ 1` 或偏移带半像素时差整格。
     * 判据在 `tests/Feature/Rendering/BackendDeviceSpaceTest.php`（按定义重算，不调本方法）。
     */
    public function deviceRect(Rect $rect, float $dx = 0.0, float $dy = 0.0): Rect
    {
        if ($dx === 0.0 && $dy === 0.0) {
            return $this->quantizeRect($rect);
        }

        return $this->quantizeRect(new Rect(
            $rect->left + $dx,
            $rect->top + $dy,
            $rect->width,
            $rect->height,
        ));
    }

    /**
     * 损伤/裁剪用的外扩量化：左/上向下取整、右/下向上取整，保证只大不小。
     */
    public function outwardRect(Rect $rect): Rect
    {
        return Rect::fromLtrb(
            \floor($rect->left * $this->dpr),
            \floor($rect->top * $this->dpr),
            \ceil($rect->right() * $this->dpr),
            \ceil($rect->bottom() * $this->dpr),
        );
    }

    /**
     * 逻辑长度 → 设备长度：只乘 `dpr`，不偏移、不取整。
     *
     * 圆角半径、描边宽度、字号、虚线 on/off/phase、阴影、模糊、渐变半径都走这里。
     */
    public function deviceLength(float $logical): float
    {
        return $logical * $this->dpr;
    }

    /**
     * 逻辑横坐标 → 设备横坐标（**不取整**）。
     *
     * 需要整数像素的调用方自己 `round()`（`drawLine` / `packPath` 的老口径：
     * 先叠加偏移、乘 dpr，最后**一次**取整）；渐变端点要连续 ⇒ 调用方不取整。
     */
    public function deviceX(float $x, float $dx = 0.0): float
    {
        return ($x + $dx) * $this->dpr;
    }

    /** 见 `deviceX()` */
    public function deviceY(float $y, float $dy = 0.0): float
    {
        return ($y + $dy) * $this->dpr;
    }

    public function equals(Scale $other): bool
    {
        return $this->dpr === $other->dpr;
    }
}
