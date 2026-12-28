<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Diagnostics;
use Drift\Errors;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\FlexAlign;
use Drift\Geometry\MainAlign;
use Drift\Geometry\TextDirection;
use Drift\Geometry\Size;
use Drift\Rendering\Canvas;

/**
 * 弹性盒（`Column` / `Row` 的渲染侧）。
 *
 * 两遍：按子自己的声明定起点（`basis` / 0 / 自然尺寸）→ 有界主轴分配（加正剩余
 *   或压负溢出）→ 按 `MainAlign` 放主轴、`FlexAlign` 放交叉轴。
 *
 * 起点只看子自己，不看兄弟：纯 grow 子起点恒 0（`Expanded` 语义），`shrink` 子用
 *   自然尺寸做压缩基准。`0` 是合法主轴尺寸，不能用"0 表示无界"。不是 `final`。
 *
 * @api
 */
class RenderFlex extends RenderBox implements ChildContainer
{
    use MultiChildBox;

    /** @var list<RenderBox> */
    private array $children = [];

    /**
     * @param bool $vertical true = `Column`（主轴竖）；false = `Row`（主轴横）
     * @param float $spacing 主轴相邻子的间距（不含 padding）
     * @param FlexAlign $crossAlign 交叉轴对齐
     * @param Overflow $overflow 必填、无默认值：会超的容器必须显式声明溢出策略
     * @param MainAlign $mainAlign 主轴剩余空间的落位；追加在 `$overflow` 之后是
     *   **为了不改动已有位置实参**（`overflow` 是必填项，可选参数只能排在它后面）
     */
    public function __construct(
        // ★ **AOT：会被继承的类字段不能是 `private`** —— tpc 按运行时类型查属性表，
        //   父类 `private` 不进子类表 ⇒ 子类访问会动态创建属性（值为 NULL ⇒ 布局拿错值）。
        protected readonly bool $vertical,
        protected readonly float $spacing = 0.0,
        protected readonly EdgeInsets $padding = new EdgeInsets(),
        protected readonly FlexAlign $crossAlign = FlexAlign::Start,
        protected readonly Overflow $overflow = Overflow::Report,
        protected readonly MainAlign $mainAlign = MainAlign::Start,
        protected readonly TextDirection $textDirection = TextDirection::Ltr,
    ) {
    }

    /**
     * 新配置与本盒**完全等价**吗（方向 / 间距 / padding / 交叉对齐 / 溢出策略 / 主轴对齐）？
     *
     * 只比这六个构造参数，不比子层 —— 子列表增删由
     * `MultiChildElement::adoptBoxes()` 发现并 `markNeedsLayout()`。
     * 任一项不同必须返回 `false`（父类契约：几何变了交回框架造新盒）。
     */
    public function matchesConfiguration(
        bool $vertical,
        float $spacing,
        EdgeInsets $padding,
        FlexAlign $crossAlign,
        Overflow $overflow,
        MainAlign $mainAlign = MainAlign::Start,
        TextDirection $textDirection = TextDirection::Ltr,
    ): bool {
        return $this->vertical === $vertical
            && $this->spacing === $spacing
            && $this->padding->equals($padding)
            && $this->crossAlign === $crossAlign
            && $this->overflow === $overflow
            && $this->mainAlign === $mainAlign
            && $this->textDirection === $textDirection;
    }

    /**
     * 返回本盒**实际生效**的溢出策略。
     *
     * ★ 必须覆写：基类默认 Clip，而本盒用的是构造参数 `$this->overflow`（默认 Report）；
     *   不覆写 ⇒ 查询说 Clip、行为是 Report，声明溢出策略的判定面整体说谎。
     */
    #[\Override]
    public function overflow(): Overflow
    {
        return $this->overflow;
    }

    /** `Overflow::Clip` 的**兑现**：布局期夹住尺寸，绘制期把超出的子项裁掉 */
    #[\Override]
    public function clipsOverflow(): bool
    {
        return $this->overflow === Overflow::Clip;
    }

