<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Rendering\Canvas;

/**
 * 流式换行盒：放不下的子自动掉到下一行。
 *
 * ★ 每个子只 `layout()` 一次：子拿到的约束直接来自父、与分几行无关 ⇒
 *   子的尺寸不依赖容器高度 ⇒ 没有"分行 ↔ 容器高度"的迭代环。
 * ★ `Stretch` 故意不支持（响亮失败，不静默退化成 `Start`）：行高来自子、
 *   子又要按行高排，正是那个环。
 * ★ 交叉轴超上界响亮失败（行数由内容决定），要滚动就包 `ScrollView`。
 * ★ 主轴内禀取"一行全排"（max-content）；min-content 未支持，
 *   父按内禀给宽时结果偏宽，但会被 `constrain()` 夹回。
 *
 * @api
 */
final class RenderWrap extends RenderBox implements ChildContainer
{
    /**
     * 断行判据的容差（0.0001 px）。
     *
     * ★ 必须给：浮点累加下"刚好等于可用宽"会算成 `90.000000000000014 > 90`
     *   ⇒ 本该放得下的子被挤到下一行。**不报错**，只是布局莫名其妙多一行。
     */
    private const float EPS = 0.0001;

    use MultiChildBox;

    /** @var list<RenderBox> */
    private array $kids = [];

    public function __construct(
        private readonly Axis $direction = Axis::Horizontal,
        private readonly float $spacing = 0.0,
        private readonly float $runSpacing = 0.0,
        private readonly FlexAlign $alignment = FlexAlign::Start,
        private readonly FlexAlign $runAlignment = FlexAlign::Start,
    ) {
    }

