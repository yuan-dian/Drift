<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Debug\Trace;

use Drift\Core\Pipeline;

use Drift\Errors;
use Drift\Layout\RenderBox;
use Drift\Rendering\AnimationHost;
use Drift\Widget\Interaction\FocusHost;

/**
 * 三树中间一棵：身份 + State 宿主 + 调和。持有 State；(type,key) diff 决定复用
 * 还是重建；帧末脏重建。不画、不算几何（那是 RenderObject 的事）。
 * 身份由位置 + Key 决定，不由实例：children([$t,$t]) 是两个 Element；想让位置
 * 变了身份仍不变，必须给不同 Key。
 *
 * @api
 */
abstract class Element implements AnimationHost
{
    /** 本节点所属管线；根在 attach 时绑，子节点 mount 时继承 */
    private ?Pipeline $pipelineRef = null;

    /**
     * 收敛循环的最大轮数：防御上限，正常 ≤ 2。
     */
    private const int SETTLE_ROUNDS = 16;

    protected ?Element $parent = null;
    protected BuildContext $context;
    protected Widget $widget;

    /** @var list<Element> */
    protected array $children = [];

    // AOT：父类方法在子类实例上访问这两个属性，父类 private 不进子类属性表
    // ⇒ 子类实例访问会报 Undefined property 并终止请求；放宽成 protected 解决。
    protected bool $mounted = false;

    /** 在有效可见树里：mount/unmount 与 Offstage 摘挂是仅有的三个写者 */
    private bool $active = false;

    /** @internal 本节点的渲染盒；结构节点为 null */
    protected ?RenderBox $box = null;

    /** 本节点是否在动效活跃表里（语义："表里现在有没有我"，由收/出表两处写）。 */
    protected bool $animationActive = false;

    /**
     * 本子树里有没有脏节点（build 侧）。
     *
     * `State::markDirty()` 沿父链置位，`settlePass()` 消费后清除：帧末重建因此只走
     * 脏路径，干净兄弟整棵跳过。漏置位 = 该子树永不被重建（静默不更新）。
     */
    private bool $dirtySubtree = false;

    /** @internal 根节点在 attach 时绑；子节点在 mount 时继承 */
    public function bindPipeline(Pipeline $pipeline): void
    {
        $this->pipelineRef = $pipeline;
    }

    /** @internal `State` 取所属管线（`pipeline()` 是 protected，跨类不可见） */
    public function pipelineOf(): Pipeline
    {
        return $this->pipeline();
    }

    /**
     * 本节点所属的管线：自己的引用优先，其次沿父链，最后才落到游离管线。
     *
     * ★ 不读 `Pipeline::current()`（执行作用域）：多窗口交错时那可能是另一个
     *   窗口的管线，未绑定节点会静默把账记到别人身上。游离树落 `detached()`。
     */
    protected function pipeline(): Pipeline
    {
        return $this->pipelineRef ?? $this->parent?->pipeline() ?? Pipeline::detached();
    }

    /**
     * 调试录制用的稳定节点号（`0` = 还没分配）。
     *
     * 元素生命周期内不变，跨帧 diff 与 `why()` 寻址都用它；`key` 属于调和身份，
     * 位置一变就不稳，不能拿来当调试引用。
     *
     * 号由**录制器**发（{@see \Drift\Core\TraceSink} 的发号实现），不在这里分配：
     * 编号必须"每个会话从 1 开始、按首次出现顺序递增"，否则 `Digest` 的
     * "两次重放逐值相同" 判据永远红（它拿 id 序列当同一批控件的证据）。
     *
     * 与 {@see $debugSession} 一起读：号只在**发它的那个会话**里有效。
     */
    public int $debugId = 0;

    /**
     * 发 `$debugId` 的那个录制会话的代号（`0` = 还没发过）。
     *
     * ★ 没有这个字段就只能靠 `$debugId === 0` 判"要不要分配"，而会话重开时
     *   元素还带着上一个会话的号、新会话的登记表却是空的 —— 于是
     *   ① 直接读 `$nodes[旧号]` 得到 `Undefined array key`，该节点从此没有父也
     *      没有类型（`pathOf()` 空串、`cascade` 把它画成根，全都看起来正常）；
     *   ② 就算改成"表里没有就重新分配"，新会话可能已经把同一个号发给了另一个
     *      元素，两个元素共用一个地址，证据直接串味。
     *
     * 判"号是不是本会话发的"，这两个洞一起堵住。
     *
     * @internal
     */
    public int $debugSession = 0;