    protected function performLayout(BoxConstraints $constraints): Size
    {
        $inner = $constraints->deflate($this->padding);

        $vertical = $this->vertical;
        $maxMain = $vertical ? $inner->maxHeight : $inner->maxWidth;
        $maxCross = $vertical ? $inner->maxWidth : $inner->maxHeight;
        $mainBounded = $vertical ? $inner->hasBoundedHeight() : $inner->hasBoundedWidth();

        // ── 第一遍：起点 ────────────────────────────────────────────
        // 起点只看子自己的声明，与兄弟无关（旧实现用「这一行有没有 shrink 子」这个
        //   行级开关决定是否预量，会污染纯 grow 子的起点 ⇒ 同一个 `Expanded` 因兄弟而变宽）。
        //   `basis` 显式 ⇒ 用它；纯 grow ⇒ 0（吃剩余，不必预量）；其余 ⇒ 自然尺寸。
        /** @var list<float> $mains 分配前 = 起点，分配后 = 最终主轴尺寸 */
        $mains = [];
        $totalGrow = 0.0;

        foreach ($this->children as $index => $child) {
            $grow = $child->grow();
            $totalGrow += (float) $grow;
            $basis = $child->basis();

            if (!\is_nan($basis)) {
                $mains[$index] = $basis;
                continue;
            }

            // 有界主轴下的纯 grow 子：起点恒 0，不预量（第二遍才量，C4 只量一次）
            if ($mainBounded && $grow > 0 && $child->shrink() === 0) {
                $mains[$index] = 0.0;
                continue;
            }

            // shrink 子要自然尺寸做压缩基准；无界主轴时所有子都只能靠自然尺寸
            $childMainMax = ($mainBounded && $child->shrink() === 0) ? max(0.0, $maxMain) : INF;
            $child->layout($this->childConstraints($child, $childMainMax, $maxCross));
            $mains[$index] = $vertical ? $child->size()->height : $child->size()->width;
        }

        $gap = $this->spacing * max(0, count($this->children) - 1);

        // ── 第二遍：有界主轴 ⇒ 加正剩余 / 压负溢出 ──────────────────
        if ($mainBounded) {
            $mains = $this->allocate($mains, $inner, $maxMain, $gap, $totalGrow);
        }
        $mainSize = array_sum($mains) + $gap;

        // ── 溢出策略是布局期行为，不是绘制期补丁 ─────────────────────
        // Report / Scroll 都在 handleOverflow 里中止（后者"不支持"，指路 ScrollView）；
        // 走到这里的只有 Clip ⇒ 盒子夹到可用主轴，子项按自然位置排，超出交给裁剪。
        $reported = $mainSize;
        // 容差：等分子项求和会累积浮点误差（344/7×7 ≈ 344.00000000000006），
        //   裸 `>` 会把"正好放下"误报成溢出。
        if ($mainBounded && $mainSize > $maxMain + LayoutTolerance::EPSILON) {
            $this->handleOverflow($mainSize, $maxMain, $mains);
            $reported = $maxMain;
        }

        $crossSize = 0.0;
        foreach ($this->children as $child) {
            $cross = $vertical ? $child->size()->width : $child->size()->height;
            $crossSize = max($crossSize, $cross);
        }

        // 交叉轴按**盒自身的交叉尺寸**居中，不是约束上限：上限宽松时拿上限居中会把
        //   子项推到盒外（标题落到 y=143 而盒高仅 44.8）。盒尺寸按 `RenderBox::layout`
        //   同口径夹一次：父定死交叉轴时下界顶上来，须按夹后尺寸居中（否则 `Center` 退回 0）。
        $size = new Size(
            $vertical
                ? min($crossSize + $this->padding->horizontal(), $constraints->maxWidth)
                : $reported + $this->padding->horizontal(),
            $vertical
                ? $reported + $this->padding->vertical()
                : min($crossSize + $this->padding->vertical(), $constraints->maxHeight),
        );
        $clamped = $constraints->constrain($size);
        $crossInner = $vertical
            ? $clamped->width - $this->padding->horizontal()
            : $clamped->height - $this->padding->vertical();
        // 主轴余量按**盒自身**的夹后尺寸算，不按约束上限：上限宽松时拿上限分配会把
        //   子项推出盒外（与交叉轴"按盒居中不按上限居中"同一条账）。
        $mainInner = $vertical
            ? $clamped->height - $this->padding->vertical()
            : $clamped->width - $this->padding->horizontal();
        $this->placeChildren($mains, max(0.0, $crossInner), max(0.0, $mainInner));

        return $size;
    }

    protected function contentIntrinsicWidth(float $height): float
    {
        return $this->vertical ? $this->intrinsicCross($height) : $this->intrinsicMain($height);
    }

    protected function contentIntrinsicHeight(float $width): float
    {
        return $this->vertical ? $this->intrinsicMain($width) : $this->intrinsicCross($width);
    }

