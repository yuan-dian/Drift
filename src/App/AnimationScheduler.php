<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Core\Pipeline;
use Drift\Widget\Element;
use Drift\Widget\State;
use Drift\Widget\States;

/**
 * 动画调度：动效活跃表、全树发现与逐节点 tick（一个窗口一份）。
 *
 * ★ 两条路径一帧只走一条：全树发现用于首帧 / 结构变化 / 悬停切换，其余帧只走
 *   活跃表（O(在动节点)，通常 0–5）。绝不能两条都走 —— 盒的 `tickAnimations()`
 *   没有帧戳，同一帧推两次就是动画快进一帧。
 * ★ 帧序号（`State::tickFrameStamped` 的同帧幂等）与访问计数也住这里：它们只服务
 *   动画推进与 `FrameStats`。
 *
 * @internal 由 `AppShell` 持有
 */
final class AnimationScheduler
{
    /**
     * 动效活跃表：本帧需要被 tick 的节点，顺序无关。
     * 存 `Element` 而非 `RenderBox`：盒每次重建被换新，`renderObject()` 才指向当前盒。
     *
     * @var list<Element>
     */
    private array $activeTicks = [];

    /** 累计访问过的节点数（只增；测试按次数断言，时间是噪声）。 */
    private int $animationVisits = 0;

    /** 每帧自增的序列号 —— `State::tickFrameStamped` 用它做同帧幂等（迟到挂载补 tick 用） */
    private int $frameSerial = 0;

    /** 上一帧有没有动画在跑。只读消费者：`continueFrame()` 的续跑节奏、语义推送的档位。 */
    private bool $animating = false;

    /**
     * @param \Closure(): list<Element> $treeRoots 本窗全部渲染树根（主树 + 浮层，按绘制顺序）
     */
    public function __construct(
        private readonly Pipeline $pipeline,
        private readonly \Closure $treeRoots,
    ) {
    }

    /** 新一帧开始：帧序号自增（`State::tickFrameStamped` 用它识别本帧已推进过的状态）。 */
    public function beginFrame(): void
    {
        ++$this->frameSerial;
    }

    public function frameSerial(): int
    {
        return $this->frameSerial;
    }

    public function animationVisits(): int
    {
        return $this->animationVisits;
    }

    public function activeCount(): int
    {
        return \count($this->activeTicks);
    }

    public function isAnimating(): bool
    {
        return $this->animating;
    }

    /**
     * 推进本帧的动画，回答还有没有动画在跑（并记下本帧 `animating`）。
     *
     * ★ 浮层是第二棵树：只走主树的话菜单里的 Spinner 永远不转，且不报错。
     */
    public function tick(float $timestampMs): bool
    {
        // ★ 队列必须**每帧消费**：走全扫时它被全扫覆盖（取走丢弃），走表时并入。
        //   漏消费 ⇒ 下一帧重复入表 ⇒ 同一个盒被推进两次。
        if ($this->pipeline->takeAnimationScan()) {
            $this->pipeline->takeActiveAnimations();
            $this->animating = $this->collectActiveAnimations($timestampMs);

            return $this->animating;
        }

        $this->animating = $this->updateActiveAnimations($timestampMs);

        return $this->animating;
    }

    /**
     * 迟到挂载补 tick：`tick()` 在 settle 之前跑，而页面挂在 settle 段 ⇒ 新挂上的 State
     * 当帧从未被 tick ⇒ 帧时钟不上膛 ⇒ 之后没输入就永远静止。
     * 只 tick 登记表（其他 State 已在 `tick()` 访问过），并跳过已卸载的。
     */
    public function tickLateMounts(float $timestampMs): void
    {
        foreach ($this->pipeline->takeMounted() as $mountedState) {
            /** @var State $mountedState */
            $mountedElement = $mountedState->element();
            if ($mountedElement === null || !$mountedElement->isActive()) {
                continue;
            }

            if ($mountedState->tickFrameStamped($timestampMs, $this->frameSerial)) {
                $this->animating = true;

                // 已在动就必须进活跃表，否则下一帧只走表、没人再 tick 它，动画停在第一帧。
                if (!$mountedElement->isAnimationActive()) {
                    $mountedElement->markAnimationActive(true);
                    $this->activeTicks[] = $mountedElement;
                }
            }
        }
    }

