<?php
declare(strict_types=1);

namespace Drift\Routing;

use Drift\Widget\Animation\AnimationController;
use Drift\Widget\BuildContext;
use Drift\Widget\Column;
use Drift\Widget\Animation\Curve;
use Drift\Widget\ErrorBoundary;
use Drift\Widget\Expanded;
use Drift\Widget\Offstage;
use Drift\Widget\Opacity;
use Drift\Widget\Stack;
use Drift\Widget\State;
use Drift\Widget\Widget;

/**
 * `PageHost` 的 State：页名 + 页面实例缓存（§12.1 第 4/7 条）。
 *
 * 两件事必须由它（而不是控件）持有：
 * ① **页面 Widget 缓存** —— 控件每次重建都可能是新实例描述，缓存放控件上会在
 *    重建时被重新填；放 State 上才跨重建活着。
 * ② **路由表** —— 首次挂载时冻结。表是数据、一次给定；跟着重建换表会让已缓存的
 *    页面与表不同源（旧表造的页留在缓存里，新表却以为自己是权威）。
 *
 * ★ **懒挂载**：未访问的页不构造、不挂载（`$visited` 只登记首次成为当前页的
 *   页名），首帧只付当前页的成本；访问过的页留在槽里 `Offstage` 保活。
 *   与 Flutter `Navigator` / WinUI `NavigationCacheMode` 同向：**保活的是状态，
 *   不是预建**。页槽仍按路由表顺序排，`key('page:' . $name)` 保证插页 / 重排不错位。
 *
 * ★ **页名不是字段状态**：`build()` 里读一次源（`Readable::get()`）就是订阅，
 *   源变 ⇒ 本 State 标脏 ⇒ 重建时重新读。以前这里是 `watch()` + 手工同值门控，
 *   与 `State` 的依赖收集是同一件事的两份实现（2026-11-22 删掉）。
 *
 * ★★ **容器恒为 `Stack`，不是"平时 `Column`、转场期 `Stack`"**：换容器类型会让
 *   整棵子树换 Element，页面的 `State` 全部 dispose —— 保活（本类的核心价值）
 *   当场失效。同形是硬约束，转场只改"哪几页可见、各自多透明"。
 *   `Stack` 单可见子时与 `Column` 等价；`expanded()` 在外层加 `Column + Expanded`
 *   拿紧的主轴约束（`StackFit::Expand` 不行：主轴无界时它自己就退化了）。
 *
 * @internal
 */
final class PageHostState extends State
{
    private ?RouteTable $table = null;

    /** 最近一次 build 用的页名（`page()` 的读法，测试与 devtools 用） */
    private string $page = '';

    /** @var array<string, Widget> 页名 → 页面 Widget。**只造一次** */
    private array $pages = [];

    /** @var array<string, true> 已访问页名集合（首次成为当前页时登记） */
    private array $visited = [];

    /** @var array<string, AnimationController> 页名 → 出场进度（仅转场模式，懒建） */
    private array $fades = [];

    public function initState(): void
    {
        /** @var PageHost $widget */
        $widget = $this->widget();
        $this->table = $widget->routeTable();
    }

    public function page(): string
    {
        return $this->page;
    }

    /** @internal 冒烟夹具读它：已访问（已构造）页面实例数，证明缓存只造一次 */
    public function cachedCount(): int
    {
        return count($this->pages);
    }

    public function build(BuildContext $ctx): Widget
    {
        /** @var PageHost $widget */
        $widget = $this->widget();

        $current = $widget->currentPage();
        if ($current === null) {
            // ★ 读 = 订阅：源（格子 / 派生值）变化会让本 State 重建，重新读一次。
            $value = $widget->source()?->get();
            $current = \is_string($value) ? $value : '';
        }

        if ($current !== $this->page) {
            $this->beginTransition($this->page, $current);
            $this->page = $current;
        }

        $table = $this->table;

        if ($table === null || $current === '') {
            return Offstage::make(new NoPage(), true);
        }

        $names = $table->names();
        $inTable = \in_array($current, $names, true);
        if ($inTable) {
            $this->visited[$current] = true;
        }

        $hosted = [];
        foreach ($names as $name) {
            // ★ 未访问的页不建槽：构造工厂与子树挂载都推迟到首次进入。
            // ★ Key 是刚需：所有 Offstage 同类，无 Key 时 diff 退化为按位置配对，
            //   路由表顺序一变（插页/重排）State 就跟着错位到别的页。
            if (isset($this->visited[$name])) {
                $hosted[] = $this->slot($name, $name === $current);
            }
        }

        // 当前页不在表里 ⇒ 什么都不显示（开放域，§12.1 第 2 条）
        if (!$inTable) {
            $hosted[] = Offstage::make(new NoPage(), true);
        }

        return $this->stack($hosted);
    }

