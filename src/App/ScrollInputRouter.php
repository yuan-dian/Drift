<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Geometry\Axis;
use Drift\Geometry\Rect;
use Drift\Input\PointerEvent;
use Drift\Layout\RenderBox;
use Drift\Layout\ScrollBarGeometry;
use Drift\Layout\ScrollBarHost;
use Drift\Widget\Element;
use Drift\Widget\Scrollable;
use Drift\Widget\States;

/**
 * **滚动输入路由**（S1 第 5 步）：滚轮 / 滚动条 / 焦点滚进视口。
 * ```text
 * ScrollEvent ──▶ scrollAt()（沿命中链找**第一个真能滚的** Scrollable，只滚它）
 * PointerEvent ──▶ beginBarPress() ──thumb──▶ dragThumb() ──up/leave──▶ finishThumbDrag()
 *                                  └─track──▶ pageByBar()（就地翻一屏）
 * 键盘焦点切换 ──▶ revealFocused()
 * ★ **滚动条不是子盒**（`paint()` 画的胶囊，命中测试看不见它）⇒ **整条轨道**上的按下都不派发给内容：
 *   落在 thumb 上起拖动，落在空白处翻一页。`beginBarPress()` 返回 true = 吞掉（调用方直接 return）。
 *   只认 thumb 时轨道是个洞：点表格右缘会选中格子、点按钮右缘会激活按钮，且什么都不报。
 * ★ 只经 `FocusReadHost` 的 `focus()` 摸宿主持位链：滚轮与滚动条命中都是纯函数式（root / focus 由调用方传入），只有 `revealFocused()` 要读当前焦点。**不要** `TextEditingHost` —— 这里从不碰剪贴板。
 * @internal S1 的拆分片，同 `FocusManager` —— 不是应用契约
 */
final class ScrollInputRouter
{
    /**
     * 进行中的 thumb 拖动状态（`null` = 没有）。
     * `array{state: Scrollable, box: ScrollBarHost, axis: Axis, onThumb: bool, last: float, thumbStart: float, thumbEnd: float}` —— `axis` 是这条 thumb 的轴（表有两根条，拖动中必须记住拖的是哪根，否则每帧重新判定会把横向拖动判成纵向）；`last` 是该轴上一次指针位置（映射"thumb 走多远、内容走多远"）；`thumbStart` / `thumbEnd` 是 thumb 沿轴的两端（根坐标，判"点在条的上方还是下方"）。
     * 盒每步现取会丢（帧末 flush 重建），但 thumb 拖动几何必须同一帧内连续 ⇒ 这里记盒（拖动不跨帧重建，指针 move 之间没有 settle）。
     */
    private ?array $thumbDrag = null;

    public function __construct(private FocusReadHost $host)
    {
    }

    /**
     * 滚轮路由：沿父链找**第一个真能滚这个方向的**视口，只滚它一个。
     *
     * ★ 不是"最近的那个"。内层装得下（`maxScroll == 0`）或已经滚到头时，
     *   最近的那个收下这笔增量却什么都不做 —— 用户看到的是一片死区：表单页
     *   里的短列表、滚到底的表格，轮子转它不动、页面也不动。命中的祖先视口
     *   同样罩着这个坐标，所以"内层不动就换外层"不抢它的活。
     * ★ 只滚一个：内层还能动就绝不越过它 —— 那才是"外层不吞内层事件"。
     * ★ 三态判据在 `ScrollBarHost::canScrollBy()`：只有 `false`（真到头）才往上
     *   找；`null`（盒没排过）当"能"，照旧交给它。猜着往上跳会把首帧前的滚轮
     *   滚到错容器上。
     *
     * ★ 判据用 `scrollAxes()`（结构性：有几根轴），不是"当前是否溢出"：后者在
     *   "盒未布局 / 上限恒 0"时会把事件吞掉 —— 滚轮必须先于布局正确工作。
     *   能不能真滚是另一件事，由 `canScrollBy()` 单独回答。
     *
     * 走 `glideByAxis()` 而非 `scrollByAxis()`：滚轮是离散事件（一格 48px），
     * 摊成若干帧才是"滑过去"，不重写既有的夹取 / 换窗 / 锚点 / 提交编辑。
     * `thumb` 拖动不走这里（见 `dragThumb()`）：拖动须 1:1 跟手，动画化会漂移。
     */
    public function scrollAt(?Element $element, Axis $axis, float $delta): void
    {
        for ($node = $element; $node !== null; $node = $node->parent()) {
            $state = States::of($node);
            if (!$state instanceof Scrollable) {
                continue;
            }

            $host = $this->barHostOf($state->element());
            // 没有滚动条宿主盒 ⇒ 不知道它有几根轴，交给 State 自己判（问错轴它忽略）
            $target = $host === null ? $axis : $this->axisFor($host, $axis);
            if ($target === null) {
                continue;   // 这根轴它没有，也不符合竖向回落 ⇒ 接不了，往上找
            }
            if ($host !== null && $host->canScrollBy($target, $delta) === false) {
                continue;   // 到头了 ⇒ 让上层接
            }

            $state->glideByAxis($target, $delta);

            return;
        }
    }

