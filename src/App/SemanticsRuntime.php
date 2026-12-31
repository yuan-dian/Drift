<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Geometry\Axis;
use Drift\Input\CursorShape;
use Drift\Input\InputEvent;
use Drift\Input\PointerEvent;
use Drift\Input\SemanticsExpandEvent;
use Drift\Input\SemanticsInvokeEvent;
use Drift\Input\SemanticsRole;
use Drift\Input\SemanticsScrollEvent;
use Drift\Input\SemanticsSetValueEvent;
use Drift\Input\SemanticsTree;
use Drift\Widget\Element;
use Drift\Widget\Semantics\SemanticsBuilder;
use Drift\Widget\Semantics\SemanticsExpandable;
use Drift\Widget\Semantics\SemanticsValueEditable;

/**
 * 语义树推送与 UIA 动作：一个窗口一份。
 *
 * ★ 与帧只有一个接口 `pump()`；推送节流（结构变 ⇒ full、动画 ⇒ coalesce、超预算 ⇒ 每 4 帧）
 *   的状态全在这里，壳不再持 6 个 `semantics*` 字段。
 * ★ 动作复用输入链：激活在节点中心合成完整指针手势，与鼠标点击走同一条命中/激活路径。
 *
 * @internal 由 `AppShell` 持有
 */
final class SemanticsRuntime
{
    /** 动画期合并推送的帧数上限：攒满必须推一次，否则读屏停在旧树上 */
    private const int COALESCE_MAX = 4;

    private ?\Closure $sink = null;

    private ?\Closure $announceSink = null;

    private string $mode = 'off';

    /** 超预算时还剩几帧才推（0 = 不节流） */
    private int $frameSkip = 0;

    private ?Element $focused = null;

    private int $coalesced = 0;

    private int $lastStructureVersion = -1;

    /** 上次推送时的内容版本（文本 / disabled / 标签变了，几何可能没变） */
    private int $lastContentVersion = -1;

    /** 上次推送时的布局计数：几何只可能在真重排后变（`RenderBox::layout()` 的 `bumpLayout()` 是唯一入口） */
    private int $lastLayoutCount = -1;

    public function __construct(private readonly SemanticsHost $host)
    {
    }

    /** 注入消费者（组合根接到 `WindowHost::pushSemantics()`）。不注入 ⇒ 不建语义树。 */
    public function setSink(callable $sink): void
    {
        $this->sink = \Closure::fromCallable($sink);
    }

    /** 注入读屏播报消费者（组合根接到 `WindowHost::announce()`）。不注入 ⇒ 不播报。 */
    public function setAnnounceSink(callable $sink): void
    {
        $this->announceSink = \Closure::fromCallable($sink);
    }

    /**
     * 读屏实时播报（live region）：把一句短消息交给平台无障碍桥，读屏按礼貌级别念出。
     *
     * ★ 不是系统通知（那条走 `Notifier`）：不弹气泡、不进通知中心，只给读屏听。
     * ★ 与语义树同一个开关（`Window::onSemantics()`）：没接语义树的应用不会凭空播报。
     * ★ `$assertive = true` 打断当前朗读；默认 `false` 排队。空消息 / 未接消费者 ⇒ false。
     */
    public function announce(string $message, bool $assertive = false): bool
    {
        if (\trim($message) === '' || $this->announceSink === null) {
            return false;
        }

        ($this->announceSink)($message, $assertive);

        return true;
    }

    /** @internal 夹具 / devtools：上次推送用的是哪一档（`full` / `coalesce` / `none`） */
    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * 现建一棵语义树给 dev 内省：与 UIA 推送同一个 `build()` 口径，
     * 但不挂 sink、不进每帧。
     */
    public function tree(): SemanticsTree
    {
        return $this->build($this->host->focus()?->focused());
    }