    // ── 内部 ────────────────────────────────────────────────────────

    /**
     * 分配：起点 → 正剩余按 `grow` 加权加 → 负溢出按 `shrink × 当前尺寸` 加权压。
     *
     * 起点由 `performLayout()` 按子自己的声明算好（`basis` / 0 / 自然尺寸），
     *   本方法不再关心"这一行有没有某类子"。
     * 压缩下限 0、不做 `min-content`：被压到 0 的子不可见但不报错。3 轮上限——
     *   每轮至少冻结一个子，跑满说明 4 个以上子同时被压到 0，交给溢出策略。
     *
     * @param list<float> $mains 每个子的起点（分配前）→ 最终主轴尺寸（分配后）
     * @return list<float>
     */
    private function allocate(
        array $mains,
        BoxConstraints $inner,
        float $maxMain,
        float $gap,
        float $totalGrow,
    ): array {
        $sumStart = $gap;
        foreach ($mains as $value) {
            $sumStart += $value;
        }

        if ($sumStart <= $maxMain) {
            // 正剩余：只给 `grow` 子，分母不含 `shrink`（独立权重，混在一起会让
            //   "只压缩不放大"的子偷走放大份额）
            if ($totalGrow > 0.0) {
                $free = $maxMain - $sumStart;
                foreach ($this->children as $index => $child) {
                    $g = $child->grow();
                    if ($g === 0) {
                        continue;
                    }
                    $mains[$index] += $free * $g / $totalGrow;
                }
            }
        } else {
            // 负溢出：`shrink>0` 的子按 `shrink × 当前尺寸` 加权压缩，压到 0 冻结
            $frozen = [];
            foreach ($this->children as $index => $child) {
                $frozen[$index] = 0;
            }

            for ($round = 0; $round < 3; ++$round) {
                $total = $gap;
                foreach ($mains as $value) {
                    $total += $value;
                }
                $overshoot = $total - $maxMain;
                if ($overshoot <= 0.0) {
                    break;
                }

                $scaledSum = 0.0;
                foreach ($this->children as $index => $child) {
                    if ($frozen[$index] === 1) {
                        continue;
                    }
                    $sc = $child->shrink();
                    if ($sc === 0) {
                        continue;
                    }
                    $scaledSum += (float) $sc * $mains[$index];
                }
                // 没有可压缩的子（或起点都是 0）⇒ 交给溢出策略
                if ($scaledSum <= 0.0) {
                    break;
                }

                $newFrozen = false;
                foreach ($this->children as $index => $child) {
                    if ($frozen[$index] === 1) {
                        continue;
                    }
                    $sc = $child->shrink();
                    if ($sc === 0) {
                        continue;
                    }
                    $cut = $overshoot * ((float) $sc * $mains[$index]) / $scaledSum;
                    $next = $mains[$index] - $cut;
                    if ($next <= 0.0) {
                        $mains[$index] = 0.0;
                        $frozen[$index] = 1;
                        $newFrozen = true;
                    } else {
                        $mains[$index] = $next;
                    }
                }
                // 本轮没人被压到 0 ⇒ 加权公式一次到位，收敛
                if (!$newFrozen) {
                    break;
                }
            }
        }

        // 参与分配的子按最终尺寸紧约束量一次（实际值回填：`width` 保底可能让尺寸变大，
        //   `placeChildren()` 的笔位与 `mainSize` 必须按实际值走）
        foreach ($this->children as $index => $child) {
            $b = $child->basis();
            if ($child->grow() === 0 && $child->shrink() === 0 && \is_nan($b)) {
                continue;   // 非弹性子第一遍已量过，尺寸不受分配影响
            }
            $child->layout($this->tightMain($inner, $mains[$index], $child));
            $mains[$index] = $this->vertical ? $child->size()->height : $child->size()->width;
        }

        return $mains;
    }

    /**
     * 某个子的交叉轴对齐：声明了就用它，否则跟容器。
     *
     * 三处都要用它（约束 / 紧主轴 / 定位）：只在 `placeChildren()` 解析的话，
     *   `STRETCH` 会变成"偏移算 0、尺寸没拉满"的假实现。
     */
    private function resolveAlign(RenderBox $child): FlexAlign
    {
        return $child->alignSelf() ?? $this->crossAlign;
    }

