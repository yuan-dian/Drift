<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Errors;
use Drift\Geometry\Axis;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\TextDirection;
use Drift\Layout\RenderScrollView;
use Drift\Widget\Traits\ScrollControllerHost;
use Drift\Widget\Traits\ScrollViewHost;

/**
 * `LazyList` 的 State：持滚动偏移 + 决定这一帧造哪几格（两个轴共用一份）。
 * 窗口在 build 期算，不在布局期算：布局期拿不到"还没造的 Widget"，
 * 视口主轴长度取上一帧盒的实测值（首帧无盒 ⇒ 退回窗口尺寸，是嵌套视口上界）。
 * ★ 偏移上界必须在此夹：只夹下界的 `scrollBy()` 在内容变短时
 *   会把窗算到列表之外，造出一片空白（不报错）。
 * @internal 应用只认 `LazyColumn` / `LazyRow`
 */
final class LazyListState extends State implements Scrollable, ScrollMetrics, ConstraintObserver
{
    use ScrollViewHost;

    use ScrollControllerHost;

    private TextDirection $textDirection = TextDirection::Ltr;

    /** 这根轴的滚动状态机（偏移 + 动画 + 淡出）；懒建：从没滚过的列表不额外造对象。 */
    private ?ScrollLane $lane = null;

    /** 外部句柄（`ScrollControllerHost` 只读写、不声明） */
    private ?ScrollController $boundController = null;

    /**
     * 锚点：视口起点那一格在**完整内容**里的位置 —— 序号 + 格内滚过的比例（`0..1`，
     * 保留"没对齐到格"的那点偏移）。`anchorKey` 是这一格的身份（`keyOf()` 给的）；
     * 没配 `keyOf` 时恒 `null` ⇒ 内容变短只能按序号夹。
     */
    private int $anchorIndex = 0;
    private float $anchorFrac = 0.0;
    private ?string $anchorKey = null;

    /** 上一次见到的项数 / 格长（判断"内容几何变了没有"） */
    private int $lastCount = -1;

    private float $lastExtent = 0.0;

    /**
     * 上一次 `build()` 造出来的窗口在**完整内容坐标**里的范围 `[start, end)`。
     * 滚动不再 `setState()`，故"窗还盖不盖得住视口"须在 build 之外判：
     * 盖得住只推偏移（0 重建），盖不住才标脏重建窗口。没有这两个数，
     * 滚出缓冲带后下方就是一片空白（且不报错：盒照样画，只是没内容）。
     */
    private float $windowStart = 0.0;

    private float $windowEnd = 0.0;

    /** 本帧 build 用的视口主轴长度（`-1` = 还没 build 过）；约束反馈拿它比 */
    private float $builtViewport = -1.0;

    /**
     * 播种初始偏移（`LazyList::initialOffset()`）。
     * 必须同时播种锚点：`didUpdateWidget()` 用"锚点那一格的 key 还在原位"判内容有没有动，
     * 锚点停在初始值（序号 0、key `null`）时，只要 offset > 0 就会被判成"锚点丢了"
     * ⇒ 第二次重建直接跳回顶部。播种走与滚动同一条 `rememberAnchor()`，口径不会分叉。
     */
    #[\Override]
    public function initState(): void
    {
        $this->pipeline()->addConstraintObserver($this);

        $this->bindScrollController();

        $px = $this->view()->initialOffsetPx();

        if ($px <= 0.0) {
            return;
        }

        $this->lane()->set($px);
        $this->rememberAnchor();
    }

    /**
     * 内容能滚到的最大偏移 —— 用本 Widget 的算术，**不问盒**（覆写 `ScrollViewHost`）。
     *
     * `ScrollView` 的内容长度要布局才知道（只能问盒）；`LazyList` 的由"项数 × 格长"
     * 精确给出。内容刚变、盒还没重建时问盒会答**上一份内容**的上界 —— 句柄据此判
     * "到底了"就会错（正是"回到顶部按钮不熄"的那类误判）。
     * 视口取上一帧 build 的估计：布局期才有精确值，之后没有 State 钩子。
     */
    #[\Override]
    public function maxOffsetOn(Axis $axis): ?float
    {
        if ($axis !== $this->mainAxis()) {
            return null;   // 单轴容器的交叉轴
        }

        if ($this->builtViewport < 0.0) {
            return 0.0;   // 还没 build 过 ⇒ 没有视口可减
        }

        return max(0.0, $this->contentExtent() - $this->builtViewport);
    }

