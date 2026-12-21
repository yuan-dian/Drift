<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Diagnostics;
use Drift\Errors;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\FlexAlign;
use Drift\Geometry\Size;
use Drift\Geometry\TextDirection;
use Drift\Rendering\Canvas;

/**
 * 流式换行盒：放不下的子自动掉到下一行。
 *
 * ★ **分行只做一次**：子拿到的约束直接来自父、与分几行无关 ⇒ 子的尺寸不依赖
 *   容器高度 ⇒ 没有"分行 ↔ 容器高度"的迭代环。
 * ★ `Stretch` 是分行**之后**的行内第二遍，不参与分行：行高 = 该行最高子，
 *   把更矮的拉到行高之后 `max` 不变 ⇒ 一步收敛的不动点，不是迭代。已经等于
 *   行高的子不重排，常见形态（同行等高）第二遍代价为零。
 * ★ 交叉轴超上界**静默裁剪**（行数由内容决定，与 `RenderFlex` 的交叉轴同口径），
 *   要滚动就包 `ScrollView`。
 * ★ 两级交叉轴对齐：`alignment` 拉行内子、`runAlignment(Stretch)` 把余量均分给各行；
 *   行高是分行的输出、定位的输入，两条语义不共用分支（无余量时后者退化为 Start）。
 * ★ 主轴内禀取"一行全排"（max-content）；min-content 不做（无最小宽消费者）。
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
    private array $children = [];

    public function __construct(
        private readonly Axis $direction = Axis::Horizontal,
        private readonly float $spacing = 0.0,
        private readonly float $runSpacing = 0.0,
        private readonly FlexAlign $alignment = FlexAlign::Start,
        private readonly FlexAlign $runAlignment = FlexAlign::Start,
        private readonly TextDirection $textDirection = TextDirection::Ltr,
    ) {
    }

    /** 配置全同 ⇒ 复用盒（契约同 `RenderFlex::matchesConfiguration()`） */
    public function matchesConfiguration(
        Axis $direction,
        float $spacing,
        float $runSpacing,
        FlexAlign $alignment,
        FlexAlign $runAlignment,
        TextDirection $textDirection,
    ): bool {
        return $this->direction === $direction
            && $this->spacing === $spacing
            && $this->runSpacing === $runSpacing
            && $this->alignment === $alignment
            && $this->runAlignment === $runAlignment
            && $this->textDirection === $textDirection;
    }

    protected function performLayout(BoxConstraints $constraints): Size
    {
        // 两级对齐都是 `FlexAlign`，而本盒只认 `Center` / `End` / `Stretch`（`default` 落 Start）。
        // `Baseline` 是 `Row` 的语义：跨行摆基线要先对齐行高，本盒没这东西 ⇒ 声明了也不会生效。
        // 别让它静默 —— 这正是 `Diagnostics` 管的「没报错、但能力悄悄没了」。
        if ($this->alignment === FlexAlign::Baseline || $this->runAlignment === FlexAlign::Baseline) {
            Diagnostics::degraded(
                'wrap/baseline-unsupported',
                'Wrap 不支持 FlexAlign::Baseline（跨行基线要先对齐行高）—— 按 Start 排。'
                . "\n" . '修法：单行内要摆基线用 Row(cross: FlexAlign::Baseline)。',
            );
        }

        $horizontal = $this->direction === Axis::Horizontal;

        // 先落局部标量：AOT 下分支里直接读属性会被推成 Variant，与 float 形参不匹配。
        $mainLimit = $horizontal ? $constraints->maxWidth : $constraints->maxHeight;
        $crossLimit = $horizontal ? $constraints->maxHeight : $constraints->maxWidth;

        // ① 子约束：主轴**夹到可用宽**（给 INF 就永远不换行了）
        $childBox = $horizontal
            ? new BoxConstraints(0.0, $mainLimit, 0.0, $crossLimit)
            : new BoxConstraints(0.0, $crossLimit, 0.0, $mainLimit);

        // ── ② 分行（每个子在这里 layout 一次；`Stretch` 可能再来一次，见 ③）──
        // 两张标量平行数组（而非"每行一个数组"）：AOT 下混合结构会被推成
        // `php::Var`，而行是热路径。行 = `$this->children[$from .. 下一行的 from)`。
        /** @var list<float> $runCross 每行的交叉轴尺寸（= 该行最高子项） */
        $runCross = [];
        /** @var list<int> $runFrom 每行第一个子在 `$this->children` 里的下标 */
        $runFrom = [];

        $curMain = 0.0;
        $curCross = 0.0;
        $curFrom = 0;

        foreach ($this->children as $index => $child) {
            $child->layout($childBox);
            $size = $child->size();

            // ★ 没有尺寸的盒按 0 参与分行（不打断行的连续性）—— 它本来也画不出来
            $m = 0.0;
            $c = 0.0;
            if ($size !== null) {
                $m = $horizontal ? $size->width : $size->height;
                $c = $horizontal ? $size->height : $size->width;
            }

            if ($index === $curFrom) {
                // 一行的第一个子：**永远放进去**（哪怕它自己就比一行还宽 ⇒ 独占一行，
                //   且已被 `childBox` 夹到 `mainLimit`）
                $curMain = $m;
                $curCross = $c;

                continue;
            }

            if ($curMain + $this->spacing + $m > $mainLimit + self::EPS) {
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

        if (\count($this->children) > $curFrom) {
            $runCross[] = $curCross;
            $runFrom[] = $curFrom;
        }

        $runs = \count($runFrom);

        // ── ③ 交叉轴：分行给出自然行高，`runAlignment` 定最终行高 ──────
        // `Stretch` 把盒高余量按行分掉：前 N−1 行各拿 share，最后一行吸收余数。
        // 每行都加 share 会留浮点尾差 ⇒ 最后一行起点偏 1ulp、行高之和也不等于盒高。
        $crossSum = 0.0;
        for ($i = 0; $i < $runs; ++$i) {
            $crossSum += $runCross[$i];
        }
        if ($runs > 1) {
            $crossSum += $this->runSpacing * ($runs - 1);
        }

        $crossMin = $horizontal ? $constraints->minHeight : $constraints->minWidth;
        $crossMax = $horizontal ? $constraints->maxHeight : $constraints->maxWidth;
        $boxCross = min(max($crossSum, $crossMin), $crossMax);   // 与 constrain() 同式，两轴独立
        $slack = $boxCross - $crossSum;
        if ($slack < 0.0) {
            $slack = 0.0;
        }

        // 无余量（交叉轴无界 / 内容已填满）⇒ 退化为 Start，与 CSS `align-content: stretch` 同口径
        if ($this->runAlignment === FlexAlign::Stretch && $runs > 0 && $slack > 0.0) {
            $share = $slack / $runs;
            $given = 0.0;
            for ($i = 0; $i < $runs; ++$i) {
                $add = $i + 1 === $runs ? $slack - $given : $share;
                $runCross[$i] += $add;
                $given += $add;
            }
            $crossSum = $boxCross;
        }

        // ── ④ 行内拉伸（只有 `alignment=Stretch`）：按**最终**行高排一次 ──
        // 紧交叉轴 = 行高 ⇒ 行高不变（max 是不动点）；主轴约束与 ② 一致 ⇒ 不改分行。
        // 交叉轴无界也能拉伸：行高来自子项而非父。
        if ($this->alignment === FlexAlign::Stretch) {
            for ($i = 0; $i < $runs; ++$i) {
                $from = $runFrom[$i];
                $to = $i + 1 < $runs ? $runFrom[$i + 1] : \count($this->children);
                $lineCross = $runCross[$i];

                $tight = $horizontal
                    ? new BoxConstraints(0.0, $mainLimit, $lineCross, $lineCross)
                    : new BoxConstraints($lineCross, $lineCross, 0.0, $mainLimit);

                for ($j = $from; $j < $to; ++$j) {
                    $child = $this->children[$j];
                    $size = $child->size();
                    if ($size === null) {
                        continue;
                    }
                    $c = $horizontal ? $size->height : $size->width;
                    if ($c >= $lineCross - self::EPS) {
                        continue;   // 已经是本行最高 ⇒ 拉不出区别
                    }
                    $child->layout($tight);
                }
            }
        }

        // ── ⑤ 本盒尺寸：主轴按**拉伸后**的真实尺寸重算（交叉轴定死会反推主轴）──
        $widestRun = 0.0;
        for ($i = 0; $i < $runs; ++$i) {
            $from = $runFrom[$i];
            $to = $i + 1 < $runs ? $runFrom[$i + 1] : \count($this->children);

            $runMain = 0.0;
            for ($j = $from; $j < $to; ++$j) {
                if ($j > $from) {
                    $runMain += $this->spacing;
                }
                $size = $this->children[$j]->size();
                if ($size !== null) {
                    $runMain += $horizontal ? $size->width : $size->height;
                }
            }

            if ($runMain > $widestRun) {
                $widestRun = $runMain;
            }
        }

        // ★ 只有拉伸能让"行宽 > 可用宽"：分行时按拉伸前的宽度算，反推把它撑破了
        //   ⇒ 分行决策已不成立。静默重叠 / 静默裁剪都不可接受，响亮失败。
        if ($widestRun > $mainLimit + LayoutTolerance::EPSILON) {
            $this->reportStretchOverflow($widestRun, $mainLimit);
        }

        $measured = $horizontal
            ? new Size($widestRun, $crossSum)
            : new Size($crossSum, $widestRun);
        $box = $constraints->constrain($measured);

        // ── ⑥ 定位 ─────────────────────────────────────────────────
        // 整块在交叉轴上的分布：按**夹取之后**的盒尺寸算余量（与 `RenderFlex` 的
        //   交叉轴居中同一条纪律：拿父的上限算会把子推出盒外）。
        //   `Stretch` 已在 ③ 把余量分给各行 ⇒ 这里 slack 为 0，不再整体偏移。
        $boxCross = $horizontal ? $box->height : $box->width;
        $slack = $boxCross - $crossSum;
        if ($slack < 0.0) {
            $slack = 0.0;
        }
        $rtl = $this->textDirection === TextDirection::Rtl;
        $penCross = match ($this->runAlignment) {
            FlexAlign::Center => $slack / 2.0,
            FlexAlign::End    => $slack,
            default           => 0.0,
        };
        $boxMain = $horizontal ? $box->width : $box->height;

        for ($i = 0; $i < $runs; ++$i) {
            $from = $runFrom[$i];
            $to = $i + 1 < $runs ? $runFrom[$i + 1] : \count($this->children);

            $penMain = 0.0;
            for ($j = $from; $j < $to; ++$j) {
                $child = $this->children[$j];
                $size = $child->size();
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
                    FlexAlign::Center  => $free / 2.0,
                    FlexAlign::End     => $free,
                    default            => 0.0,   // `Start` 与 `Stretch`（已拉满，无余量）
                };

                if ($horizontal) {
                    // 主轴是水平：RTL 从右缘起排（镜像主轴坐标）
                    $x = $rtl ? $boxMain - $penMain - $m : $penMain;
                    $child->setOffset($x, $penCross + $offset);
                } else {
                    // 竖直时交叉轴是水平：先按 LTR 算，再整段镜像（列推进方向一起翻）
                    $x = $penCross + $offset;
                    if ($rtl) {
                        $x = $boxCross - $x - $c;
                    }
                    $child->setOffset($x, $penMain);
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
     * 拉伸把一行撑宽了 ⇒ 分行决策已不成立。
     *
     * 只可能由"主轴尺寸随交叉轴变化"的子项造成（`aspect` 修饰：交叉轴定死后反推主轴）。
     * 窗口帧里降级为裁剪 + 留痕（客户区是用户的），纯布局里中止。
     */
    private function reportStretchOverflow(float $need, float $available): void
    {
        $body = \sprintf(
            '%s 放不下：拉伸后有子项的主轴尺寸变大了（交叉轴定死后主轴被反推，'
                . '如 `aspect` 修饰），本行共需 %.1f，可用 %.1f（差 %.1f）。',
            static::class,
            $need,
            $available,
            $need - $available,
        );

        if (LayoutTolerance::$windowDriven) {
            LayoutTolerance::clipped(static::class . ':stretch', $body
                . "\n" . '超出部分已裁掉。这不是崩溃：把窗口拖大即可恢复完整显示。');

            return;
        }

        Errors::report($body
            . "\n" . '修法：① 去掉该子项的宽高比 / 定死主轴的修饰；'
            . '② 或改用 `Row`（它先定主轴、再拉伸交叉轴，不会反推）。');
    }

    /**
     * 主轴内禀 = **一行全排**（Σ子 + `spacing`）。
     *
     * ★ 这是 max-content 口径的选择说明，不是唯一真理 —— 见类注释的"内禀值边界"。
     */
    private function intrinsicMain(float $cross): float
    {
        $sum = 0.0;
        $n = 0;
        foreach ($this->children as $child) {
            $sum += $this->direction === Axis::Horizontal
                ? $child->intrinsicWidth($cross)
                : $child->intrinsicHeight($cross);
            ++$n;
        }

        return $sum + $this->spacing * \max(0, $n - 1);
    }

    /** 交叉轴内禀 = 一行里**最高**的那个（Σ 是主轴的事） */
    private function intrinsicCross(float $main): float
    {
        $max = 0.0;
        foreach ($this->children as $child) {
            $value = $this->direction === Axis::Horizontal
                ? $child->intrinsicHeight($main)
                : $child->intrinsicWidth($main);
            if ($value > $max) {
                $max = $value;
            }
        }

        return $max;
    }
}
