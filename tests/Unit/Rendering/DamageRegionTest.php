<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;

/**
 * 损伤区值对象：空 / 整帧 / 重叠合并 / 超过 4 块收敛为外接框。
 *
 * ★ 只要求是变化像素的超集：合并后必须仍覆盖每个输入矩形；收敛成外接框也是超集。
 */
final class DamageRegionTest extends SmokeTestCase
{
    public function testEmptyAndFullAreDistinct(): void
    {
        $empty = DamageRegion::empty();
        $full = DamageRegion::full();

        check('DamageRegion · empty 空且非整帧', $empty->isEmpty() && !$empty->isFull());
        check('DamageRegion · full 整帧且不算空', $full->isFull() && !$empty->isFull() && !$full->isEmpty());
        check('DamageRegion · empty.bounds 为 null', $empty->bounds() === null);
        check('DamageRegion · full.bounds 为 null', $full->bounds() === null);
        check('DamageRegion · of(zero) 退化为空', DamageRegion::of(Rect::zero())->isEmpty());
    }

    public function testOverlappingRectsMergeIntoOne(): void
    {
        $region = DamageRegion::of(new Rect(0.0, 0.0, 20.0, 20.0))
            ->with(new Rect(10.0, 10.0, 20.0, 20.0));

        check('DamageRegion · 重叠矩形合并为 1 块', \count($region->rects) === 1, 'rects=' . \count($region->rects));
        $bounds = $region->bounds();
        check(
            'DamageRegion · 合并后是两者并集',
            $bounds !== null
                && $bounds->left === 0.0 && $bounds->top === 0.0
                && $bounds->right() === 30.0 && $bounds->bottom() === 30.0,
            $bounds === null ? 'null' : \sprintf('%g,%g,%g,%g', $bounds->left, $bounds->top, $bounds->right(), $bounds->bottom()),
        );
    }

    public function testDisjointRectsKeptThenCollapseToBoundingBox(): void
    {
        $region = DamageRegion::empty();
        $rects = [];
        for ($i = 0; $i < 4; $i++) {
            $r = new Rect($i * 50.0, 0.0, 10.0, 10.0);
            $rects[] = $r;
            $region = $region->with($r);
        }
        check('DamageRegion · 4 块不重叠矩形各占一块', \count($region->rects) === 4, 'rects=' . \count($region->rects));

        $fifth = new Rect(300.0, 100.0, 10.0, 10.0);
        $region = $region->with($fifth);
        check('DamageRegion · 第 5 块收敛为 1 块外接框', \count($region->rects) === 1, 'rects=' . \count($region->rects));
        $bounds = $region->bounds();
        check(
            'DamageRegion · 收敛后仍覆盖全部输入（超集）',
            $bounds !== null && $bounds->left === 0.0 && $bounds->top === 0.0
                && $bounds->right() === 310.0 && $bounds->bottom() === 110.0,
            $bounds === null ? 'null' : \sprintf('%g,%g,%g,%g', $bounds->left, $bounds->top, $bounds->right(), $bounds->bottom()),
        );
        foreach ($rects as $r) {
            check(
                'DamageRegion · 收敛框包含原矩形',
                $bounds !== null && $bounds->left <= $r->left && $bounds->top <= $r->top
                    && $bounds->right() >= $r->right() && $bounds->bottom() >= $r->bottom(),
            );
        }
    }

    public function testMergePropagatesFullAndEmptyIsNeutral(): void
    {
        $a = DamageRegion::of(new Rect(0.0, 0.0, 10.0, 10.0));
        $b = DamageRegion::of(new Rect(50.0, 50.0, 10.0, 10.0));

        check('DamageRegion · merge 合并两块不重叠', \count($a->merge($b)->rects) === 2);
        check('DamageRegion · merge(empty) 不变', $a->merge(DamageRegion::empty())->rects === $a->rects);
        check('DamageRegion · merge(full) 传播整帧', $a->merge(DamageRegion::full())->isFull());
        check('DamageRegion · full.merge 保持整帧', DamageRegion::full()->merge($b)->isFull());
        check('DamageRegion · full.with 不再登记', DamageRegion::full()->with(new Rect(0.0, 0.0, 1.0, 1.0))->isFull());
    }
}