    /**
     * 语义节点 id（`0` = 还没分配）。
     *
     * ★ 与 {@see $debugId} 同一类东西，用途却相反：那个只在一个录制会话里有效、
     *   每会话从 1 重发（重放判据要它确定）；这个是**给平台的动作地址**，必须
     *   全局单调、永不复用 —— 复用会让读屏攥着的旧 id 命中新控件。
     * ★ 号由 {@see SemanticsBuilder} 发，且只在控件声明了语义时才发：不接语义的
     *   应用一个号都不该发出去。
     *
     * @internal
     */
    public int $semanticsId = 0;

    public function __construct(Widget $widget)
    {
        $this->widget = $widget->copyForElement();
    }

    public function widget(): Widget
    {
        return $this->widget;
    }

    public function parent(): ?Element
    {
        return $this->parent;
    }

    public function context(): BuildContext
    {
        return $this->context;
    }

    /**
     * 把焦点交给 `$target` —— 是"交给目标"，不是"给自己拿焦点"（`FocusManager`
     * 那边叫"请求"：目标不可聚焦 / 未挂载时静默不动）。
     *
     * 没有宿主（纯单测直接 `mount()`、帧外落在默认管线）⇒ 同样静默，不崩。
     */
    public function requestFocus(Element $target): void
    {
        $host = $this->pipeline()->focusHost();

        if ($host instanceof FocusHost) {
            $host->requestFocus($target);
        }
    }

    /**
     * 本节点所在树的根（沿父链到顶；自己就是根 ⇒ 自己）。
     * @internal 框架内部查找
     */
    public function root(): Element
    {
        $node = $this;

        while (true) {
            $up = $node->parent();
            if ($up === null) {
                return $node;
            }

            $node = $up;
        }
    }

    public function isMounted(): bool
    {
        return $this->mounted;
    }

    /**
     * 本节点是否**有效在树里**：自己与每个祖先都处于活跃生命周期。
     *
     * 活跃性由 mount / unmount / Offstage 三个转换点写，不逐层查父的 children：
     * 宽列表里每次 O(兄弟数)，且 mount 期间自己尚未入列，子控件 onActivate 会静默不跑。
     *
     * @internal
     */
    public function isActive(): bool
    {
        if (!$this->mounted || !$this->active) {
            return false;
        }

        for ($node = $this->parent; $node !== null; $node = $node->parent) {
            if (!$node->mounted || !$node->active) {
                return false;
            }
        }

        return true;
    }

    /** 整棵子树进/出可见树；不卸载，State 与盒都留着（Offstage 切页靠它） */
    public function setSubtreeActive(bool $active): void
    {
        $this->active = $active;
        foreach ($this->children as $child) {
            $child->setSubtreeActive($active);
        }
    }

    /** @internal 本节点在不在动效活跃表里（见 $animationActive）；Application 收/出表时读 */
    public function isAnimationActive(): bool
    {
        return $this->animationActive;
    }

    /** @internal 记/清"在活跃表里"；只有 AppShell::collectActiveAnimations() 与 updateActiveAnimations() 写 */
    public function markAnimationActive(bool $active): void
    {
        $this->animationActive = $active;
    }

    /**
     * 挂载到父链下，并建整棵子树。
     */
    public function mount(?Element $parent, BuildContext $context, bool $activate = true): void
    {
        $this->parent = $parent;
        if ($this->pipelineRef === null && $parent !== null) {
            $this->pipelineRef = $parent->pipeline();
        }
        $this->context = $context;
        $this->widget->seal(); // Seal-on-Mount
        $this->mounted = true;
        $this->active = $activate;
        $this->pipeline()->bumpStructure(); // 结构变了
        $this->markDirtyUp(); // 新子树要进 settle（adoptBoxes 靠它）
        $this->onMount($activate);
        $this->syncBox();
        // 首建不记重建因果（它不是"重建"，Recorder 的 rebuild 列表只收已建节点的再建）
        $this->rebuild();
    }

    /**
     * @internal 子类钩子：已封存、首次 build 之前触发。
     * StatefulElement 用它跑 State::initState()：订阅须在第一次 build() 前到位，
     * 否则首帧读不到已选中的值。
     */
    protected function onMount(bool $activate): void
    {
    }

    /** 本节点的渲染盒；结构节点可能没有 ⇒ null */
    public function renderObject(): ?RenderBox
    {
        return $this->box;
    }