    /** 完整内容的主轴长度（含两端内边距）—— `build()` / 夹取 / 上界读数同源 */
    private function contentExtent(): float
    {
        $view = $this->view();
        $insets = $view->insetsFor($this->textDirection);
        $vertical = $view->isVertical();

        return ($vertical ? $insets->top : $insets->left)
            + count($view->itemsList()) * $view->itemExtent()
            + ($vertical ? $insets->bottom : $insets->right);
    }

    /** @internal 卸载即解绑：句柄留着死 State 会滚到虚空的盒上 */
    #[\Override]
    public function dispose(): void
    {
        $this->pipeline()->removeConstraintObserver($this);
        $this->unbindScrollController();
    }

    /**
     * 布局后自检：视口与 build 时用的不一样 ⇒ 本帧重造窗口。
     *
     * 首帧必然触发一次（build 时还没有盒 ⇒ 用了窗口尺寸兜底），这正是要根治的
     * 「先按窗口造一版、下一帧才纠正」。稳态返回 `null`，不多跑一轮 layout。
     */
    public function pollConstraintDrift(): ?string
    {
        /** @var RenderScrollView|null $box */
        $box = $this->element()?->effectiveBoxOf(RenderScrollView::class);
        $constraints = $box === null ? null : $box->constraints();
        if ($constraints === null) {
            return null;
        }

        $vertical = $this->view()->isVertical();
        $limit = $vertical ? $constraints->maxHeight : $constraints->maxWidth;
        if (\is_infinite($limit)) {
            return null;   // 无界：视口跟随内容 / 声明值，没有可比的数
        }

        $now = max(0.0, $limit);
        $used = $this->builtViewport;
        if ($used >= 0.0 && \abs($now - $used) <= 0.5) {
            return null;
        }

        $this->markDirty();

        return \sprintf(
            '%s: 视口 %s → %.1f',
            $this->view()->kindName(),
            $used < 0.0 ? '未定' : \sprintf('%.1f', $used),
            $now,
        );
    }

    /**
     * 滚动 Δ（逻辑像素；正 = 内容上移，即"往下看"）。
     * 能不重建就不重建：偏移只改两个数，不改"有哪些子"；窗口仍盖得住视口
     * ⇒ 推给盒（就地改 + 标重排）即可；只有滚出缓冲带才标脏重建。
     * ★ 回写**盒夹过的值**（不是 `$next`）：内容变短时 State 里那个"增量累加值"
     *   会长期大于上限，之后每笔增量都先消耗死区 —— 真机表现"滚轮转了画面不动"。
     * ★ 动画期间每帧都走一次换窗判断（tickFrame 调本方法）：一步 5px 也可能跨过
     *   缓冲带边界，跳过就"滑过去时下方露白"。
     */
    public function scrollBy(float $delta): void
    {
        $box = $this->scrollBox();

        // 盒还没挂（首帧之前 / 盒被换掉）⇒ 只改字段 + 标脏：没有盒就没有
        //   "就地推给盒"这回事，只能等下一次 build 把值递下去。
        if ($box === null) {
            if (!$this->lane()->move($delta, static fn(float $value): float => $value)) {
                return;
            }

            $this->setState(function (): void {
                $this->rememberAnchor();
            });

            $this->syncController();

            return;
        }

        $axis = $this->mainAxis();
        $moved = $this->lane()->move(
            $delta,
            static function (float $value) use ($box, $axis): float {
                return $box->setScrollOffset($axis, $value);
            },
        );
        if (!$moved) {
            return;
        }

        $this->rememberAnchor();

        // 窗口盖不住视口 ⇒ 必须重建（否则下方/上方是空白）
        $size = $box->size();
        $viewport = $size === null ? 0.0 : ($axis === Axis::Vertical ? $size->height : $size->width);
        if ($viewport <= 0.0 || !$this->windowCovers($viewport)) {
            $this->markDirty();
        }

        $this->syncController();
    }