    /**
     * 这笔滚轮该落到这个容器的哪根轴；`null` = 它接不了。
     *
     * 竖向是默认手势 ⇒ 单轴容器用它唯一那根；横向是明确意图 ⇒ 不回落。
     */
    private function axisFor(ScrollBarHost $host, Axis $axis): ?Axis
    {
        $axes = $host->scrollAxes();
        if ($this->axisListed($axes, $axis)) {
            return $axis;
        }

        return $axis === Axis::Vertical && \count($axes) === 1 ? $axes[0] : null;
    }

    /**
     * `Axis` 是否在某份轴清单里。
     * 手写循环而非 `in_array()`：AOT 下对 enum 的松散比较不可靠（`in_array` 默认非 strict），`===` 是阶段 5 已验过的比较方式。
     * @param list<Axis> $axes
     */
    private function axisListed(array $axes, Axis $axis): bool
    {
        foreach ($axes as $candidate) {
            if ($candidate === $axis) {
                return true;
            }
        }

        return false;
    }

    /**
     * 命中滚动条（`null` = 没点在条上）。
     *
     * ★ **沿整条父链问，不是只问最近那个 `Scrollable`**：内层装得下（没有条）时，
     *   它照样挡在指针与外层的条之间 —— 只问最近一个就答"这里没有条"，而屏幕上
     *   明明画着外层那根。
     * ★ **从最外层问起**：条的绘制顺序是"先内容、后条"，两层条重叠时看得见的是
     *   外层那根 ⇒ 命中也该归它。
     * @return null|array{state: Scrollable, box: ScrollBarHost, axis: Axis, onThumb: bool, last: float, thumbStart: float, thumbEnd: float}
     */
    private function barHitAt(float $x, float $y, Element $root, FocusManager $focus): ?array
    {
        $hit = $focus->hitTest($x, $y, $root);
        $element = $hit === null ? null : $focus->elementAt($root, $hit);

        /** @var list<Scrollable> $chain 命中链上的全部滚动容器，由内到外 */
        $chain = [];
        for ($node = $element; $node !== null; $node = $node->parent()) {
            $state = States::of($node);
            if ($state instanceof Scrollable) {
                $chain[] = $state;
            }
        }

        for ($i = \count($chain) - 1; $i >= 0; $i--) {
            $bar = $this->barAt($chain[$i], $x, $y);
            if ($bar !== null) {
                return $bar;
            }
        }

        return null;
    }