    /**
     * 造 / 换渲染盒 —— 全仓唯一的盒生命周期入口（普通盒与 State 直产盒共用）。
     *
     * 复用 / 换新由 `reuseBox()` 与 `createBox()` 决定；换新时在这里一次做全：
     * bumpLayoutEpoch、旧盒 noteReplaced、绑定管线与宿主、状态移交、上传脏布局。
     * 任何路径都不得绕过（绕过 = 布局 / 绘制静默停在旧值）。
     *
     * @internal
     */
    protected function syncBox(): void
    {
        // ① 先问：能不能复用既有盒？
        //    能 ⇒ 盒不换、layoutEpoch 不动（几何不作废）、运行时态不丢、祖先不必重排。
        $reused = $this->reuseBox();

        if (!$reused) {
            // 全仓唯一的盒创建点：bumpLayoutEpoch 记"新盒 ⇒ 必须重排"。
            $pipeline = $this->pipeline();
            $pipeline->bumpLayoutEpoch();

            $previous = $this->box;
            // 旧盒即将被替换：旧区域要重绘、外层边界失效（新盒 layout 前没有几何）。
            if ($previous !== null) {
                $previous->noteReplaced();
            }
            $this->box = $this->createBox();
            $this->box?->bindPipeline($pipeline);

            // 悬停 / 按下态住在盒上 ⇒ 换盒时须交回，否则 setState() 会清零。
            // 只移交描述之外的部分（RenderRuntime），只认同类型；用 get_class() 而非
            // $previous::class（AOT 启动即崩）。
            if ($previous !== null && $this->box !== null
                && \get_class($previous) === \get_class($this->box)) {
                $this->box->inheritRuntimeState($previous);
            }

            // 宿主回指：悬停 / 按下 / 隐式动画起飞时直接把本节点入活跃表（省全树扫描）
            if ($this->box !== null) {
                $this->box->bindElement($this);
            }

            // 新盒 `size` 为 null ⇒ **立刻**把最近祖先盒标脏（上传到重排边界）。
            // 不能留到 `settlePass()` 的后序：
            // `pump()` 这类"rebuild + layout"直推路径不经过 settle，根盒命中缓存就会
            // 把整棵新子树跳过去（新盒从不 `performLayout()`，子层留着上一轮的偏移）。
            //
            // 此刻本盒 `parent` 还是 null（要等父 `adoptBoxes()`）⇒ 标的是**祖先**的盒，
            // 它们早就挂接好了。
            // 没有可上传的祖先盒（根 / 首次建盒）⇒ 内部已 `noteFullLayout()`（A54）。
            $this->markLayoutDirtyUp();
        }

        // 光标形状是 Widget 的声明，集中落一份到盒上，避免各 createRenderObject 漏抄只用默认光标。
        $this->box?->setCursor($this->widget->cursorShape());

        // 修饰同形：一个引用递给盒，不逐项传递。
        if ($this->box !== null) {
            $mods = $this->widget->mods();
            // 方向化修饰（start/end）用当前子树方向解析成物理值再递给盒
            $mods = $mods->resolveDirection($this->context->textDirection());

            // 主题基线 + 用户声明在这里合成一次，落进 `$mods` 的是**已解析值**。
            // 自绘 chrome 的控件反过来：它们在 `createRenderObject()` 里自己解析并画，
            // 盒上连**声明**都不要留 —— 留着就会被 `paintBehind()` 再画一遍（描边不幂等）。
            if ($this->widget instanceof RenderBoxWidget) {
                if ($this->widget->paintsBoxChrome()) {
                    $mods = $mods->withoutBoxSpec();
                } else {
                    $style = $this->widget->resolveBoxStyle($this->context);
                    if ($style !== null) {
                        $mods = $mods->withBoxStyle($style);
                    }
                }
            }

            // 控件自己画禁用外观 ⇒ 别让框架再乘一层 alpha
            if ($this->widget instanceof RenderBoxWidget && $this->widget->paintsDisabledLook()) {
                $mods = $mods->withoutDim();
            }

            $this->box->setMods($mods);

            return;
        }

        // 修饰无处可去 ⇒ 响亮失败，不静默丢掉：不产盒的控件套修饰完全不生效
        // （尺寸一点没变）。修法：用 Padding 包装节点，或改用控件自己的样式参数。
        if (!$this->widget->mods()->isDefault()) {
            Errors::report(sprintf(
                '%s 声明了修饰（padding / 尺寸 / 背景…），但它自己不产渲染盒 ⇒ 这些修饰不会生效。'
                    . "\n" . '修法：① 用 `Padding::make($x)->all(8)` 这样的包装节点；'
                    . '② 或改用该控件自己的样式参数（如 `TextField` 的 `label`）。',
                \get_class($this->widget)
            ));
        }
    }