    /**
     * 转场期每帧推进进度。
     *
     * ★ **`markDirty()` 而不是 `setCompose()` 直写盒**：alpha 是 `build()` 里的
     *   **声明值**，不重建就画不出新值（`AnimatedOpacity` 能直写，是因为它自己
     *   的盒就是那个代理盒；这里盒在子页上，本 State 拿不到引用）。
     *   重建面很窄 —— 子页是 `$this->pages` 里的同一批实例，`OffstageElement` 判
     *   "描述没换"就跳过 update，真正换掉的只有 `Stack`/`Offstage`/`Opacity` 三层壳。
     * ★ **收口那帧也要重建**：可见性由 alpha 决定，alpha 落到 0 却不重建，退场页
     *   会永远留在 `Stack` 里参与排版（且 `Stack` 取 max 尺寸会被它撑歪）。
     *   `tick()` 在"终点值已设好"那帧返回 true ⇒ 那次 markDirty 正好覆盖收口。
     */
    public function tickFrame(float $timestampMs): bool
    {
        if ($this->fades === []) {
            return false;
        }

        $busy = false;
        foreach ($this->fades as $fade) {
            if ($fade->tick($timestampMs)) {
                $busy = true;
            }
        }

        if ($busy) {
            $this->markDirty();
        }

        return $busy;
    }

    private function slot(string $name, bool $isCurrent): Widget
    {
        $page = $this->pageFor($name);

        if ($this->transitionMs() > 0.0) {
            // `??` 先收成局部：`$this->fades[$name]?->value()` 对缺失键会先报
            // "Undefined array key" 再给 null，`?->` 挡不住那一句。
            $fade = $this->fades[$name] ?? null;
            $alpha = $fade !== null ? $fade->value() : ($isCurrent ? 1.0 : 0.0);
            // ★ `inert` 而不是 `disabled`：退场页还画着，但它对交互已经不存在 ——
            //   点击要落到新页上（穿透），读屏与 Tab 都不该再看见它。
            $page = Opacity::make($alpha, $page)->inert(!$isCurrent);
            $visible = $isCurrent || $alpha > 0.0;
        } else {
            $visible = $isCurrent;
        }

        return Offstage::make($page, $visible)->key('page:' . $name);
    }

    /** @param list<Widget> $hosted */
    private function stack(array $hosted): Widget
    {
        $stack = Stack::make($hosted);

        // ★ 撑满靠外层 `Expanded`，不靠 `StackFit::Expand`：`Stack` 在无界主轴上
        //   本来就会退化（`hasBoundedHeight()` 假 ⇒ 不 tight），而 `Routing` 不该
        //   为一个枚举依赖 `Layout`。`Column` 只有这一个子 ⇒ flex 拿满整条主轴。
        $widget = $this->widget();
        if ($widget instanceof PageHost && $widget->isExpanded()) {
            return Column::make([Expanded::make($stack)]);
        }

        return $stack;
    }

    private function transitionMs(): float
    {
        $widget = $this->widget();

        return $widget instanceof PageHost ? $widget->transitionMs() : 0.0;
    }

    /**
     * 起一段转场：新页入场、旧页出场。
     *
     * ★ **只动这两页**。被打断时上一轮那个退场页自己会跑完（它的终点本来就是 0，
     *   没人去改它）—— 这正是"每页一个控制器"的好处：打断只是"多起一段"，
     *   不存在"全局进度被谁接管"的仲裁问题，也就不可能漏掉某一页。
     */
    private function beginTransition(string $from, string $to): void
    {
        $duration = $this->transitionMs();

        if ($duration <= 0.0 || $to === '') {
            return;
        }

        // 首帧（`$from` 是空串）不转场：那是"入场效果"，不是换页 —— 首页直接到位。
        // ★ 必须**显式落到 1**，不能只是 `return`：这一页可能上一次是被淡出的
        //   （`a → '' → a` 这种空页名中转），控制器停在 0 ⇒ `slot()` 读到的
        //   alpha 就是 0，当前页画成全透明、整屏空白。
        if ($from === '') {
            $this->fadeFor($to, $duration)->jumpTo(1.0);

            return;
        }

        $this->fadeFor($to, $duration)->forward();

        $leave = $this->fades[$from] ?? null;
        if ($leave === null) {
            // 没有控制器 = 这页此前一直可见（alpha 恒 1）⇒ 起点先补到 1。否则
            // `reverse()` 的 span 是 0，旧页会**直接消失**而不是淡出。
            $leave = $this->fadeFor($from, $duration);
            $leave->jumpTo(1.0);
        }
        $leave->reverse();
    }

    private function fadeFor(string $name, float $durationMs): AnimationController
    {
        $fade = $this->fades[$name] ?? null;
        if ($fade === null) {
            $fade = AnimationController::make($durationMs)->curve(Curve::easeInOutCubic());
            // 起手直接登记宿主（A251）：不绑就是每次转场全树扫一遍发现动画。
            $owner = $this->element();
            if ($owner !== null) {
                $fade->bindOwner($owner);
            }
            $this->fades[$name] = $fade;
        } else {
            // 时长可能被 `transition()` 改过（`duration()` 只影响之后开始的段）
            $fade->duration($durationMs);
        }

        return $fade;
    }

    private function pageFor(string $name): Widget
    {
        if (!isset($this->pages[$name])) {
            /** @var PageHost $widget */
            $widget = $this->widget();
            $page = $this->table?->build($name) ?? new NoPage();
            // 默认给每个路由页面套一层边界（A45）：这里而非 Page::host() 才是
            // 页面生命周期的唯一漏斗 —— 缓存与 Offstage 保活都在这里，包在
            // `Expanded` 内层也才不把 Flex 与 Expanded 之间的约束链切断。
            if ($widget->guardsPages()) {
                $page = ErrorBoundary::make($page);
            }
            $this->pages[$name] = $page;
        }

        return $this->pages[$name];
    }
}