    /**
     * 未命名交互控件审计：返回 `list<array{id:int, role:string, name:string, type:string, element:int}>`。
     *
     * ★ 已发布交互角色节点缺名（含空串）：`id` 为语义节点 id，`type` 为控件短类名；禁用控件
     *   仍会进 UIA 树、读屏仍会念，所以照报（`element` 恒 0）。
     * ★ 可聚焦却未声明语义：`role` / `name` 为空、`id` 为 0、`type` 为控件短类名、`element` 为
     *   `spl_object_id`（区分同类的多个控件）；禁用与 `inert()` 子树不报（Tab 不到、读屏不念）。
     *
     * @return list<array{id:int, role:string, name:string, type:string, element:int}>
     */
    public function audit(): array
    {
        $out = [];
        $tree = $this->build($this->host->focus()?->focused());
        foreach ($tree->nodes as $node) {
            $role = SemanticsRole::tryFrom($node->role);
            if ($role !== null && $role->isInteractive() && $node->name === '') {
                $out[] = ['id' => $node->id, 'role' => $node->role, 'name' => '', 'type' => $node->type, 'element' => 0];
            }
        }

        $focusable = $this->host->focus()?->focusableIds() ?? [];
        if ($focusable !== []) {
            foreach ($this->host->treeRoots() as $root) {
                $this->collectUnpublished($root, $focusable, false, $out);
            }
        }

        return $out;
    }

    /**
     * @param array<int, int> $focusable `spl_object_id` ⇒ 1
     * @param list<array{id:int, role:string, name:string, type:string, element:int}> $out
     */
    private function collectUnpublished(Element $el, array $focusable, bool $disabled, array &$out): void
    {
        $widget = $el->widget();
        if ($widget->mods()->inert()) {
            return;
        }

        $off = $disabled || $widget->mods()->disabled();
        if (!$off && isset($focusable[\spl_object_id($el)]) && $widget->semanticsSpec() === null) {
            $class = \get_class($widget);
            $pos = \strrpos($class, '\\');
            $out[] = [
                'id' => 0,
                'role' => '',
                'name' => '',
                'type' => $pos === false ? $class : \substr($class, $pos + 1),
                'element' => \spl_object_id($el),
            ];
        }

        $count = $el->childCount();
        for ($i = 0; $i < $count; $i++) {
            $child = $el->childAt($i);
            if ($child !== null) {
                $this->collectUnpublished($child, $focusable, $off, $out);
            }
        }
    }

    /**
     * 推进本帧推送。结构 / 焦点变了立即 full —— 增量表达不了"多了一个节点"，
     * 攒着推会让读屏的树与真实树错位；超预算只约束常态帧。
     */
    public function pump(): void
    {
        $sink = $this->sink;
        if ($sink === null) {
            return;
        }

        $pipeline = $this->host->pipeline();
        $focused = $this->host->focus()?->focused();
        $structure = $pipeline->structureVersion();
        $content = $pipeline->contentVersion();
        $layout = $pipeline->layoutCount();

        $structural = $structure !== $this->lastStructureVersion || $focused !== $this->focused;

        // 四个事实合起来才完整：结构（增删 / 换序）、内容（文本 / disabled / 标签）、
        // 几何（真重排过）、焦点。少一个都会静默漏推。
        $dirty = $structural
            || $content !== $this->lastContentVersion
            || $layout !== $this->lastLayoutCount;

        if ($structural) {
            $this->commit($structure, $content, $layout, $focused);
            $this->coalesced = 0;
            $this->frameSkip = $this->host->isOverBudget() ? 3 : 0;
            $this->push($sink, $focused, 'full');

            return;
        }

        // 什么都没变：不建树、不推送。动画期仍走 coalesce —— 它可能在无版本变化时改语义值。
        if (!$dirty && !$this->host->isAnimating()) {
            $this->mode = 'none';

            return;
        }

        if ($this->host->isAnimating()) {
            $this->mode = 'coalesce';
            if (++$this->coalesced < self::COALESCE_MAX) {
                return;
            }
        }

        if ($this->host->isOverBudget() && $this->frameSkip > 0) {
            --$this->frameSkip;

            return;
        }

        $this->commit($structure, $content, $layout, $focused);
        $this->frameSkip = $this->host->isOverBudget() ? 3 : 0;
        $this->coalesced = 0;
        $this->push($sink, $focused, $this->host->isAnimating() ? 'coalesce' : 'full');
    }