    /**
     * 上一帧造的窗口是否完整盖住当前视口 `[offset, offset+viewport)`。
     * 用 `offset`（盒已夹过）而不是调用方传的 `$next`：滚到边界时盒会把值夹回，
     * 按未夹的值判会以为"还没滚到" ⇒ 多标一次脏。
     */
    private function windowCovers(float $viewport): bool
    {
        $offset = $this->lane()->offset();

        return $offset >= $this->windowStart && $offset + $viewport <= $this->windowEnd;
    }

    /**
     * 内容变了 ⇒ 按锚点还原偏移，再让偏移落回新上界。
     * 每次父重建都走到这里，故先判"内容几何变没变"：配 `keyOf` 看锚点 key 是否仍在原位
     * （O(1)），没配看项数 / 格长；判不出就不动，否则浮点误差会磨掉滚动位置。
     * 按 key 不按序号：筛选后锚点项不存在时，按序号夹会跳到末尾（比回顶部更糟）；
     * 找不到 key ⇒ 回顶部。O(n) 只在内容变时跑一次。
     *
     * ★ **还原之后必须夹**：`ScrollLane::set()` 不知道内容长度，目标值可能超过新上界
     *   （"锚点还在原位"那条尤其容易漏 —— 位置不用动，上界却变小了）。夹前值留在
     *   `lane` 里，句柄读到的就是假位置：应用判"到底了"会误判成真。
     * ★ **夹完必须报**：还原是偏移的第二个写入口（第一个是 `scrollBy()`），不叫
     *   `syncController()` 就是"界面回顶了，回调没来"。
     */
    #[\Override]
    public function didUpdateWidget(Widget $widget): void
    {
        parent::didUpdateWidget($widget);
        $this->textDirection = $this->element()?->context()->textDirection() ?? $this->textDirection;
        $this->bindScrollController();

        if (!$widget instanceof LazyList) {
            return;
        }

        $items = $widget->itemsList();
        $count = count($items);
        $extent = $widget->itemExtent();
        $insets = $widget->insetsFor($this->textDirection);
        $vertical = $widget->isVertical();
        // 主轴起始内边距：纵向是上、横向是左（内容从哪儿开始）
        $insetStart = $vertical ? $insets->top : $insets->left;
        $countChanged = $count !== $this->lastCount;
        $extentChanged = $extent !== $this->lastExtent;
        $this->lastCount = $count;
        $this->lastExtent = $extent;

        // 从没滚过（或正好在起点）⇒ 锚点就是"起点"，没什么要还原；
        //   这条早退还挡掉"主轴起始内边距"：没滚时 offset 是 0，还原会把它
        //   算成 insetStart ⇒ 一帧白跳。
        if ($this->lane()->offset() <= 0.0) {
            return;
        }

        $keyOf = $widget->keyMapper();
        $target = $this->lane()->offset();   // 默认：位置不动，只夹上界

        if ($keyOf === null) {
            if (!$countChanged && !$extentChanged) {
                return;   // 项数与格长都没变 ⇒ 按序号的锚点本来就在原位
            }

            // 无 keyOf ⇒ 按序号夹（行为可预测，允许跳）
            $index = min($this->anchorIndex, max(0, $count - 1));
            $this->anchorIndex = $index;
            $target = $insetStart + ($index + $this->anchorFrac) * $extent;
        } else {
            // O(1) 判据：锚点那一格的 key 还在原位 ⇒ 内容没动到锚点
            $here = $this->anchorIndex < $count ? (string) $keyOf($items[$this->anchorIndex]) : null;
            if ($here !== null && $here === $this->anchorKey) {
                if (!$countChanged && !$extentChanged) {
                    return;   // 锚点原位、几何没变 ⇒ 什么都不用做
                }

                // 格长变了 ⇒ 按新格长重算位置（只变项数则位置不动，只等下面夹上界）
                if ($extentChanged) {
                    $target = $insetStart + ($this->anchorIndex + $this->anchorFrac) * $extent;
                }
            } else {
                $found = -1;
                if ($this->anchorKey !== null) {
                    for ($i = 0; $i < $count; $i++) {
                        if ((string) $keyOf($items[$i]) === $this->anchorKey) {
                            $found = $i;

                            break;
                        }
                    }
                }

                if ($found < 0) {
                    // 锚点项被筛掉了 ⇒ 回起点（不夹到末尾：那比回起点更糟）
                    $target = 0.0;
                    $this->anchorIndex = 0;
                    $this->anchorFrac = 0.0;
                    $this->anchorKey = null;
                } else {
                    $this->anchorIndex = $found;
                    $target = $insetStart + ($found + $this->anchorFrac) * $extent;
                }
            }
        }

        $this->applyRestored($target);
    }