    /**
     * 单个子的约束：主轴 `0..$mainMax`（弹性且有界时由第二遍收紧），
     * 交叉轴 `Stretch` ⇒ 紧约束（拉满），否则上限界。
     */
    private function childConstraints(RenderBox $child, float $mainMax, float $crossMax): BoxConstraints
    {
        $crossBounded = !is_infinite($crossMax);
        // 按**子**解析而非按容器：`alignSelf(STRETCH)` 要能单独拉满某一个子；
        //   未设（null）⇒ 与容器一致，零行为变化。
        $stretch = $this->resolveAlign($child) === FlexAlign::Stretch && $crossBounded;

        // `Stretch` 拉的是交叉轴不是主轴：`Column` ⇒ 宽拉满、`Row` ⇒ 高拉满。
        // 旧实现把主轴与交叉轴写反了（且与 `placeChildren()` 的 `Stretch=>0.0` 相反）；
        //   `Stretch` 在生产代码里长期零用法，写反的死分支不会报错，却会把同级
        //   `Expanded` 挤到 0 宽（真机第一帧 FATAL）。
        if ($this->vertical) {
            return $stretch
                ? new BoxConstraints($crossMax, $crossMax, 0.0, $mainMax)
                : new BoxConstraints(0.0, $crossMax, 0.0, $mainMax);
        }

        return $stretch
            ? new BoxConstraints(0.0, $mainMax, $crossMax, $crossMax)
            : new BoxConstraints(0.0, $mainMax, 0.0, $crossMax);
    }

    /** 主轴紧约束（flex 分配结果） */
    private function tightMain(BoxConstraints $inner, float $main, RenderBox $child): BoxConstraints
    {
        $share = max(0.0, $main);
        // 弹性子也要能被 `alignSelf(STRETCH)` 单独拉满交叉轴 ⇒ 按子解析。
        $stretch = $this->resolveAlign($child) === FlexAlign::Stretch;

        // AOT 类型推断：三元分支里直接放属性读取（`$inner->maxWidth`）会被推成
        //   `php::Variant`，而形参是 `float` ⇒ `C2440`。先落局部标量再传。
        $crossMain = 0.0;
        if ($this->vertical
            && $stretch
            && $inner->hasBoundedWidth()) {
            $crossMain = $inner->maxWidth;
        }

        // 水平同理：`Row` 的交叉轴是**高**，弹性子也要拉满，否则同行高度参差。
        $crossCross = 0.0;
        if (!$this->vertical
            && $stretch
            && $inner->hasBoundedHeight()) {
            $crossCross = $inner->maxHeight;
        }

        if ($this->vertical) {
            return new BoxConstraints($crossMain, $inner->maxWidth, $share, $share);
        }

        return new BoxConstraints(
            $share,
            $share,
            $crossCross,
            $inner->maxHeight,
        );
    }

    /**
     * @param list<float> $mains
     * @param float $crossMax 交叉轴可用量
     * @param float $mainMax 主轴可用量（盒自身夹后尺寸减 padding）
     */
    private function placeChildren(array $mains, float $crossMax, float $mainMax): void
    {
        $count = \count($this->children);
        $lead = 0.0;
        $gapExtra = 0.0;

        if ($count > 0) {
            $used = $this->spacing * ($count - 1);
            foreach ($mains as $value) {
                $used += $value;
            }
            // 负剩余 = 溢出 ⇒ 对齐不参与，仍从起点排（落位由 Overflow 策略兜）
            $free = $mainMax - $used;
            if ($free > 0.0) {
                [$lead, $gapExtra] = $this->distribute($free, $count);
            }
        }

        // padding **在这里施加**（不是 paint 期的 translate）：子盒的 `offset` 必须
        //   包含它，否则 `hitTest()` 与 `absoluteOrigin()` 拿到的坐标比画出的差一个
        //   padding ⇒ 命中区与绘制区错位（IME 候选框 / 菜单锚点同受影响）。
        $pen = ($this->vertical ? $this->padding->top : $this->padding->left) + $lead;
        $rtl = $this->textDirection === TextDirection::Rtl;

        // 基线锚点**惰性**求值：它要逐子问 `baseline()`（虚调用 + AOT 下的类型守卫），
        //   而绝大多数 `Row` 的交叉轴是 `Start` / `Center` ⇒ 那些容器一次都不该量。
        $baseline = 0.0;
        $baselineReady = false;

        foreach ($this->children as $index => $child) {
            $cross = $this->vertical ? $child->size()->width : $child->size()->height;
            // `alignSelf` 覆盖容器的 `crossAlign`。
            $align = $this->resolveAlign($child);

            if ($align === FlexAlign::Baseline && !$baselineReady) {
                $baseline = $this->baselineAnchor();
                $baselineReady = true;
            }

            $offset = match ($align) {
                FlexAlign::Center  => max(0.0, ($crossMax - $cross) / 2.0),
                FlexAlign::End     => max(0.0, $crossMax - $cross),
                FlexAlign::Stretch => 0.0,
                FlexAlign::Start   => 0.0,
                // 有基线 ⇒ 基线落在锚点；没有 ⇒ 底边落在锚点（`SizedBox` 图标走这条）
                FlexAlign::Baseline => $this->baselinePlacement($child, $cross, $baseline),
            };

            if ($this->vertical) {
                // 交叉轴是水平：RTL 下 Start/End 翻转（Center / Stretch / Baseline 不变）
                if ($rtl) {
                    if ($align === FlexAlign::Start) {
                        $offset = max(0.0, $crossMax - $cross);
                    } elseif ($align === FlexAlign::End) {
                        $offset = 0.0;
                    }
                }
                $child->setOffset($offset + $this->padding->left, $pen);
            } else {
                // 主轴是水平：RTL 下逻辑坐标整体镜像（Start 在右、End 在左）
                $x = $pen;
                if ($rtl) {
                    $x = $this->padding->left + ($mainMax - ($pen - $this->padding->left) - $mains[$index]);
                }
                $child->setOffset($x, $offset + $this->padding->top);
            }

            // `$gapExtra` 在最后一个子之后也加一次，但 `$pen` 此后不再被读 ⇒ 无观察者
            $pen += $mains[$index] + $this->spacing + $gapExtra;
        }
    }

