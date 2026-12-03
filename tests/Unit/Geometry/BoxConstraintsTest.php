<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Geometry;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\Size;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `BoxConstraints` 的**性质**判据（不抄实现、不点具体数值的复读）。
 *
 * ★ 为什么之前没有这个文件：约束运算只被 `SizingTest` / `Feature` 间接覆盖到
 *   `applyAspect`，而 `constrain` 的幂等、`deflate` 的不退化、`tighten` 的紧化
 *   从来没有直接断言。这几条正是"父给子约束"这条主链上最容易静默出错的地方：
 *   退化出 `min > max` 不报错，只让子盒拿到倒挂的范围。
 */
final class BoxConstraintsTest extends TestCase
{
    /** 夹一次和夹两次结果相同：`constrain()` 必须是投影，不是一次性修正 */
    #[Test]
    public function testConstrainIsIdempotent(): void
    {
        $cases = [
            [new BoxConstraints(5.0, 100.0, 3.0, 50.0), new Size(80.0, 20.0)],
            [new BoxConstraints(5.0, 100.0, 3.0, 50.0), new Size(1.0, 999.0)],
            [BoxConstraints::unbounded(), new Size(42.5, 17.25)],
            [BoxConstraints::tight(new Size(30.0, 30.0)), new Size(1.0, 999.0)],
            [BoxConstraints::capWidth(64.0), new Size(999.0, 999.0)],
        ];

        foreach ($cases as [$constraints, $size]) {
            $once = $constraints->constrain($size);
            self::assertTrue(
                $constraints->constrain($once)->equals($once),
                sprintf('constrain 不幂等：%.1f×%.1f 夹两次变了', $size->width, $size->height),
            );
        }
    }

    /** `tighten()` 必须收成紧约束，且值等于夹取后的尺寸 */
    #[Test]
    public function testTightenCollapsesToTightBounds(): void
    {
        $constraints = new BoxConstraints(5.0, 100.0, 3.0, 50.0);
        $tight = $constraints->tighten(new Size(500.0, 500.0));

        self::assertTrue($tight->isTight(), 'tighten 之后不是紧约束');
        self::assertSame(100.0, $tight->minWidth);
        self::assertSame(100.0, $tight->maxWidth);
        self::assertSame(50.0, $tight->minHeight);
        self::assertSame(50.0, $tight->maxHeight);
    }

    /** `deflate()` 扣掉内边距后不得倒挂，也不得造出负下界；padding 越大上界越小 */
    #[Test]
    public function testDeflateNeverInvertsBounds(): void
    {
        $constraints = new BoxConstraints(5.0, 100.0, 3.0, 50.0);

        foreach ([1.0, 10.0, 1000.0] as $pad) {
            $d = $constraints->deflate(EdgeInsets::all($pad));
            // 内边距比约束还大 ⇒ 下界夹到 0，而不是变成负数（负下界会让子盒算出差值）
            self::assertGreaterThanOrEqual(0.0, $d->minWidth, sprintf('padding=%.0f 造出负下界', $pad));
            self::assertGreaterThanOrEqual(0.0, $d->minHeight, sprintf('padding=%.0f 造出负下界', $pad));
            self::assertGreaterThanOrEqual(
                $d->minWidth,
                $d->maxWidth,
                sprintf('padding=%.0f 时宽倒挂（min > max）', $pad),
            );
            self::assertGreaterThanOrEqual($d->minHeight, $d->maxHeight, sprintf('padding=%.0f 时高倒挂', $pad));
        }

        $small = $constraints->deflate(EdgeInsets::all(1.0));
        $big = $constraints->deflate(EdgeInsets::all(10.0));
        self::assertLessThanOrEqual($small->maxWidth, $big->maxWidth, 'padding 变大，上界反而变大');
        self::assertLessThanOrEqual($small->maxHeight, $big->maxHeight, 'padding 变大，上界反而变大');
    }

    /**
     * `applyAspect()` 的可解域必须满足比例，撞界时贴着界。
     *
     * 比例**不保证**严格：`min` 比比例要求还大时父下界优先（docblock 已写明），
     * 这条判据把两种情形分别钉住，而不是笼统断言"比例总是对"。
     */
    #[Test]
    public function testApplyAspectSolvesRatioOrHugsBound(): void
    {
        // 两轴都松、比例放得下 ⇒ 精确，且返回紧约束
        $free = BoxConstraints::loose(new Size(100.0, 80.0))->applyAspect(2.0);
        self::assertTrue($free->isTight(), 'applyAspect 应返回紧约束');
        self::assertSame(100.0, $free->minWidth);
        self::assertSame(50.0, $free->minHeight);

        // 父下界比比例要求更大 ⇒ 下界优先，比例被牺牲（100×60，不是 100×50）
        $clamped = new BoxConstraints(0.0, 100.0, 60.0, 80.0)->applyAspect(2.0);
        self::assertSame(100.0, $clamped->minWidth);
        self::assertSame(60.0, $clamped->minHeight);

        // 一轴已紧 ⇒ 直接由它推另一轴
        $tightWidth = new BoxConstraints(40.0, 40.0, 0.0, 999.0)->applyAspect(2.0);
        self::assertSame(40.0, $tightWidth->minWidth);
        self::assertSame(20.0, $tightWidth->minHeight);

        // 两轴都无界 ⇒ 比例给不出绝对尺寸，原样返回
        $unbounded = BoxConstraints::unbounded();
        self::assertTrue($unbounded->applyAspect(2.0)->equals($unbounded), '无界时不该凭空造出尺寸');

        // 非法比例 ⇒ 原样返回（不抛、不产出 NaN 尺寸）
        $loose = BoxConstraints::loose(new Size(10.0, 10.0));
        foreach ([0.0, -1.0, \NAN, \INF] as $bad) {
            self::assertTrue($loose->applyAspect($bad)->equals($loose), '非法比例应原样返回');
        }
    }
}