    protected function performLayout(BoxConstraints $constraints): Size
    {
        $horizontal = $this->direction === Axis::Horizontal;

        // 先落局部标量：AOT 下分支里直接读属性会被推成 Variant，与 float 形参不匹配。
        $mainLimit = $horizontal ? $constraints->maxWidth : $constraints->maxHeight;
        $crossLimit = $horizontal ? $constraints->maxHeight : $constraints->maxWidth;

        // ① 子约束：主轴**夹到可用宽**（给 INF 就永远不换行了）
        $kidBox = $horizontal
            ? new BoxConstraints(0.0, $mainLimit, 0.0, $crossLimit)
            : new BoxConstraints(0.0, $crossLimit, 0.0, $mainLimit);

        // ── ② 分行（每个子只在这里 layout 一次）─────────────────────
        // 三张标量平行数组（而非"每行一个数组"）：AOT 下混合结构会被推成
        // `php::Var`，而行是热路径。行 = `$this->kids[$from .. 下一行的 from)`。
        /** @var list<float> $runMain 每行占的主轴长度 */
        $runMain = [];
        /** @var list<float> $runCross 每行的交叉轴尺寸（= 该行最高子项） */
        $runCross = [];
        /** @var list<int> $runFrom 每行第一个子在 `$this->kids` 里的下标 */
        $runFrom = [];

        $curMain = 0.0;
        $curCross = 0.0;
        $curFrom = 0;

        foreach ($this->kids as $index => $kid) {
            $kid->layout($kidBox);
            $size = $kid->size();

            // ★ 没有尺寸的盒按 0 参与分行（不打断行的连续性）—— 它本来也画不出来
            $m = 0.0;
            $c = 0.0;
            if ($size !== null) {
                $m = $horizontal ? $size->width : $size->height;
                $c = $horizontal ? $size->height : $size->width;
            }

            if ($index === $curFrom) {
                // 一行的第一个子：**永远放进去**（哪怕它自己就比一行还宽 ⇒ 独占一行，
                //   且已被 `kidBox` 夹到 `mainLimit`）
                $curMain = $m;
                $curCross = $c;

                continue;
            }

            if ($curMain + $this->spacing + $m > $mainLimit + self::EPS) {
                $runMain[] = $curMain;
                $runCross[] = $curCross;
                $runFrom[] = $curFrom;

                $curMain = $m;
                $curCross = $c;
                $curFrom = $index;

                continue;
            }

            $curMain += $this->spacing + $m;
            if ($c > $curCross) {
                $curCross = $c;
            }
        }

        if (\count($this->kids) > $curFrom) {
            $runMain[] = $curMain;
            $runCross[] = $curCross;
            $runFrom[] = $curFrom;
        }

        // ── ③ 本盒尺寸：主轴取最宽的那行，交叉轴是各行之和 ────────────
        $runs = \count($runMain);
        $boxMain = 0.0;
        $crossSum = 0.0;
        for ($i = 0; $i < $runs; ++$i) {
            if ($runMain[$i] > $boxMain) {
                $boxMain = $runMain[$i];
            }
            $crossSum += $runCross[$i];
        }
        if ($runs > 1) {
            $crossSum += $this->runSpacing * ($runs - 1);
        }

        $measured = $horizontal
            ? new Size($boxMain, $crossSum)
            : new Size($crossSum, $boxMain);
        // ★ 交叉轴超上界 ⇒ 交给基类 ⑥ 的 C6 响亮报（与 `RenderFlex` 的 Report 同口径）
        $box = $constraints->constrain($measured);

        // ── ④ 定位 ─────────────────────────────────────────────────
        // 整块在交叉轴上的分布：按**夹取之后**的盒尺寸算余量（与 `RenderFlex` 的
        //   交叉轴居中同一条纪律：拿父的上限算会把子推出盒外）。
        $boxCross = $horizontal ? $box->height : $box->width;
        $slack = $boxCross - $crossSum;
        if ($slack < 0.0) {
            $slack = 0.0;
        }
        $penCross = match ($this->runAlignment) {
            FlexAlign::Center => $slack / 2.0,
            FlexAlign::End    => $slack,
            default           => 0.0,
        };

        for ($i = 0; $i < $runs; ++$i) {
            $from = $runFrom[$i];
            $to = $i + 1 < $runs ? $runFrom[$i + 1] : \count($this->kids);

            $penMain = 0.0;
            for ($j = $from; $j < $to; ++$j) {
                $kid = $this->kids[$j];
                $size = $kid->size();
                $m = 0.0;
                $c = 0.0;
                if ($size !== null) {
                    $m = $horizontal ? $size->width : $size->height;
                    $c = $horizontal ? $size->height : $size->width;
                }

                // 行内交叉轴：按**本行**的最高子项算（不是按盒，也不是按父的上限）
                $free = $runCross[$i] - $c;
                if ($free < 0.0) {
                    $free = 0.0;
                }
                $offset = match ($this->alignment) {
                    FlexAlign::Center => $free / 2.0,
                    FlexAlign::End    => $free,
                    default           => 0.0,
                };

                if ($horizontal) {
                    $kid->setOffset($penMain, $penCross + $offset);
                } else {
                    $kid->setOffset($penCross + $offset, $penMain);
                }

                $penMain += $m + $this->spacing;
            }

            $penCross += $runCross[$i] + $this->runSpacing;
        }

        return $box;
    }

    protected function contentIntrinsicWidth(float $height): float
    {
        return $this->direction === Axis::Horizontal
            ? $this->intrinsicMain($height)
            : $this->intrinsicCross($height);
    }

    protected function contentIntrinsicHeight(float $width): float
    {
        return $this->direction === Axis::Horizontal
            ? $this->intrinsicCross($width)
            : $this->intrinsicMain($width);
    }

    // ── 内部 ────────────────────────────────────────────────────────

    /**
     * 主轴内禀 = **一行全排**（Σ子 + `spacing`）。
     *
     * ★ 这是 max-content 口径的选择说明，不是唯一真理 —— 见类注释的"内禀值边界"。
     */
    private function intrinsicMain(float $cross): float
    {
        $sum = 0.0;
        $n = 0;
        foreach ($this->kids as $kid) {
            $sum += $this->direction === Axis::Horizontal
                ? $kid->intrinsicWidth($cross)
                : $kid->intrinsicHeight($cross);
            ++$n;
        }

        return $sum + $this->spacing * \max(0, $n - 1);
    }

    /** 交叉轴内禀 = 一行里**最高**的那个（Σ 是主轴的事） */
    private function intrinsicCross(float $main): float
    {
        $max = 0.0;
        foreach ($this->kids as $kid) {
            $value = $this->direction === Axis::Horizontal
                ? $kid->intrinsicHeight($main)
                : $kid->intrinsicWidth($main);
            if ($value > $max) {
                $max = $value;
            }
        }

        return $max;
    }
}
