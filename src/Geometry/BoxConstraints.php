<?php
declare(strict_types=1);

namespace Drift\Geometry;

use Drift\Errors;

/**
 * 盒约束。
 *
 * ★ 无界 = `INF`，永不拿 0 当哨兵：`0..maxH` 的松上界若被当成"可用高"吃满，
 *   合法取值就被当哨兵，安静地错。
 * ★ `constrain()` / `tighten()` 是纯函数 —— 布局是纯函数的前提。
 *
 * @api
 */
final readonly class BoxConstraints
{
    public const float INFINITY = INF;

    public function __construct(
        public float $minWidth = 0.0,
        public float $maxWidth = self::INFINITY,
        public float $minHeight = 0.0,
        public float $maxHeight = self::INFINITY,
    ) {
        if ($minWidth > $maxWidth || $minHeight > $maxHeight) {
            // C6：违反 ⇒ 响亮失败（Fatal 级，release 也中止）
            Errors::report(sprintf(
                'BoxConstraints 违反约束：min 不得大于 max（w %s..%s, h %s..%s）',
                (string) $minWidth,
                (string) $maxWidth,
                (string) $minHeight,
                (string) $maxHeight
            ));
        }
    }

    /** 无界：`0..INF` 两轴都不限（C2 的默认形态） */
    public static function unbounded(): self
    {
        return new self();
    }

    /** 紧约束：min == max == size（父级定死了子节点尺寸） */
    public static function tight(Size $size): self
    {
        return new self($size->width, $size->width, $size->height, $size->height);
    }

    /** 松约束：`0..size`（子节点可在范围内自选） */
    public static function loose(Size $size): self
    {
        return new self(0.0, $size->width, 0.0, $size->height);
    }

    /**
     * 只限宽：宽 `0..$maxWidth`，高不限。
     * 调用方不手写 `INFINITY`：只限宽的约束在这一个出口写，避免 INF 与 0 混用。
     */
    public static function capWidth(float $maxWidth): self
    {
        return new self(0.0, $maxWidth, 0.0, self::INFINITY);
    }

    public function hasBoundedWidth(): bool
    {
        return !is_infinite($this->maxWidth);
    }

    public function hasBoundedHeight(): bool
    {
        return !is_infinite($this->maxHeight);
    }

    public function hasInfiniteWidth(): bool
    {
        return is_infinite($this->maxWidth);
    }

    public function hasInfiniteHeight(): bool
    {
        return is_infinite($this->maxHeight);
    }

    public function isTight(): bool
    {
        return $this->minWidth === $this->maxWidth && $this->minHeight === $this->maxHeight;
    }

    /** 把尺寸夹进约束 —— 纯函数 */
    public function constrain(Size $size): Size
    {
        return new Size(
            min(max($size->width, $this->minWidth), $this->maxWidth),
            min(max($size->height, $this->minHeight), $this->maxHeight)
        );
    }

    /** 把尺寸夹进约束，再收成紧约束 */
    public function tighten(Size $size): self
    {
        $width = min(max($size->width, $this->minWidth), $this->maxWidth);
        $height = min(max($size->height, $this->minHeight), $this->maxHeight);
        return new self($width, $width, $height, $height);
    }

    /**
     * 按宽高比求尺寸。与 `tighten()` 同族：返回紧约束。
     *
     * 显式尺寸优先于比例；两轴都松时铺满有界的那轴，超界再回退；两轴都无界时
     * 比例给不出绝对尺寸，原样返回。
     * ★ 末尾夹取可能让比例不严格：比例要求的尺寸小于 `min` 时父下界优先。
     */
    public function applyAspect(float $ratio): self
    {
        if ($ratio <= 0.0 || is_nan($ratio) || is_infinite($ratio)) {
            return $this;
        }
        if ($this->isTight()) {
            return $this;
        }

        $minW = $this->minWidth;
        $maxW = $this->maxWidth;
        $minH = $this->minHeight;
        $maxH = $this->maxHeight;

        // ② 一轴已紧：另一轴 = 紧值 / 比例
        if ($minW === $maxW) {
            $w = $minW;
            $h = min(max($w / $ratio, $minH), $maxH);

            return new self($w, $w, $h, $h);
        }
        if ($minH === $maxH) {
            $h = $minH;
            $w = min(max($h * $ratio, $minW), $maxW);

            return new self($w, $w, $h, $h);
        }

        // ③ 两轴都松：有界的那轴铺满，超界再回退
        if (!is_infinite($maxW)) {
            $w = $maxW;
            $h = $w / $ratio;
            if ($h > $maxH) {
                $h = $maxH;
                $w = $h * $ratio;
            }
            if ($h < $minH) {
                $h = $minH;
                $w = $h * $ratio;
            }
        } elseif (!is_infinite($maxH)) {
            $h = $maxH;
            $w = $h * $ratio;
            if ($w > $maxW) {
                $w = $maxW;
                $h = $w / $ratio;
            }
            if ($w < $minW) {
                $w = $minW;
                $h = $w / $ratio;
            }
        } else {
            return $this;
        }

        $w = min(max($w, $minW), $maxW);
        $h = min(max($h, $minH), $maxH);

        return new self($w, $w, $h, $h);
    }

    /**
     * 去掉四边内边距后剩下的可用约束（`Padding` / `RenderFlex` 用）。
     *
     * ★ min 同步缩小但不小于 0 —— 否则"内边距比约束还大"会造出 `min > max` 的
     *   非法约束，而那会撞 C6 的构造期检查，报的却是 padding 的错。
     */
    public function deflate(EdgeInsets $padding): self
    {
        $minWidth = max(0.0, $this->minWidth - $padding->horizontal());
        $minHeight = max(0.0, $this->minHeight - $padding->vertical());

        return new self(
            $minWidth,
            max($minWidth, $this->maxWidth - $padding->horizontal()),
            $minHeight,
            max($minHeight, $this->maxHeight - $padding->vertical()),
        );
    }

    /** 放开下界，保留上界 */
    public function loosen(): self
    {
        return new self(0.0, $this->maxWidth, 0.0, $this->maxHeight);
    }

    /** 把本约束夹进外层约束（子约束不得超出父约束） */
    public function enforce(BoxConstraints $outer): self
    {
        return new self(
            min(max($this->minWidth, $outer->minWidth), $outer->maxWidth),
            min(max($this->maxWidth, $outer->minWidth), $outer->maxWidth),
            min(max($this->minHeight, $outer->minHeight), $outer->maxHeight),
            min(max($this->maxHeight, $outer->minHeight), $outer->maxHeight)
        );
    }

    public function equals(BoxConstraints $other): bool
    {
        return $this->minWidth === $other->minWidth
            && $this->maxWidth === $other->maxWidth
            && $this->minHeight === $other->minHeight
            && $this->maxHeight === $other->maxHeight;
    }
}