    /**
     * 这个点落在这个容器的哪根条上（`null` = 不在条上）。
     *
     * **按反序遍历 `scrollAxes()`**：清单是绘制顺序（先画的在前），后画的压在先画的
     * 上面 ⇒ 命中反过来问，否则右下角会抓到横条（看得见的是竖条）。与 `RenderBox`
     * 逆序问子盒同例。
     * 容差 2px 只给 thumb：条只有 6px 宽，像素级精确抓取对鼠标过于苛刻；轨道是
     * 整条带（含贴边空隙），本来就好点。
     * @return null|array{state: Scrollable, box: ScrollBarHost, axis: Axis, onThumb: bool, last: float, thumbStart: float, thumbEnd: float}
     */
    private function barAt(Scrollable $state, float $x, float $y): ?array
    {
        $raw = $this->barBoxOf($state->element());
        if ($raw === null) {
            return null;
        }

        $host = $raw instanceof ScrollBarHost ? $raw : null;
        $size = $raw->size();
        if ($host === null || $size === null) {
            return null;
        }

        [$originX, $originY] = RenderBox::absoluteOrigin($raw);

        $axes = $host->scrollAxes();
        for ($i = \count($axes) - 1; $i >= 0; $i--) {
            $axis = $axes[$i];
            $max = $host->maxScroll($axis);
            if ($max <= 0.0) {
                continue;   // 不溢出 ⇒ 没画条，别占像素
            }

            $track = ScrollBarGeometry::trackRect($size, $max, $axis);
            if ($track === null) {
                continue;
            }

            $left = $originX + $track->left;
            $top = $originY + $track->top;
            if ($x < $left || $x > $left + $track->width
                || $y < $top || $y > $top + $track->height) {
                continue;
            }

            $thumb = $host->thumbRectInRoot($axis);
            $onThumb = false;
            $start = 0.0;
            $end = 0.0;
            if ($thumb !== null) {
                $onThumb = $x >= $thumb->left - 2.0 && $x <= $thumb->left + $thumb->width + 2.0
                    && $y >= $thumb->top - 2.0 && $y <= $thumb->top + $thumb->height + 2.0;
                $start = ScrollBarGeometry::project($thumb->left, $thumb->top, $axis);
                $end = $start + ($axis === Axis::Vertical ? $thumb->height : $thumb->width);
            }

            return [
                'state' => $state,
                'box' => $host,
                'axis' => $axis,
                'onThumb' => $onThumb,
                'last' => ScrollBarGeometry::project($x, $y, $axis),
                'thumbStart' => $start,
                'thumbEnd' => $end,
            ];
        }

        return null;
    }

    /**
     * 找 State 对应的滚动条宿主盒（**类型转换只在这一处**）。
     * 独立方法而非就地 `instanceof`：返回类型声明成 `?ScrollBarHost` 才是干净窄化。
     */
    private function barHostOf(?Element $element): ?ScrollBarHost
    {
        $box = $this->barBoxOf($element);

        return $box instanceof ScrollBarHost ? $box : null;
    }

    /**
     * 同一个盒按 `RenderBox` 拿（`revealFocused()` 要 `absoluteOrigin()`）。
     *
     * 不检查 `instanceof ScrollBarHost`：`findBoxOf()` 就是按那个类名筛的，
     * 拿到的必然是它的实现。两个面分开给，是因为调用处要么只用接口读数、
     * 要么只用几何，合成一个返回类型会逼变量同时被当两种类型用。
     */
    private function barBoxOf(?Element $element): ?RenderBox
    {
        return $element?->findBoxOf(ScrollBarHost::class);
    }

    /**
     * 按下落在滚动条上（`true` = 吞掉，调用方直接 return）。
     *
     * 条不是子盒 ⇒ 命中测试看不见它，只能在这里先于内容接管。**整条轨道都归它**：
     * 落在 thumb 上起拖动，落在空白处翻一屏。只接管 thumb 时，轨道就是个洞 ——
     * 按下会穿到内容（表格右缘一点就选中格子），而且没有任何反馈。
     */
    public function beginBarPress(float $x, float $y, Element $root, FocusManager $focus): bool
    {
        $bar = $this->barHitAt($x, $y, $root, $focus);
        if ($bar === null) {
            return false;
        }

        if ($bar['onThumb']) {
            $this->thumbDrag = $bar;

            return true;
        }

        $this->pageByBar($bar, $x, $y);

        return true;
    }

    /**
     * 点轨道空白处：往那一侧翻一屏。
     *
     * 步长问盒（`pageStep()`）而不是自己算：表格要扣表头、多行框要扣内边距，
     * 只有盒知道"一屏"是多高。走 `scrollByAxis()` 而非 `glideByAxis()`：
     * 点击是离散的一步，与 `PageUp` / `PageDown` 同一语义（滚轮才摊成动画）。
     */
    private function pageByBar(array $bar, float $x, float $y): void
    {
        /** @var Scrollable $state */
        $state = $bar['state'];
        /** @var ScrollBarHost $box */
        $box = $bar['box'];
        /** @var Axis $axis */
        $axis = $bar['axis'];

        $step = $box->pageStep($axis);
        if ($step <= 0.0) {
            return;   // 没有可视内容 ⇒ 没得翻
        }

        $at = ScrollBarGeometry::project($x, $y, $axis);
        if ($at < (float) $bar['thumbStart']) {
            $state->scrollByAxis($axis, -$step);
        } elseif ($at > (float) $bar['thumbEnd']) {
            $state->scrollByAxis($axis, $step);
        }
    }