    /**
     * 交叉轴基线锚点（相对盒顶）：所有**有基线**的子盒里最靠下的那条基线。
     *
     * 没有子报基线时返回 `0.0` 且此时**不参与落位**（`FlexAlign::Baseline` 只在
     * 至少一个子有基线时生效，否则按 `Start` 排）—— 否则"一排纯盒子"会整排上移出盒。
     *
     * 竖直方向（`Column`）恒返回 `0.0`：见 {@see baselinePlacement()}。
     */
    private function baselineAnchor(): float
    {
        if ($this->vertical) {
            return 0.0;
        }

        $anchor = 0.0;
        foreach ($this->children as $child) {
            $value = $child->baseline();
            if ($value !== null && $value > $anchor) {
                $anchor = $value;
            }
        }

        return $anchor;
    }

    /**
     * 一个子盒按基线对齐时的交叉轴偏移。
     *
     * ★ 竖直方向（`Column`）按 `Start` 排并留一条诊断：竖直堆叠里每条基线各占一行，
     *   "对齐"没有几何含义。检查放在这里而不是 `baselineAnchor()`：只有**真的声明了**
     *   `Baseline`（容器级或子级 `alignSelf`）才会走进本方法，普通 `Column` 零代价
     *   —— 早先无条件报，一帧几十个 `Column` 就几十条，还会在 debug 下中止。
     */
    private function baselinePlacement(RenderBox $child, float $cross, float $anchor): float
    {
        if ($this->vertical) {
            Diagnostics::degraded(
                'flex/baseline-on-column',
                'Column（竖直 Flex）不支持 FlexAlign::Baseline —— 按 Start 排。'
                . "\n" . '修法：基线对齐只在 Row 上有意义（交叉轴是竖直方向）。',
            );

            return 0.0;
        }

        // 无基线子按底边当基线（图标与文字混排）。比锚点还高 ⇒ 不推（`max(0)`）：
        // 推上去会把子盒顶出容器边界，裁切比"底边没贴线"更难解释。
        return max(0.0, $anchor - ($child->baseline() ?? $cross));
    }

    /**
     * 剩余空间 → [起点偏移, 每个间隙的额外偏移]。
     *
     * 返回一对而不是在循环里按 case 现算：`SpaceBetween` 的份数是 `n - 1`、
     *   `SpaceAround` 是 `2n`、`SpaceEvenly` 是 `n + 1`，逐子算等于每帧多一次除法。
     *
     * @return array{float, float}
     */
    private function distribute(float $free, int $count): array
    {
        return match ($this->mainAlign) {
            MainAlign::Start => [0.0, 0.0],
            MainAlign::Center => [$free / 2.0, 0.0],
            MainAlign::End => [$free, 0.0],
            // 单个子没有"之间"可填 ⇒ 退化为 Start（与 Flutter 同）
            MainAlign::SpaceBetween => $count > 1 ? [0.0, $free / ($count - 1)] : [0.0, 0.0],
            MainAlign::SpaceAround => [$free / (2.0 * $count), $free / $count],
            MainAlign::SpaceEvenly => [$free / ($count + 1), $free / ($count + 1)],
        };
    }