    /** 记下这次推送对应的四个事实；下次 `pump()` 拿它们判「有没有变」。 */
    private function commit(int $structure, int $content, int $layout, ?Element $focused): void
    {
        $this->lastStructureVersion = $structure;
        $this->lastContentVersion = $content;
        $this->lastLayoutCount = $layout;
        $this->focused = $focused;
    }

    /**
     * UIA 四个半边 → 语义树操作。新增形态只改这里。
     *
     * @return bool 是否已消费
     */
    public function dispatchEvent(InputEvent $event): bool
    {
        if ($event instanceof SemanticsInvokeEvent) {
            $this->invoke($event->id);

            return true;
        }

        if ($event instanceof SemanticsSetValueEvent) {
            $this->setValue($event->id, $event->value);

            return true;
        }

        if ($event instanceof SemanticsExpandEvent) {
            $this->setExpanded($event->id, $event->expand);

            return true;
        }

        if ($event instanceof SemanticsScrollEvent) {
            $this->setScroll($event->id, $event->horizontalPercent, $event->verticalPercent);

            return true;
        }

        return false;
    }

    /**
     * 按索引激活一次：在节点中心合成**完整**指针手势（先 move 再 down/up）。
     * 真实的鼠标点击永远先有 move，凭空 down 在真机上不激活。
     */
    public function invoke(int $id): bool
    {
        $target = $this->target($id);
        if ($target === null) {
            return false;
        }

        $this->host->dispatchInput(PointerEvent::move($target['x'], $target['y']));
        $this->host->dispatchInput(PointerEvent::down($target['x'], $target['y']));
        $this->host->dispatchInput(PointerEvent::up($target['x'], $target['y']));

        return true;
    }

    /** 写入一个值（`SetValue` 不是"点一下"）：命中后沿父链找 `SemanticsValueEditable`。 */
    public function setValue(int $id, string $value): bool
    {
        $target = $this->target($id);
        if ($target === null) {
            return false;
        }

        for ($e = $target['element']; $e !== null; $e = $e->parent()) {
            $widget = $e->widget();
            if ($widget instanceof SemanticsValueEditable) {
                return $widget->setSemanticsValue($value);
            }
        }

        return false;
    }

    /** 滚动到百分比（`IScrollProvider`）：两轴各滚各的，`-1` = 该轴不动；一根都没滚 ⇒ 拒绝。 */
    public function setScroll(int $id, float $horizontalPercent, float $verticalPercent): bool
    {
        $target = $this->target($id);
        if ($target === null) {
            return false;
        }

        for ($e = $target['element']; $e !== null; $e = $e->parent()) {
            $metrics = $e->semanticsScrollMetrics();
            if ($metrics === null) {
                continue;
            }

            $moved = false;
            foreach ($metrics->scrollAxes() as $axis) {
                $pct = $axis === Axis::Horizontal ? $horizontalPercent : $verticalPercent;
                $max = $metrics->maxOffsetOn($axis) ?? 0.0;
                if ($pct < 0.0 || $max <= 0.0) {
                    continue;
                }

                $metrics->scrollToOn($axis, $max * min(100.0, $pct) / 100.0);
                $moved = true;
            }

            return $moved;
        }

        return false;
    }