    /**
     * 全树发现：重建活跃表，并回答"还有人在动吗"。
     *
     * ★ 每一棵树都要走（根 + 每个浮层）—— 见 `tick()` 的第一条。
     */
    private function collectActiveAnimations(float $timestampMs): bool
    {
        // ★ 不是"并入"而是**重写**：全扫看得到整棵树，它给出的表才是完整答案。
        //   并入会让已停止的旧表项永远留着（出表只发生在 tick 返回 false 的那一帧，
        //   而全扫帧里它们未必被问到 —— 它们可能已不在树里）。
        $this->activeTicks = [];

        $busy = false;

        foreach (($this->treeRoots)() as $element) {
            if ($this->scanSubtree($element, $timestampMs)) {
                $busy = true;
            }
        }

        return $busy;
    }

    /**
     * `collectActiveAnimations()` 的递归体。
     *
     * ★ **不许短路**：即使已经知道 `$busy` 为真，兄弟子树里的动画也必须收到这一帧，
     *   否则"整棵树里只推进第一个动画"——现象是多个 Spinner 只有一个在转。
     *
     * ★ **标记位与表必须同一个真理**：全扫是唯一"重写全表"的地方，所以它也是唯一
     *   把标记位写成 `false` 的地方 —— 队列被丢弃的那些节点靠这里对齐（它们的标记
     *   位已在 `State::markDirty()` 里置 true，但没进表；不在这里清回来，它们以后
     *   再 `setState` 就不会重新入队了）。
     *
     * ★ 返回值而不是 `bool &$busy` 出参：**tpc 不支持"按引用传固定类型的标量参数"**
     *   （`Cannot create a reference to variable ... of fixed type php::Bool`）。
     *   闭包里的 `use (&$busy)` 它支持 —— 原 `tickSubtree()` 一直是这个形状。
     */
    private function scanSubtree(Element $element, float $timestampMs): bool
    {
        $busy = false;

        $more = $this->tickElement($element, $timestampMs);
        $element->markAnimationActive($more);

        if ($more) {
            $this->activeTicks[] = $element;
            $busy = true;
        }

        $element->visitChildren(function (Element $child) use ($timestampMs, &$busy): void {
            if ($this->scanSubtree($child, $timestampMs)) {
                $busy = true;
            }
        });

        return $busy;
    }

    /**
     * 只走活跃表：合并新登记的，tick 表内的，停下的出表。
     */
    private function updateActiveAnimations(float $timestampMs): bool
    {
        // ① 把 `State::markDirty()` 报上来的并进来 —— O(新增)，不扫树。
        //   ★ 不 `instanceof Element` 验证：App 层不得认 Widget 的具体类（I2 闸门），
        //     而队列只有一个写者（`State`，它塞的是自己的 `element()`）⇒ 类型由
        //     构造保证。放错的后果是当场 `Call to undefined method`，不是静默。
        foreach ($this->pipeline->takeActiveAnimations() as $node) {
            /** @var Element $node */
            if ($node->isAnimationActive()) {
                continue;
            }
            $node->markAnimationActive(true);
            $this->activeTicks[] = $node;
        }

        // ② 只 tick 表里的人
        $busy = false;
        $next = [];

        foreach ($this->activeTicks as $element) {
            // ★ 卸载或**被 Offstage 摘出可见树**即出表（同 takeMounted() 的 isActive() 过滤）：
            //   不跳过就是给隐藏页发帧 —— 动画在没人看时烧 CPU，切回来相位还跑完了。
            if (!$element->isActive()) {
                $element->markAnimationActive(false);
                continue;
            }

            if ($this->tickElement($element, $timestampMs)) {
                $next[] = $element;
                $busy = true;
                continue;
            }

            $element->markAnimationActive(false);
        }

        $this->activeTicks = $next;

        return $busy;
    }

    /**
     * 推进**一个**节点上的两处动画，回答"它还要下一帧吗"。
     *
     * ★ **State 与盒在同一次访问里推进**（`RenderObject::tickAnimations`）：
     *   悬停过渡这类"盒态"动画住在 Render 层、不进 State，分开走两遍就是两次
     *   O(树)。两处的 busy 在这里合成一个返回值，帧末 `continueFrame()` 据此
     *   记一次 `scheduleNextFrame()`。
     */
    private function tickElement(Element $element, float $timestampMs): bool
    {
        ++$this->animationVisits;

        $more = false;

        $state = States::of($element);
        if ($state !== null && $state->tickFrameStamped($timestampMs, $this->frameSerial)) {
            $more = true;
        }

        $box = $element->renderObject();
        if ($box !== null && $box->tickAnimations($timestampMs)) {
            $more = true;
        }

        return $more;
    }
}