    /**
     * 造一个新盒（`null` = 本节点不产盒）。`StatefulElement` 覆写：先问 State 直产盒。
     *
     * @internal 盒生命周期扩展点（只给 Element 子类）
     */
    protected function createBox(): ?RenderBox
    {
        return $this->widget instanceof RenderBoxWidget
            ? $this->widget->createRenderObject($this->context)
            : null;
    }

    /**
     * 既有盒能否原样复用（true = 不换盒）。`StatefulElement` 覆写：先问 State 等价判定。
     *
     * @internal 盒生命周期扩展点（只给 Element 子类）
     */
    protected function reuseBox(): bool
    {
        $box = $this->box;

        return $box !== null
            && $this->widget instanceof RenderBoxWidget
            && $this->widget->updateRenderObject($box, $this->context);
    }

    /**
     * 本节点对父可见的盒：自己有就用；没有往下找第一个有盒的后代。
     * StatelessWidget 常 wrap 渲染子树，自己没盒但底下有盒，中间层应透明；
     * 少了这步，包几层的子树收不到子盒，画面整块消失（不报错）。
     *
     * @internal 父管挂接时用它，不要用 renderObject()
     */
    public function effectiveBox(): ?RenderBox
    {
        if ($this->box !== null) {
            return $this->box;
        }

        foreach ($this->children as $child) {
            $found = $child->effectiveBox();
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * 活树的「渲染盒 ⇒ 最近 Element」映射，父先子后（子覆盖父）。
     *
     * ★ 焦点反查与调试点选共用这**一份**：早先焦点链自己收一遍，调试若再写
     *   一遍就会长出两份口径（一个用 `renderObject()`、一个用 `effectiveBox()`），
     *   包装层的归属悄悄分叉而两边都"能跑"。
     *
     * 用 `effectiveBox()` 而不是 `renderObject()`：StatelessWidget 常没有自己的盒，
     * 拿 `renderObject()` 会让这层包装节点永远反查不到；而父先子后的覆盖顺序保证
     * 同一个盒有多个 Element 认领时取最深的那个。
     *
     * @param list<Element> $roots 主树在前，浮层在后
     * @return array<int, Element> `spl_object_id(RenderBox)` => Element
     * @internal 焦点 / 调试查询用，不参与布局
     */
    public static function boxOwners(array $roots): array
    {
        $owners = [];
        $collect = static function (Element $element) use (&$collect, &$owners): void {
            $box = $element->effectiveBox();
            if ($box !== null) {
                $owners[\spl_object_id($box)] = $element;
            }
            $element->visitChildren($collect);
        };
        foreach ($roots as $root) {
            if ($root instanceof Element) {
                $collect($root);
            }
        }

        return $owners;
    }

    /**
     * 滚动容器指标（`IScrollProvider` 的数据面）：默认无，`StatefulElement` 在
     * `state` 实现 `ScrollMetrics` 时给。语义构建期现读，天然实时、无缓存陈旧。
     *
     * @internal `SemanticsBuilder` 用
     */
    public function semanticsScrollMetrics(): ?ScrollMetrics
    {
        return null;
    }

    /**
     * 让自己在下次 settle 重建。
     * 只有 StatefulElement 有状态可重读；无态节点调它什么都不发生。
     * 消费方 OverlayLayout::syncPanelSignatures()（跨树：浮层是第二棵根渲染树，主树 setState 到不了）。
     *
     * @internal 框架内部用，控件不要调
     */
    public function markNeedsBuild(): void
    {
        if ($this instanceof StatefulElement) {
            $this->state()?->markDirty();
        }
    }

    /**
     * 子树里第一个匹配的元素（先序，**含自己**；找不到 ⇒ null）。
     * 与 `findBox()` 同形：`requestFocus()` 要"先找到目标"才能把焦点交出去。
     *
     * @param callable(Element):bool $match
     * @internal 框架内部查找
     */
    public function findElement(callable $match): ?Element
    {
        if ($match($this)) {
            return $this;
        }

        foreach ($this->children as $child) {
            $found = $child->findElement($match);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * 子树里第一个类型匹配的渲染盒（找不到 ⇒ null）。
     * 与 effectiveBox() 区别：那个是父挂接子盒用的第一个盒（可能是包装层）；
     * 这里要指定控件的盒，须穿过包装层。IME 光标矩形必须用 RenderTextField 本身。
     *
     * @param callable(RenderBox):bool $match
     * @internal 框架内部查找
     */
    public function findBox(callable $match): ?RenderBox
    {
        if ($this->box !== null && $match($this->box)) {
            return $this->box;
        }

        foreach ($this->children as $child) {
            $found = $child->findBox($match);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * findBox() 的类型化特化：子树里第一个指定类的盒（找不到 ⇒ null）。
     * 查询知识（"是不是某类盒"）只写一份，避免各调用方判据写反、漏 null。
     * 返回 ?RenderBox：调用方用 @var 声明具体类型。
     *
     * @param class-string<RenderBox> $boxClass
     * @internal 同 findBox()
     */
    public function findBoxOf(string $boxClass): ?RenderBox
    {
        return $this->findBox(static fn(RenderBox $b): bool => $b instanceof $boxClass);
    }

    /**
     * effectiveBox() 的类型化特化：自己的有效盒是指定类时才返回。
     * 给"控件认自己的盒"用（ScrollViewState / LazyListState 的 ensureVisible()
     * 与视口估计）：首帧前 / 盒被换掉 ⇒ null。语义同 effectiveBox()，会下沉到
     * 后代第一个盒，但这三处 element 恒有自己的渲染盒，实际等价。
     *
     * @param class-string<RenderBox> $boxClass
     * @internal 同 findBox()
     */
    public function effectiveBoxOf(string $boxClass): ?RenderBox
    {
        $box = $this->effectiveBox();

        return $box instanceof $boxClass ? $box : null;
    }

    /**
     * `findElement()` 的类型化特化：子树里第一个承载指定 `State` 类的节点。
     * 给"包了一层、要够到被包控件的 State"用（`ComboBox` 把面板行上的按键转发给
     * 自己那棵树里的 `TextFieldState`）。不缓存：子树可能刚被替换。
     *
     * @param class-string<State> $stateClass
     * @internal 框架内部查找
     */
    public function findStateOf(string $stateClass): ?State
    {
        $hit = $this->findElement(
            static fn(Element $e): bool => $e instanceof StatefulElement && $e->state() instanceof $stateClass
        );

        return $hit instanceof StatefulElement ? $hit->state() : null;
    }

    /**
     * 子树建完后把子节点的盒收进自己的盒（父管挂接，子不自定位）。
     * 基类空操作：叶子没有子盒要收，容器覆写它。
     *
     * @internal
     */
    protected function adoptBoxes(): void
    {
    }

    /**
     * 换新描述。Widget 不可变 ⇒ 参数只会整体换新，不存在字段级半同步。
     */
    public function update(Widget $newWidget): void
    {
        $newWidget = $newWidget->copyForElement();
        $this->widget = $newWidget;
        $this->widget->seal();
        $this->markDirtyUp(); // 本节点要进 settle：StatefulElement 的 adoptBoxes 只在那里跑
        $this->pipeline()->bumpContent(); // ★ 声明可能变了（`focusOrder` / `disabled` / 标签）
        $this->syncBox(); // 新描述到了 ⇒ 盒按配置判等决定复用还是换新
        $this->didUpdateWidget($newWidget);
        // ★ 调和更新**也是一次重建**：父节点产出新描述 ⇒ 本节点重新 `build()`。
        //   这条路不经 `settlePass()`，所以记录点必须在这里也挂一次；漏了它，
        //   "哪些节点重建了"就只剩"自己 setState 的"，父带子的传播全部不可见。
        Trace::rebuild($this);
        $this->rebuild();
    }

    /**
     * @internal 子类钩子：新描述已到位、重建之前触发。
     * StatefulElement 用它把新 Widget 递给活着的 State —— 跟手输入不丢、展开状态
     * 还在是结构保证，不是文档承诺。
     */
    protected function didUpdateWidget(Widget $newWidget): void
    {
    }

    /** 本节点算出的、要递给子层的渲染环境 */
    private function childContext(): BuildContext
    {
        return $this->widget->childContext($this->context);
    }

    /**
     * 换一份渲染环境（主题切换的唯一入口）。
     *
     * ① 无状态/容器节点立即重建：按主题取值的控件渲染盒在 createRenderObject(ctx)
     *   里算，不重算等于换表不换色。
     * ② 有状态节点只标脏，等帧末 flush：紧跟着读 $state 旧值是"推迟"不是"丢"。
     *
     * 递归只走一遍（无状态节点 rebuild()→updateChildren() 给每子层 applyContext()）。
     *
     * 顺序要紧：先 syncBox() 再 rebuild()，否则子盒挂进旧盒、新盒换掉旧盒 ⇒
     *   新盒是空的（容器子树静默消失，直到下次 settle 才补回）。
     *
     * @internal 由父 Element 调
     */
    public function applyContext(BuildContext $context): void
    {
        if ($this->context === $context) {
            return; // 同一份 ⇒ 幂等（父层重复下发不会引发二次重建）
        }

        $this->context = $context;

        // 先按新 ctx 造新盒（可能为 null：纯结构节点不产盒）
        $this->syncBox();

        if ($this instanceof StatefulElement) {
            $this->state()?->markDirty(); // 帧末 settlePass() 里补记因果
        } else {
            Trace::rebuild($this); // 主题切换对无状态节点也是一次真重建
            $this->rebuild(); // 内部 adoptBoxes() 挂的是上面刚造的**新盒**
        }
    }

    abstract public function rebuild(): void;

    /**
     * 帧末统一重建：走全树，只重建标脏的节点。
     *
     * 子层重建可能换了盒 ⇒ 本节点必须重新挂接（adoptBoxes()）。漏掉静默：脏的
     *   StatefulElement 造出新盒，但祖先容器仍握旧盒 ⇒ 画面不变也不报错；挂接后序，父层才拿到新盒。
     *
     * 多轮收敛：脏在"后代→祖先"方向传播时单遍收不住 ⇒ 循环到 pendingDirty()===0
     *   或 16 轮上限。settle() 是 final：仅 ErrorBoundaryElement 覆写整遍会让第 2 遍异常
     *   绕过边界 ⇒ 错误边界退化且不报错；拆 settlePass() 后语法不可达。
     *
     * @return bool 本次 settle 是否重建过任何节点
     * @internal 由 Drift\App\Frame 调
     */
    final public function settle(): bool
    {
        $before = $this->pipeline()->rebuiltCount();

        // 第一遍无条件跑，不能因 pendingDirty()===0 整遍跳过：这一遍还做
        // adoptBoxes()（挂载路径不调它），首帧盒挂接全靠 settle 这一遍。
        // 跳过 ⇒ 容器握空盒 ⇒ 画面全白且不报错。
        for ($round = 1; $round <= self::SETTLE_ROUNDS; $round++) {
            $passBefore = $this->pipeline()->rebuiltCount();
            $this->settlePass();

            if ($this->pipeline()->pendingDirty() === 0) {
                break;                        // 干净了：绝大多数帧到这里就退
            }

            if ($this->pipeline()->rebuiltCount() === $passBefore) {
                // 有脏计数但这一遍什么都没重建 ⇒ 计数漂移（脏 State 不在树里
                // /已卸载），不是真循环。再跑只是空转，且会误报 E-FLUSH-CYCLE。
                break;
            }
        }

        if ($round > self::SETTLE_ROUNDS) {
            Errors::report(sprintf(
                '一帧内 rebuild 了 %d 轮仍未收敛：有 State 在 build() 里改了会标脏的东西（E-FLUSH-CYCLE）',
                self::SETTLE_ROUNDS,
            ));
        }

        return $this->pipeline()->rebuiltCount() > $before;
    }

    /** @internal 判据读位；`settlePass()` 直读字段，不走方法 */
    protected function subtreeDirty(): bool
    {
        return $this->dirtySubtree;
    }

    /**
     * 标"本子树有脏节点"，沿父链置位（已置位即停：上面必然也置过了）。
     *
     * @internal 只有 `State::markDirty()` / `mount()` / `update()` 调（新增脏源必须加在这里）
     */
    public function markDirtyUp(): void
    {
        for ($node = $this; $node !== null; $node = $node->parent) {
            if ($node->dirtySubtree) {
                return;
            }
            $node->dirtySubtree = true;
        }
    }

    /**
     * 单遍收敛（前序：先自己、再子节点、最后挂接）。
     *
     * 循环归 settle() 所有且它 final，子类无法用覆写整遍绕过收敛。
     */
    protected function settlePass(): void
    {
        // 先清再走：本遍里子层再标脏（build 里 setState / 新挂载）会重新置位，留给
        //   下一轮；反过来会把它们一起清掉 —— 脏节点被跳过，静默不更新。
        if (!$this->dirtySubtree) {
            return;
        }
        $this->dirtySubtree = false;

        if ($this instanceof StatefulElement && $this->state()?->needsBuild()) {
            Trace::rebuild($this); // 帧因果：脏节点在 settle 里重建
            $this->rebuild(); // rebuild() 内部消费脏标记
        }

        // 普通闭包而非箭头函数：fn()=>$c->settlePass() 会报
        // "A void method must not return a value"（箭头函数隐式返回表达式）。
        $this->visitChildren(function (Element $child): void {
            $child->settlePass();
        });

        // 后序：子层已定盒，这里才把它们收进自己的盒（容器覆写，叶子空操作）
        $this->adoptBoxes();
    }

    /**
     * 把**最近的有盒祖先**标脏（由其上传到重排边界，见 A54）。
     *
     * 不直接 `$box->markNeedsLayout()` 自己：挂接前本盒 `parent` 仍为 null，上传走空。
     * 找不到任何祖先盒 ⇒ 根路径 ⇒ 整树重排。
     */
    private function markLayoutDirtyUp(): void
    {
        for ($p = $this->parent; $p !== null; $p = $p->parent) {
            $box = $p->renderObject();
            if ($box !== null) {
                $box->markNeedsLayout();

                return;
            }
        }
        $this->pipeline()->noteFullLayout();
    }

    /**
     * 本节点展开出的子 Widget 列表 —— 调和的唯一入口。
     * StatelessElement = [build($ctx)]；结构节点（Column/Row/Each）由自己的
     * Element 覆写返回 children。扩展点只有一处，四种节点共用同一套 diff。
     */
    protected function expand(): array
    {
        return [];
    }

    public function visitChildren(callable $visitor): void
    {
        foreach ($this->children as $child) {
            $visitor($child);
        }
    }

    /**
     * 按调试节点号在**本子树**里找元素（先序，自身优先，命中即返回）。
     *
     * ★ 递归，不是只看一层：只看一层时深度 ≥ 2 的节点查不到，而失败理由
     *   `node-unmounted` 是**错的** —— 节点明明挂着，是查找没往下走。
     *
     * ★ `$owns` 判"这个号是不是本会话发的"（{@see \Drift\Core\TraceSink}）：
     *   两个会话可能把同一个号发给不同元素，只比数字会把证据串味。
     *
     * @param (callable(Element): bool)|null $owns null = 只比数字（调用方已确认只有一个会话）
     */
    public function findByDebugId(int $id, ?callable $owns = null): ?Element
    {
        if ($id <= 0) {
            return null;
        }

        if ($this->debugId === $id && ($owns === null || $owns($this))) {
            return $this;
        }

        foreach ($this->children as $child) {
            $hit = $child->findByDebugId($id, $owns);
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * 在**多棵树**里按调试节点号找元素（主树在前、浮层在后，命中即返回）。
     *
     * ★ 为什么"逐根走一遍"也要收在这里：树的查找有两个消费者 —— 查询面
     *   （{@see \Drift\DevTools\Session\Query}）和驱动面（高亮要把号解析成活元素）。
     *   驱动面拿不到 `Query`（那是另一个方向的依赖），于是那 6 行循环会写成两份，
     *   而两份循环漂开之后的表现是"查询能查到、高亮查不到"这种最难查的半坏。
     *
     * @param list<mixed> $roots 树根（非 `Element` 的项跳过：调用方给的列表可能混着别的）
     * @param (callable(Element): bool)|null $owns 同 {@see self::findByDebugId()}
     */
    public static function findInRoots(array $roots, int $id, ?callable $owns = null): ?Element
    {
        if ($id <= 0) {
            return null;
        }

        foreach ($roots as $root) {
            if (!$root instanceof self) {
                continue;
            }

            $hit = $root->findByDebugId($id, $owns);
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    public function childCount(): int
    {
        return count($this->children);
    }

    public function childAt(int $index): ?Element
    {
        return $this->children[$index] ?? null;
    }

    public function unmount(): void
    {
        foreach ($this->children as $child) {
            $child->unmount();
        }
        $this->children = [];
        $this->mounted = false;
        $this->active = false;
        $this->pipeline()->bumpStructure(); // 结构变了
    }

    /**
     * (type, key) diff：逐槽找一个可复用的旧子。
     * - 类型 + Key 都一致 ⇒ 复用同一 Element（State/子树身份稳定）
     * - 位置相同而都没 Key ⇒ 视为可复用（身份退化为位置）
     * - 槽位变了 ⇒ 卸载旧的、挂新的
     * 两段：① 前缀同步（都对上就复用，不分配数组）；② 剩余段按 (class,key) 建桶取桶头（O(剩余)）。
     */
    protected function updateChildren(array $newWidgets): void
    {
        $old = $this->children;
        $used = [];
        $next = [];

        $oldCount = \count($old);
        $newCount = \count($newWidgets);
        $index = 0;

        // ① 前缀同步：位置、类型、键三者都对上就复用（顺序不变时的全部开销）
        $limit = $oldCount < $newCount ? $oldCount : $newCount;
        for (; $index < $limit; $index++) {
            $candidate = $old[$index];
            $newWidget = $newWidgets[$index];
            $this->pipeline()->bumpPairCheck();

            if (get_class($candidate->widget()) !== get_class($newWidget)
                || !Key::same($candidate->widget()->identity(), $newWidget->identity())
            ) {
                break;   // 前缀到此为止，剩下的交给索引
            }

            $used[$index] = true;
            $next[] = $this->reuseChild($candidate, $newWidget);
        }

        // ② 剩余段：按 (class, key) 建桶，逐个子取桶头（O(剩余)）
        if ($index < $newCount) {
            /** @var array<string, list<int>> $buckets 键 ⇒ 旧槽位（桶内升序） */
            $buckets = [];
            for ($j = $index; $j < $oldCount; $j++) {
                $buckets[self::slotKey($old[$j]->widget())][] = $j;
            }

            /** @var array<string, int> $cursor 每个桶取到第几个（不用 array_shift：那是 O(n)） */
            $cursor = [];

            for (; $index < $newCount; $index++) {
                $newWidget = $newWidgets[$index];
                $slotKey = self::slotKey($newWidget);
                $bucket = $buckets[$slotKey] ?? null;
                $at = $cursor[$slotKey] ?? 0;

                if ($bucket !== null && isset($bucket[$at])) {
                    $this->pipeline()->bumpPairCheck();

                    $slot = $bucket[$at];
                    $cursor[$slotKey] = $at + 1;
                    $used[$slot] = true;
                    $next[] = $this->reuseChild($old[$slot], $newWidget);
                    continue;
                }

                $element = $newWidget->createElement();
                $element->mount($this, $this->childContext(), $this->active);
                $next[] = $element;
            }
        }

        // 循环变量不能叫 $index：上面已把它定型成 Int，foreach 的 $k 是 Var ⇒
        // AOT 报类型不匹配（解释器与 smoke 都不报，只有 AOT 构建炸）。
        foreach ($old as $oldIndex => $candidate) {
            if (!isset($used[$oldIndex])) {
                $candidate->unmount();
            }
        }

        // 重排也算结构变（语义树顺序变了），而重排不触发 mount()/unmount()（子被
        // 复用）⇒ 必须在这里单独判一次。判据逐个位置比，无条件 +1 会让版本号每帧都变。
        if (self::compositionChanged($old, $next)) {
            $this->pipeline()->bumpStructure();
        }

        $this->children = $next;
    }

    /**
     * 复用一个旧子：换新描述（实例相同则跳过）+ 递新环境。
     * applyContext() 对每个复用子都要调：本节点 ctx 结论换了（切主题）⇒ 已存在子层
     * 也必须拿到新值，否则切主题对老子树静默失效。
     * $element->widget()!==$newWidget 才 update()：同 Widget 实例复用到多处合法。
     */
    private function reuseChild(Element $element, Widget $newWidget): Element
    {
        if ($element->widget() !== $newWidget) {
            $element->update($newWidget);
        }

        $element->applyContext($this->childContext());

        return $element;
    }

    /**
     * 配对用的桶键：class + Key 的单射编码（同 Key::same() 等价类）。
     * Key::same() 规则：都无 key ⇒ 相等（身份退化为位置）；一方有 ⇒ 不等；
     * 都有 ⇒ === 比值且不做类型互转（1 与 '1' 不等）⇒ 编码必须带类型前缀。
     * 字符串键带长度前缀：否则 'i5' 与 5 可能撞进同一桶。
     */
    private static function slotKey(Widget $widget): string
    {
        $class = get_class($widget);
        $key = $widget->identity();

        if ($key === null) {
            return $class . "\0#";
        }

        $value = $key->value;

        if (\is_int($value)) {
            return $class . "\0i" . $value;
        }

        return $class . "\0s" . \strlen($value) . ':' . $value;
    }

    /**
     * 子表组合是否变了（数量 / 每个位置上的实例）。
     *
     * @param list<Element> $old
     * @param list<Element> $next
     */
    private static function compositionChanged(array $old, array $next): bool
    {
        if (count($old) !== count($next)) {
            return true;
        }
        foreach ($next as $index => $element) {
            if (($old[$index] ?? null) !== $element) {
                return true;
            }
        }

        return false;
    }
}