    /**
     * 还原值落地：**先夹、再落、再报**。
     * ★ 值没变就什么都不做：同一算式重算会让浮点值漂一点点，反复重建就能磨掉位置。
     * ★ 夹过的值可能不在格边界（锚点行被上界截掉一截）⇒ 锚点跟着 offset 走，
     *   否则下次内容变时"锚点还在原位"会按**旧**的格判，位置差一行。
     */
    private function applyRestored(float $target): void
    {
        $value = min(max(0.0, $target), $this->maxOffset());
        if ($value === $this->lane()->offset()) {
            return;
        }

        $this->lane()->set($value);
        if ($value > 0.0) {
            $this->rememberAnchor();
        }
        $this->syncController();
    }

    /**
     * 记下"视口起点是哪一格的哪个位置"。
     * 只在偏移真的变了时调（`scrollBy()` 里）—— 内容变时的还原走
     *   `didUpdateWidget()`，两者方向相反，混在一起会互相覆盖。
     * 主轴起始内边距要从偏移里扣掉：格子从 `insets` 的起始边开始，
     *   `offset = 0` 时视口起点是内边距而非第 0 格。
     */
    private function rememberAnchor(): void
    {
        $view = $this->view();
        $extent = $view->itemExtent();
        if ($extent <= 0.0) {
            return;
        }

        $insets = $view->insetsFor($this->textDirection);
        $vertical = $view->isVertical();
        $start = $vertical ? $insets->top : $insets->left;
        $main = max(0.0, $this->lane()->offset() - $start);
        $index = (int) floor($main / $extent);

        $this->anchorIndex = $index;
        $this->anchorFrac = ($main - $index * $extent) / $extent;

        $keyOf = $view->keyMapper();
        if ($keyOf === null) {
            $this->anchorKey = null;

            return;
        }

        $items = $view->itemsList();
        $this->anchorKey = isset($items[$index]) ? (string) $keyOf($items[$index]) : null;
    }

    public function build(BuildContext $ctx): Widget
    {
        $view = $this->view();
        $this->textDirection = $ctx->textDirection();
        $vertical = $view->isVertical();
        $items = $view->itemsList();
        $count = count($items);
        $extent = $view->itemExtent();
        $insets = $view->insetsFor($this->textDirection);

        // 主轴两端的内边距属于内容（纵向是上下、横向是左右）
        $start = $vertical ? $insets->top : $insets->left;

        // 完整内容的主轴长度（含主轴内边距）—— 滚动条与可滚上限都按它算
        $total = $this->contentExtent();

        $viewport = $this->viewportEstimate($ctx, $vertical);
        $this->builtViewport = $viewport;
        $offset = min(max(0.0, $this->lane()->offset()), max(0.0, $total - $viewport));

        // ★ 回写夹过的值：`didUpdateWidget()` 的上界用上一帧视口，同帧换视口时两者会差
        //   一点；不写回就是"画面用夹值、句柄读夹前值"。不通知 —— build 期不能跑应用
        //   回调，下一次滚动 / 更新会补报。锚点跟着走（夹过的值可能不在格边界）。
        if ($offset !== $this->lane()->offset()) {
            $this->lane()->set($offset);
            if ($offset > 0.0) {
                $this->rememberAnchor();
            }
        }

        // 窗口：完整内容坐标 [offset, offset+viewport) 换算成序号区间
        $overscan = $view->overscanPx();
        $first = (int) floor(max(0.0, $offset - $overscan - $start) / $extent);
        $last = (int) ceil(max(0.0, $offset + $viewport + $overscan - $start) / $extent);
        $first = max(0, min($first, $count));
        $last = max($first, min($last, $count));

        // 记下这扇窗的内容坐标范围（滚动期靠它判"要不要重建窗口"，见 `$windowStart`）。
        // 写成 `$start + 序号×格长`：与下面的 `sliceOrigin` 同源，改一处不会漂。
        $this->windowStart = $start + $first * $extent;
        $this->windowEnd = $start + $last * $extent;

        $cells = [];
        for ($i = $first; $i < $last; $i++) {
            // key = 绝对序号（不是窗内序号）：窗口滑动一格时第 k 格仍是第 k 格
            //   ⇒ diff 只增删两端各一个 Element；用窗内序号做 key 则每滚一格
            //   重建全部格子（State 全丢）。
            $cells[] = $this->sizedCell($view->buildItem($items[$i]), $extent, $vertical, $i);
        }

        $child = $this->stack($cells, $vertical);

        // 交叉轴内边距：每一格都要让开（纵向是左右、横向是上下）
        $crossStart = $vertical ? $insets->left : $insets->top;
        $crossEnd = $vertical ? $insets->right : $insets->bottom;
        if ($crossStart > 0.0 || $crossEnd > 0.0) {
            $child = Padding::make($child)->padding(
                $vertical
                    ? EdgeInsets::only($crossStart, 0.0, $crossEnd, 0.0)
                    : EdgeInsets::only(0.0, $crossStart, 0.0, $crossEnd)
            );
        }

        // 窗的起点 = 完整内容里"第 first 格"的主轴坐标
        $opacity = $this->lane()->fade()->opacity();

        return ScrollViewBox::make($offset, $vertical, $child, $total, $start + $first * $extent, $opacity);
    }