    /**
     * 展开 / 折叠（`IExpandCollapseProvider`）。
     *
     * ★ 两条路，按控件有没有自己的展开模型分：
     *   `SemanticsExpandable`（树行）⇒ 交给它，不合成 tap —— 行的 tap 是"选中"；
     *   没有（组合框 / 菜单）⇒ **展开就是激活**：面板的开合只有点击这一个入口。
     *   少了后一条，节点声明了 `expandState` 就会挂上 Pattern，读屏调 `Expand()`
     *   却永远失败（"读得出、点不动"）。
     */
    public function setExpanded(int $id, bool $expand): bool
    {
        $target = $this->target($id);
        if ($target === null || $target['node']->expandState === 0) {
            return false;
        }

        for ($e = $target['element']; $e !== null; $e = $e->parent()) {
            $widget = $e->widget();
            if ($widget instanceof SemanticsExpandable) {
                return $widget->setSemanticsExpanded($target['node']->key, $expand);
            }
        }

        // 已经在该状态 ⇒ 幂等返回；再点一次会把面板关掉。
        if (($target['node']->expandState === 2) === $expand) {
            return true;
        }

        return $this->invoke($id);
    }

    /** @param \Closure(array<int, array<string, mixed>>): void $sink */
    private function push(\Closure $sink, ?Element $focused, string $mode): void
    {
        $this->mode = $mode;
        ($sink)($this->build($focused)->toArrays()['nodes']);
    }

    /**
     * 唯一的建树口径 —— 推送、内省、动作解析三处共用。
     *
     * ★ 别在外面各写一份 `SemanticsBuilder::build(...)`：口径一旦分叉（某处少传一个
     *   参数、或某处换了根），下标就静默错位，而错位的表现是"点到了相邻控件"。
     * ★ `$focused` 由调用方给而不是这里现读：`pump()` 用它做变更判据，判据和真正
     *   推出去的那棵树必须来自**同一次读**，否则"焦点变了"会判成永远变。
     */
    private function build(?Element $focused): SemanticsTree
    {
        // 可聚焦是框架事实（`FocusManager` 的两张表），控件自己声明会与 skipFocus / disabled 打架
        return SemanticsBuilder::build(
            $this->host->treeRoots(),
            $focused,
            $this->host->focus()?->focusableIds(),
        );
    }

    /**
     * id → 命中的 Element + 节点中心。三个动作共用：零面积拒绝、反查同一件事。
     *
     * ★ 用 **id** 而不是下标：下标会随增删漂移，而平台手里的 provider 可能比推送
     *   快照活得久（读屏缓存了元素、结构变过之后再 `Invoke`）。按 id 找要么找到
     *   原来那个控件（可能已经在别的下标上），要么找不到 ⇒ 拒绝 —— 不会打到邻居。
     * ★ 反查按 id 走 Element 树，**不按坐标命中**：命中只看主树，浮层里的节点会
     *   解析成它下面那个控件 —— 菜单项上 `SetValue` 就改到别人的控件上了。
     *
     * @return array{element: Element, x: float, y: float, node: \Drift\Input\SemanticsNode}|null
     */
    private function target(int $id): ?array
    {
        // 焦点两参数只写节点的 `focused` / `focusable` 字段，不增删节点、不改前序
        // （`SemanticsBuilder::descend()` 的 `add()` 只看 `semanticsSpec()`）⇒ 传 null 不影响查找。
        $roots = $this->host->treeRoots();
        $tree = $this->build(null);
        $at = $tree->findById($id);
        if ($at < 0) {
            return null;
        }

        $node = $tree->node($at);
        if ($node->w <= 0 || $node->h <= 0) {
            return null;
        }

        $element = SemanticsBuilder::elementById($roots, $id);
        if ($element === null) {
            return null;
        }

        // 中心点给 `invoke()` 合成点击用（真实鼠标点击永远先有 move）；`element` 是
        // 三个写入类动作的目标，与中心点无关 —— 它按 id 反查，不靠命中。
        return [
            'element' => $element,
            'x' => $node->x + $node->w / 2.0,
            'y' => $node->y + $node->h / 2.0,
            'node' => $node,
        ];
    }
}
