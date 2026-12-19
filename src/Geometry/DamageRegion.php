<?php
declare(strict_types=1);

namespace Drift\Geometry;

/**
 * 损伤区：窗口逻辑坐标下的矩形集合。
 *
 * ★ 只要求是**变化像素的超集**：清损伤区后按损伤裁剪重放整棵 Scene，重叠内容会一起重画。
 * ★ 重叠矩形合并；超过 `MAX_RECTS` 块收敛为外接框（避免一帧拆成几十次裁剪重放）。
 *
 * @api
 */
final readonly class DamageRegion
{
    private const int MAX_RECTS = 4;

    /** @param list<Rect> $rects */
    private function __construct(
        public array $rects,
        public bool $full,
    ) {
    }

    public static function empty(): self
    {
        return new self([], false);
    }

    public static function full(): self
    {
        return new self([], true);
    }

    public static function of(Rect $rect): self
    {
        return $rect->isEmpty() ? self::empty() : new self([$rect], false);
    }

    public function isEmpty(): bool
    {
        return !$this->full && $this->rects === [];
    }

    public function isFull(): bool
    {
        return $this->full;
    }

    public function with(Rect $rect): self
    {
        if ($this->full || $rect->isEmpty()) {
            return $this;
        }

        $list = $this->rects;
        $list[] = $rect;
        for ($i = 0; $i < \count($list); $i++) {
            for ($j = $i + 1; $j < \count($list); $j++) {
                if ($list[$i]->overlaps($list[$j])) {
                    $list[$i] = $list[$i]->union($list[$j]);
                    unset($list[$j]);
                    $list = \array_values($list);
                    $j = $i;
                }
            }
        }

        if (\count($list) > self::MAX_RECTS) {
            $bounds = $list[0];
            foreach ($list as $r) {
                $bounds = $bounds->union($r);
            }

            return new self([$bounds], false);
        }

        return new self($list, false);
    }

    public function merge(self $other): self
    {
        if ($this->full || $other->full) {
            return self::full();
        }

        $out = $this;
        foreach ($other->rects as $r) {
            $out = $out->with($r);
        }

        return $out;
    }

    /** 非整帧时所有矩形的外接框；空/整帧返回 null */
    public function bounds(): ?Rect
    {
        if ($this->rects === []) {
            return null;
        }

        $bounds = $this->rects[0];
        foreach ($this->rects as $r) {
            $bounds = $bounds->union($r);
        }

        return $bounds;
    }
}