    /**
     * 一格：主轴定长 + 绝对序号做 key。
     * 拆成两个 `return` 而不是 `$vertical ? ->height() : ->width()`：tpc 对
     *   "三元两支类型不同"会推成联合类型，而 `height()` / `width()` 各自返回 `static`。
     *   声明返回 `Widget` 后两支都只是子类型 ⇒ 只需一次向上转换。
     */
    private function sizedCell(Widget $child, float $extent, bool $vertical, int $index): Widget
    {
        if ($vertical) {
            return SizedBox::make($child)->height($extent)->key($index);
        }

        return SizedBox::make($child)->width($extent)->key($index);
    }

    /**
     * 子层容器：纵向 `Column`、横向 `Row`。
     * 同样拆两个 `return`（`Column` / `Row` 是两个具体类，三元会推联合）。
     */
    private function stack(array $cells, bool $vertical): Widget
    {
        if ($vertical) {
            return Column::make()->children($cells);
        }

        return Row::make()->children($cells);
    }

    /**
     * 视口主轴长度：取**本帧布局要拿到的约束**（`RenderBox::constraints()`）。
     *
     * ★ 读布局的入参约束，不读"上一帧盒的 size"：首帧没有盒时拿窗口尺寸当上界 ⇒
     *   窗口宽 ≠ 视口宽时首帧错版式。约束与 `RenderScrollView` 算视口用的是同一份数。
     * ★ 无界 ⇒ 退回"自己声明的视口"再退回 `ctx`：浮层里主轴是无界的，退到
     *   `ctx` 会把 60 格全部造出来（虚拟化静默失效）。
     */
    private function viewportEstimate(BuildContext $ctx, bool $vertical): float
    {
        $window = $vertical ? $ctx->height : $ctx->width;

        $box = $this->scrollBox();
        if ($box !== null) {
            $constraints = $box->constraints();
            if ($constraints !== null) {
                $limit = $vertical ? $constraints->maxHeight : $constraints->maxWidth;
                if (!\is_infinite($limit) && $limit > 0.0) {
                    return $limit;
                }
            }
        }

        // ★ 自己声明了视口 ⇒ 用它。必须排在 `$ctx` 之前（理由见上）。
        $declared = $this->view()->viewportExtentPx();
        if ($declared > 0.0) {
            return $declared;
        }

        return max(0.0, $window);
    }

    protected function mainAxis(): Axis
    {
        return $this->view()->isVertical() ? Axis::Vertical : Axis::Horizontal;
    }

    protected function scrollBox(): ?RenderScrollView
    {
        $box = $this->element()?->effectiveBoxOf(RenderScrollView::class);

        return $box instanceof RenderScrollView ? $box : null;
    }

    protected function scrollController(): ?ScrollController
    {
        return $this->view()->controllerValue();
    }

    private function view(): LazyList
    {
        $widget = $this->widget();
        if (!$widget instanceof LazyList) {
            // 框架不变量：StatefulElement 按 get_class 配对，配错不可能发生
            Errors::report('LazyListState 只能配 LazyList（框架内部不变量被破坏）');
        }

        return $widget;
    }
}