    public function isDraggingThumb(): bool
    {
        return $this->thumbDrag !== null;
    }

    /**
     * thumb 拖动的一步：位移 → 滚动量（按**拖的那条轴的**分量算）。
     * 映射是"thumb 走多远、内容走多远"：`dy * maxScroll / thumbTravel`，thumb 下移 ⇒ offset 增大（看到下面），与 `scrollBy` 正向语义一致，不需额外取反（滚轮那层已在壳里翻译过）。
     * 走 `scrollByAxis()` 而非 `scrollBy()`：后者是主轴语义，表的横条在主轴（纵向）之外 —— 用 `scrollBy()` 会把横向拖动喂给纵向偏移。
     */
    public function dragThumb(PointerEvent $event): void
    {
        $drag = $this->thumbDrag;
        if ($drag === null) {
            return;
        }

        /** @var Scrollable $state */
        $state = $drag['state'];
        /** @var ScrollBarHost $box */
        $box = $drag['box'];
        /** @var Axis $axis */
        $axis = $drag['axis'];

        $travel = $box->thumbTravel($axis);
        $max = $box->maxScroll($axis);
        if ($travel <= 0.0 || $max <= 0.0) {
            return;
        }

        $now = ScrollBarGeometry::project($event->x, $event->y, $axis);
        $delta = ($now - (float) $drag['last']) * $max / $travel;
        if ($delta !== 0.0) {
            $state->scrollByAxis($axis, $delta);
        }

        $this->thumbDrag['last'] = $now;
    }

    /** thumb 拖动收口（up / leave / 窗口失活 / ESC）。幂等。 */
    public function finishThumbDrag(): void
    {
        $this->thumbDrag = null;
    }

    /**
     * 把**当前焦点**滚进它所在的每一层滚动视口（键盘可达性硬要求）。
     *
     * ★ **逐层**，不是只滚最近一层：焦点在"页面里的表格 / 多行框"里时，把格子
     *   滚进表格视口还不够 —— 表格本身可能整个在页面视口外。只做最近一层，
     *   焦点框就画在屏幕外，按 Tab 看起来"焦点消失了"。
     * ★ 目标矩形**每层按该层的内容坐标重算**：`absoluteOrigin()` 已把各层滚动
     *   偏移算进去，再加回该层的 `appliedOffset()` 就回到它的内容坐标。必须在
     *   循环里算 —— 上一层刚滚过，下一层的绝对原点已经变了。
     * ★ 不按轴挑一根：双轴容器（`Table`）两轴都可能要滚，交给 `ensureVisible()`
     *   自己决定，它知道自己的轴。
     * ★ 焦点控件**还没挂盒**（虚拟列表未造出的行 / 刚换过树）⇒ 不动，也是
     *   `LazyColumn` 既有边界：Tab 只能在已造出的行之间走。
     */
    public function revealFocused(): void
    {
        $focused = $this->host->focus()?->focused();
        $box = $focused?->effectiveBox();
        if ($focused === null || $box === null) {
            return;
        }

        $size = $box->size();
        if ($size === null) {
            return;
        }

        for ($node = $focused->parent(); $node !== null; $node = $node->parent()) {
            $state = States::of($node);
            if (!$state instanceof Scrollable) {
                continue;
            }

            // 一个盒、两种类型面：几何要 `RenderBox`，偏移读数要 `ScrollBarHost`。
            // 一次查找 + 一次窄化，不合成交叉类型（tpc 对 `@var A&B` 没有保证）。
            $raw = $this->barBoxOf($state->element());
            if ($raw === null) {
                continue;
            }
            $host = $raw instanceof ScrollBarHost ? $raw : null;
            if ($host === null) {
                continue;   // 有盒但不是滚动条宿主 ⇒ 没有偏移读数，跳过它往上找
            }

            [$boxX, $boxY] = RenderBox::absoluteOrigin($box);
            [$originX, $originY] = RenderBox::absoluteOrigin($raw);
            $state->ensureVisible(new Rect(
                $boxX - $originX + $host->appliedOffset(Axis::Horizontal),
                $boxY - $originY + $host->appliedOffset(Axis::Vertical),
                $size->width,
                $size->height,
            ));
        }
    }
}