    /**
     * @param array<int, float> $mains 每个子项在主轴上的自然尺寸（诊断用）
     */
    private function handleOverflow(float $mainSize, float $maxMain, array $mains = []): void
    {
        // 溢出消息带**子项构成**：只说"共需 X 可用 Y"还得自己数；带上类名一眼能分清
        //   "控件太多"（该换行）与"一个控件太宽"（该让它自己收窄）两种病。
        $detail = '';
        if ($mains !== []) {
            $parts = [];
            foreach ($mains as $index => $m) {
                $child = $this->children[$index] ?? null;
                $name = '?';
                if ($child !== null) {
                    $name = \get_class($child);
                    $bs = \strrpos($name, '\\');
                    if ($bs !== false) {
                        $name = \substr($name, $bs + 1);
                    }
                }
                $parts[] = \sprintf('%s %.1f', \preg_replace('/^Render/', '', $name), $m);
            }
            $detail = \sprintf(
                "\n" . '子项：%s（间距 %.1f，%d 个）',
                \implode(' + ', $parts),
                $this->spacing,
                \count($mains),
            );
        }

        match ($this->overflow) {
            Overflow::Clip => null, // 自己夹住（见 performLayout 的 min），子项照自然位置排
            // 窗口帧里"内容比窗口宽"是合法状态（用户拖小了）：裁剪 + 留诊断，不中止；
            //   中止只留给纯布局（测试 / 快照）—— 那里溢出才是写错了。
            Overflow::Report => LayoutTolerance::$windowDriven
                ? LayoutTolerance::clipped(static::class, sprintf(
                    '%s 放不下：子项共需 %.1f，可用只有 %.1f（差 %.1f）—— 窗口比内容窄，超出部分已裁掉。'
                        . '%s'
                        . "\n" . '这不是崩溃：把窗口拖大即可恢复完整显示。'
                        . "\n" . '若想让它自己换行 / 收缩（而不是被裁），改用 Wrap，或给子项加 Flexible / Expanded。',
                    static::class,
                    $mainSize,
                    $maxMain,
                    $mainSize - $maxMain,
                    $detail,
                ))
                : Errors::report(sprintf(
                '%s 放不下：子项共需 %.1f，可用只有 %.1f（差 %.1f）。%s'
                    . "\n" . '修法：① 把窗口拖大，或让子项少占一些；'
                    . '② 允许裁剪则给该容器声明 overflow(Overflow::Clip)（默认策略 Report 会中止）。',
                static::class,
                $mainSize,
                $maxMain,
                $mainSize - $maxMain,
                $detail,
            )),
            // `Scroll` 在**容器上不支持**：本枚举的 `Scroll` 是 `RenderScrollView` 的
            //   行为声明，容器自己滚与 `ScrollView` 职责重叠（已否决）。这不是"还没做"、
            //   是"别这么做" —— 消息必须指路，否则读者以为"等以后实现"。
            Overflow::Scroll => Errors::report(sprintf(
                '%s 不支持 overflow(Overflow::Scroll) —— 容器自己滚动与 ScrollView 职责重叠（已否决）。'
                    . "\n" . '修法：① 把内容包进 `ScrollView`（它持滚动偏移并做视口裁剪）；'
                    . '② 只想裁掉超出部分则用 `Overflow::Clip`。',
                static::class,
            )),
        };
    }

    /** 主轴内禀值：所有子同轴相加 + 间距 */
    private function intrinsicMain(float $otherAxis): float
    {
        $total = 0.0;
        foreach ($this->children as $child) {
            $total += $this->vertical ? $child->intrinsicHeight($otherAxis) : $child->intrinsicWidth($otherAxis);
        }

        return $total + $this->spacing * max(0, count($this->children) - 1);
    }

    /** 交叉轴内禀值：所有子的最大者 */
    private function intrinsicCross(float $otherAxis): float
    {
        $max = 0.0;
        foreach ($this->children as $child) {
            $value = $this->vertical ? $child->intrinsicWidth($otherAxis) : $child->intrinsicHeight($otherAxis);
            $max = max($max, $value);
        }

        return $max;
    }
}
