<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Debug\Trace;

use Drift\Commands\CommandArg;
use Drift\Core\Computed;
use Drift\Core\Pipeline;
use Drift\Core\Tracker;
use Drift\Errors;
use Drift\State\AsyncCommand;
use Drift\State\Subject;
use Drift\State\Subscription;

/**
 * `StatefulWidget` 的纯 UI 态：只持"影响这一棵子树、必须跨 build 活"的东西；
 * 业务数据、跨页共享、被虚拟化回收容器的滚动位置应判据赶去 Store。
 *
 * ★ 跨节点记账（`pendingDirty` / `markedCount` / `rebuiltCount` / `mountedThisFrame`
 *   / `frameWantedCount`）**不住本类**，都住 `Pipeline`，一个应用一份。
 *
 * @api
 */
abstract class State
{
    /**
     * @internal 正在 `build()` 的 State —— `markDirty()` 用它识别"build 期写自己"
     *
     * 唯一故意留静态的字段：build 是同步的，两个应用不可能交错进入。
     */
    private static ?State $buildingState = null;

    private Widget $widget;
    private ?StatefulElement $element = null;
    private bool $dirty = false;

    /** @var array<int, \Closure(): void> 卸载时必跑的清理，键 = 自增 id（可替换） */
    private array $disposers = [];

    /** @var array<int, true> 本 State 排下且尚未触发的 after() 定时器 id（卸载时统一取消） */
    private array $pendingAfter = [];

    /** 首次 after() 记下的定时器宿主；单一清理闭包靠它撤销全部 pendingAfter */
    private ?TimerHost $afterHost = null;

    /** @var array<string, int> 命名订阅槽 → disposer id（同名再挂即替换） */
    private array $watchSlots = [];

    /**
     * `build()` 读过的可订阅源 → 订阅句柄（自动依赖）。
     *
     * ★ 惰性：整页不读任何 `Cell` / `Computed` 时这两个字段恒为 `[]` / `false`，
     *   一次判断就退出 —— 不给没用新机制的页面添任何成本。
     * ★ 只存**自己的**句柄：同一个 State 可能还通过 `watch()` 手工订了同一个
     *   Store，整批退会把那条也退了（静默断链）。
     */
    private array $reactiveDeps = [];

    private bool $reactiveCleanupHooked = false;

    private int $nextDisposerId = 1;

    /** @internal 只有 `initState()` 期间允许 `watch()` */
    private bool $initializing = false;

    /** @internal 挂载重载时不要重复订阅 */
    private bool $initialized = false;

    /** @internal 页面级"首次可见"钩子只跑一次 */
    private bool $activated = false;

    /** @internal 帧时钟幂等：本帧已 `tickFrame()` 过的状态，重跑一遍时不再被推进第二次 */
    private int $lastTickedFrame = -1;

    /**
     * 本帧 `tickFrame()` 的回答 —— 同帧重入时返回它，而不是 `false`。
     *
     * 少了它就是一个静默的动画冻结：同帧第二次调用必然返回 false（幂等早退），
     * 正在跑的动画会被踢出活跃表，画面停在中途。两种语义必须区分：
     * "这一帧不需要下一帧" vs "已经问过"。
     */
    private bool $lastTickedMore = false;

    /** @internal StatefulElement 建状态时调用一次 */
    public function attach(StatefulElement $element, Widget $widget): void
    {
        // ★ 一个 State 只能绑一个 Element。`PageShell` 交出去的是**外部注入**的
        //   实例 ⇒ 同一 Page 被挂两处时，后一次静默覆盖前者；而先卸载的那一处会
        //   `dropDisposers()` 把后者的订阅与命令一并退掉，表现为"切回这页请求
        //   再也不触发"，无异常也无日志。宁可当场红。
        //   卸载后重挂属同一类错的第二种现场：`callInit()` 幂等 ⇒ 不会重新订阅，
        //   重挂出来的页面收不到任何通知。两种现场一起挡（都能靠"每挂一次用新
        //   实例"避开），文案同时点到，省得只报"挂两处"把人引到错方向。
        if ($this->element !== null && $this->element !== $element) {
            Errors::report(sprintf(
                '%s 已被另一个 Element 持有：同一个 State 实例不能同时挂两处，也不能卸载后重挂'
                    . '（缓存的 host() 在条件分支里来回切？每次挂载要新的页面实例）',
                get_class($this),
            ));
        }

        $this->element = $element;
        $this->widget = $widget;
    }

    public function widget(): Widget
    {
        return $this->widget;
    }

    /** @internal 帧末 flush 从这里拿到该重建的元素 */
    public function element(): ?StatefulElement
    {
        return $this->element;
    }

    /** 所属节点的管线；未挂载时落游离管线（纯单测直接调 State 也能读计数，不读执行作用域） */
    protected function pipeline(): Pipeline
    {
        return $this->element?->pipelineOf() ?? Pipeline::detached();
    }

    /**
     * 改纯 UI 态。
     *
     * 只标脏，不立即重建：统一重建发生在帧末 flush，连点十次只重建一次。
     * 不比较值：`setState()` 收的是"改字段"的闭包，框架必须假定变了；
     * "设同值不重建"的门控写在调用点（比较放在闭包外）。
     */
    public function setState(callable $change): void
    {
        $change();
        $this->markDirty();
    }

    /**
     * 只标脏、不改值。与 `setState()` 同一条时间线：重建发生在帧末 settle 段，
     * 连标十次只重建一次；已经脏就直接返回，不重复计数。
     *
     * @api
     */
    public function markDirty(): void
    {
        // ★ build() 里标脏自己 = build 期写（E-FLUSH-CYCLE）：build 本该是纯函数，
        //   却改了自己的脏标记 ⇒ 下一次 settle 又重建 ⇒ 活锁。放在早退之前，确保
        //   "重复标脏自己"也判得到。`applyContext` 的标脏在 build 之后，不会误杀。
        if (self::$buildingState === $this) {
            Errors::report(sprintf(
                'build() 里改了自身的状态（%s 在 build 中对自己标脏）：这是 build 期写，会从当帧活锁成每帧重建（E-FLUSH-CYCLE）',
                get_class($this),
            ));
        }
        if ($this->dirty) {
            return;                  // ★ 已经脏 ⇒ 不重复计数
        }
        $this->dirty = true;
        $this->element?->markDirtyUp(); // 帧末重建只走脏路径（干净兄弟整棵跳过）
        Trace::stateWrite($this); // 帧因果：状态写入的 clean→dirty 跳变

        $pipeline = $this->pipeline();
        $pipeline->markDirty();

        // 登记到动效活跃表：帧时钟只 tick 在动的节点，"开始动"最常见的现场就是这里。
        // 只入队、不置 `animationActive`：那个位由收表的人写，在这里置会让
        // "已在表里就跳过"把自己刚报的上来这条跳过（第一版就这么错的）。
        $element = $this->element;
        if ($element !== null && !$element->isAnimationActive()) {
            $pipeline->noteActiveAnimation($element);
        }
    }

    /**
     * 每帧推进动画 —— 默认"这一帧不动"。
     *
     * 由 `Application::frame()` 在 settle 之前遍历树调用，内部 `setState()` 由紧随
     * 的 settle 段消费，同一帧生效。返回 `true` = 还要下一帧，帧末 `continueFrame()`
     * 据此记 `scheduleNextFrame()`；动画跑完（或卸载）就没人返回 true，欠账清零、
     * 帧时钟停摆，无需谁记得 stop()。
     *
     * @param float $timestampMs 注入的帧时间戳（不读环境时钟）
     * @return bool 还要下一帧吗
     * @api
     */
    public function tickFrame(float $timestampMs): bool
    {
        return false;
    }

    /**
     * 帧时钟每帧"要不要下一帧"遍历的入口（@internal）。
     *
     * 同帧幂等：本帧已 `tickFrame()` 过的状态重跑一遍时不再推进，否则既有状态
     * 一帧被推进两次、动画快进一帧。
     *
     * @return bool 这一遍是否真的推进了（= 还要下一帧）
     */
    public function tickFrameStamped(float $timestampMs, int $serial): bool
    {
        if ($this->lastTickedFrame === $serial) {
            return $this->lastTickedMore;
        }
        $this->lastTickedFrame = $serial;

        return $this->lastTickedMore = $this->tickFrame($timestampMs);
    }

    /**
     * 挂载时调一次。订阅只在这里做：在 `build()` 里订阅会让订阅数随重建增长，
     * `watch()` 因此只在 `initializing` 期间放行，build 期订阅 ⇒ Fatal。
     *
     * @api
     */
    public function initState(): void
    {
    }

    /**
     * 首次进入**可见树**时跑一次：挂载即可见，或 Offstage 从隐藏转可见。
     *
     * ★ 与 `initState()` 的差别：常驻容器（TabView 等）首帧就把全部子页 mount 完，
     *   `initState()` 因此不等于"用户进过这一页"；PageHost 则懒挂载（首次进入才
     *   构造与 mount）。首次取数、注册日志槽这类"进页面才开始"的副作用放这里：
     *   无论宿主容器是否懒挂载，它都只在该页首次可见时跑一次。
     *
     * @api
     */
    public function onActivate(): void
    {
    }

    /** @internal 框架在两条激活路径上调；幂等，重复可见不重跑 */
    public function callActivate(): void
    {
        if ($this->activated) {
            return;
        }

        $this->activated = true;
        $this->onActivate();
    }

    /**
     * 焦点进入 / 离开本控件时（`FocusManager::enter/leave` 调）。默认空：
     * 绝大多数 State 不关心焦点，覆写即可。焦点态必须跨重建存活，`State` 是
     * 唯一生命期与 Element 对齐的对象。
     *
     * @api
     */
    public function didChangeFocus(bool $focused): void
    {
    }

    /**
     * 命令创建 + 绑定，页面侧唯一的造命令入口。必须在 `initState()` 里调
     * （内部走 `watch()`，订阅只允许在那里）。
     *
     * 生命周期由框架收，不由页面收：`dispose()` 可覆写，命令在 `unmount()`
     * 时由 {@see self::dropDisposers()} 统一停掉。
     *
     * "住页面还是住 Store"判据：离开这个页面之后，这个请求还该跑完吗？该 ⇒
     * 住 `Store`（生命周期 = 应用）；不该 ⇒ 住页面（本方法）。选错不会报错。
     *
     * @param \Closure(mixed): \Drift\Async\Future $task 组合根接线："怎么发起一次请求"
     * @param null|\Closure(mixed, mixed): mixed $combine 追加（`append()`）时的合并规则；
     *        不给 ⇒ 这个命令只能 `run()`（替代语义）。见 {@see AsyncCommand::append()}
     *
     * @api
     */
    public function asyncCommand(\Closure $task, ?\Closure $combine = null): AsyncCommand
    {
        $command = AsyncCommand::make($task, $combine);

        $this->watch($command, function (): void {
            $this->markDirty();
        });

        $this->onDispose(static function () use ($command): void {
            $command->dispose();
        });

        return $command;
    }

    /**
     * 订阅一个 `Subject`，并登记进清理袋。
     *
     * @param callable(): void $handler 只在 `initState()` 期间允许
     *
     * @api
     */
    public function watch(Subject $subject, callable $handler): Subscription
    {
        if (!$this->initializing) {
            Errors::report('watch() 只能在 initState() 里调（build 期订阅会让订阅数随重建次数增长）');
        }

        $subscription = $subject->subscribeFor($this, $handler);
        $this->onDispose(static function () use ($subscription): void {
            $subscription->cancel();
        });

        return $subscription;
    }

    /**
     * 登记一条卸载时必跑的清理，返回 id（供 {@see self::replaceDisposer()} 替换）。
     *
     * ★ 兜底在框架侧 `unmount()`，不依赖用户覆写 `dispose()` 记得 `parent::`。
     *
     * @api
     */
    public function onDispose(callable $cleanup): int
    {
        $id = $this->nextDisposerId++;
        $this->disposers[$id] = \Closure::fromCallable($cleanup);

        return $id;
    }

    /**
     * 排一个延时回调，**随本 State 卸载自动取消**（`onDispose` 兜底）。
     *
     * ★ 别经 `$env->after()` 裸调：那条不绑生命周期，切页 / 关浮层后仍会触发，
     *   回调里 `setState()` 会把已卸载的 Element 标脏，还记到当前活跃管线头上。
     * ★ 回调异常仍走帧循环 `RECOVERABLE` 出口（debug 中止 / release 留痕继续），
     *   诊断文案带本 State 类名用于归属（A295 口径不变）。
     *
     * @param int $milliseconds 延时（毫秒；负数按 0 处理）
     * @param \Closure(): void $callback
     * @return int 定时器 id（`cancelAfter()` 用；0 = 未排入：未挂载 / 无定时器宿主）
     * @api
     */
    public function after(int $milliseconds, \Closure $callback): int
    {
        $element = $this->element;
        if ($element === null || !$element->isMounted()) {
            Errors::report(\sprintf(
                'State::after() 只能在已挂载的 State 上调用（%s）—— 回调不会执行',
                \get_class($this),
            ));

            return 0;
        }

        $host = $element->pipelineOf()->timerHost();
        if (!$host instanceof TimerHost) {
            Errors::report(\sprintf(
                'State::after() 找不到定时器宿主（%s）—— 应用未 attach 到窗口',
                \get_class($this),
            ));

            return 0;
        }

        // 清理只登记**一条**（id 集合统一取消）：每次 after() 追加一个 onDispose 闭包
        //   会在长寿命页面里单调累积 —— 定时器触发 / cancelAfter 后那些闭包也不会被释放。
        if ($this->afterHost === null) {
            $this->afterHost = $host;
            $this->onDispose(function () use ($host): void {
                foreach ($this->pendingAfter as $id => $_) {
                    $host->cancelAfter($id);
                }
                $this->pendingAfter = [];
                $this->afterHost = null;
            });
        }

        $id = 0;
        $fired = false;
        $wrapped = function () use (&$id, &$fired, $callback): void {
            $fired = true;
            if ($id !== 0) {
                unset($this->pendingAfter[$id]);
            }
            $callback();
        };
        $id = $host->afterOwned($milliseconds, $wrapped, \get_class($this));
        if (!$fired && $id !== 0) {
            $this->pendingAfter[$id] = true;
        }

        return $id;
    }

    /**
     * 撤销本 State 排下的定时器（已触发 / id 不存在 ⇒ 无事发生，幂等）。
     *
     * @api
     */
    public function cancelAfter(int $id): void
    {
        unset($this->pendingAfter[$id]);

        $host = $this->element?->pipelineOf()->timerHost();
        if ($host instanceof TimerHost) {
            $host->cancelAfter($id);
        }
    }

    /**
     * 替换一条清理：**先跑旧的，再登记新的**（React effect cleanup 的顺序）。
     * `$cleanup === null` ⇒ 只移除。
     *
     * @internal
     */
    public function replaceDisposer(int $id, ?callable $cleanup): void
    {
        if (!\array_key_exists($id, $this->disposers)) {
            Errors::report('replaceDisposer() 收到未登记的 id：' . $id);
        }

        $old = $this->disposers[$id];
        $old();

        if ($cleanup === null) {
            unset($this->disposers[$id]);

            return;
        }

        $this->disposers[$id] = \Closure::fromCallable($cleanup);
    }

    /**
     * 命名订阅槽：同名再调 ⇒ 先退旧订阅，再挂新订阅。
     *
     * ★ `watch()` 只允许在 `initState()` 调（防 build 期订阅）；update 阶段
     *   要重绑走这里，槽名保证"替换"而不是"追加"。
     *
     * @internal 只给框架内部的 State 用（应用侧订阅写在 `initState()` 里走 `watch()`）
     */
    public function watchSlot(string $slot, Subject $subject, callable $handler): Subscription
    {
        $subscription = $subject->subscribeFor($this, $handler);
        $cleanup = static function () use ($subscription): void {
            $subscription->cancel();
        };

        if (\array_key_exists($slot, $this->watchSlots)) {
            $this->replaceDisposer($this->watchSlots[$slot], $cleanup);

            return $subscription;
        }

        $this->watchSlots[$slot] = $this->onDispose($cleanup);

        return $subscription;
    }

    /**
     * 把"本次 `build()` 读了哪些可观察值"换成订阅（自动依赖）。
     *
     * 只由 {@see self::runBuild()} 在 build 之后调 —— 没开采集帧就拿不到读集合。
     *
     * ★ **为什么要它**：`Cell::get()` 只能记录"被读了"，记录之后必须有人订阅，
     *   否则值变了没人标脏（读在 build 里却永不更新 —— 比不读更糟）。订阅落在
     *   重建单元（本 State）上，正好与 `settlePass()` 的判据对齐。
     * ★ **为什么只退差集里的**：同一个 State 可能同时用 `watch()` 手工订了同一个
     *   Store，整批退会把那条也退了（静默断链）。
     * ★ **差集而不是清空重订**：依赖集合按位置稳定，一次 build 绝大多数时候不变；
     *   清空重订会让订阅数每帧抖动一次（`Subject` 的 id 只增不减）。
     *
     * @param array<int, \Drift\Core\Versioned> $read 采集栈交出的读集合
     */
    private function syncReactiveDeps(array $read): void
    {
        if ($read === [] && $this->reactiveDeps === []) {
            // 没读任何可观察值、也没订过 ⇒ 无依赖可同步（热路径零分配）
            return;
        }

        // 派生值是拉取式、没有推送通道 ⇒ 订它的源（`Computed::sources()` 已展平）
        $sources = [];
        foreach ($read as $dep) {
            if ($dep instanceof Computed) {
                foreach ($dep->sources() as $id => $source) {
                    if ($source instanceof Subject) {
                        $sources[$id] = $source;
                    }
                }

                continue;
            }

            if ($dep instanceof Subject) {
                $sources[\spl_object_id($dep)] = $dep;
            }
        }

        foreach ($this->reactiveDeps as $id => $entry) {
            if (isset($sources[$id])) {
                continue;
            }
            $entry[1]->cancel();          // 这一轮不再读它 ⇒ 退订（本 State 只此一条）
            unset($this->reactiveDeps[$id]);
        }

        foreach ($sources as $id => $source) {
            if (isset($this->reactiveDeps[$id])) {
                continue;
            }

            if (!$this->reactiveCleanupHooked) {
                $this->reactiveCleanupHooked = true;
                $this->onDispose(function (): void {
                    foreach ($this->reactiveDeps as $entry) {
                        $entry[1]->cancel();
                    }
                    $this->reactiveDeps = [];
                });
            }

            $this->reactiveDeps[$id] = [
                $source,
                $source->subscribeFor($this, function (): void {
                    $this->markDirty();
                }),
            ];
        }
    }

    /** @internal 自动依赖的订阅条数（诊断 / 测试用） */
    public function reactiveDependencyCount(): int
    {
        return \count($this->reactiveDeps);
    }

    /** @internal 已登记的清理闭包条数（判据：不随 after() 次数增长） */
    public function disposerCount(): int
    {
        return \count($this->disposers);
    }

    /**
     * 退掉本 State 登记的全部清理。由 `StatefulElement::unmount()` 调，不依赖
     * 用户记得在 `dispose()` 里退。
     *
     * ★ 按登记序（FIFO）跑：先退订阅、再停命令，与旧两袋的回收顺序一致。
     *
     * @internal
     */
    public function dropDisposers(): void
    {
        $pending = $this->disposers;
        $this->disposers = [];
        $this->watchSlots = [];

        foreach ($pending as $cleanup) {
            $cleanup();
        }
    }

    /** @internal `StatefulElement` 挂载时调；把"只准 initState 订阅"收在一处 */
    public function callInit(): void
    {
        if ($this->initialized) {
            return; // 幂等：重复挂载不重复订阅
        }

        $this->initialized = true;
        $this->pipeline()->queueMounted($this);   // 挂载登记
        $this->initializing = true;
        try {
            $this->initState();
        } finally {
            $this->initializing = false;
        }
    }

    public function needsBuild(): bool
    {
        return $this->dirty;
    }

    /** @internal 帧末消费脏标记 */
    public function consumeDirty(): bool
    {
        $dirty = $this->dirty;
        if ($dirty) {
            $this->dirty = false;
            $this->pipeline()->consumeDirty();
        }

        return $dirty;
    }

    /**
     * 声明"**我还要下一帧**"（隐式动画在 `didUpdateWidget()` / `build()` 里起飞时用）。
     *
     * 必须调的情况：动画**在 settle 期间**才开始。那时 `tickAnimations()` 已跑过、
     * 目标还是旧的 ⇒ 帧时钟落闸 ⇒ 动画停在起点，且不报错（点「淡入」一动不动）。
     * 不用调的情况：动画在**输入回调**里起飞，那种路径本来就会跑一帧。
     */
    public function requestFrame(): void
    {
        $pipeline = $this->pipeline();
        $pipeline->scheduleNextFrame();

        // 帧时钟只 tick 活跃表里的节点 ⇒ 光叫醒还不够，还得让我自己在表里，
        // 否则下一帧不会来问我。只入队、不置 `animationActive`（理由同 `markDirty()`）。
        $element = $this->element;
        if ($element !== null && !$element->isAnimationActive()) {
            $pipeline->noteActiveAnimation($element);
        }
    }

    /**
     * @internal `StatefulElement::rebuild()` 的第二句调它（第一句是 consumeDirty）
     *
     * 唯一职责：`settle()` 的"有没有重建"判据（前后 `rebuiltCount` 差）。
     */
    public function noteRebuilt(): void
    {
        $this->pipeline()->noteRebuilt();
    }

    /**
     * 跑一次 `build()`：标"正在 build 的 State" + 采集依赖 + 同步订阅。
     *
     * ★ 三件事必须同一个 `finally` 包住：标记漏清 ⇒ 之后所有 `markDirty()` 都误报
     *   E-FLUSH-CYCLE（真凶在几十行前）；采集帧漏关 ⇒ 下一帧的读记到上一帧上。
     *   契约收在本类，调用方只剩一句 —— 配对散在调用方就是"写错一层静默"。
     * ★ `final`：覆写它就绕过了配平，而那三件事的漏做一律静默。
     *
     * @internal 只有 `StatefulElement::rebuild()` 调
     */
    final public function runBuild(BuildContext $ctx): Widget
    {
        self::$buildingState = $this;
        $read = [];
        try {
            Tracker::enter();
            try {
                $built = $this->build($ctx);
            } finally {
                $read = Tracker::leave();
            }
        } finally {
            self::$buildingState = null;
        }

        // 先订再挂子层：`updateChildren()` 里子节点 mount 可能同步写格子，晚了会漏一帧
        $this->syncReactiveDeps($read);

        return $built;
    }

    /**
     * 换新描述：Widget 不可变 ⇒ 参数**整体换新**。
     *
     * @internal 别在这里做脏活 —— 那是 `rebuild()` 的事。
     *
     * 框架在调本钩子之前已由 {@see StatefulElement} 用 {@see self::adoptWidget()}
     * 落好新描述；这里保留赋值作**幂等兜底**（覆写者习惯性调 `parent::` 也无害），
     * "漏调 parent"从静默 bug 变成本地无副作用。
     */
    public function didUpdateWidget(Widget $widget): void
    {
        $this->widget = $widget;
    }

    /**
     * 框架落点：`StatefulElement` 在调用用户钩子 {@see self::didUpdateWidget()}
     * 之前先把新描述交过来。
     *
     * @internal 只有 `StatefulElement::didUpdateWidget()` 调它。
     */
    public function adoptWidget(Widget $widget): void
    {
        $this->widget = $widget;
    }

    /**
     * 冒泡链：本控件接到了命令。
     *
     * @return bool true = "我处理了，停止冒泡"；false = "不是我管，继续往上"
     *
     * 默认 false：不接是常态，做成抽象会让每个 State 都白写一遍 `return false`。
     *
     * @api
     */
    public function handleCommand(string $name, CommandArg $arg): bool
    {
        return false;
    }

    /**
     * 被回收：虚拟化滚出视口 / 条件分支不渲染 ⇒ 卸载前调。
     *
     * ★ 清理外部资源优先用 {@see self::onDispose()}（框架侧兜底，不必记得
     *   `parent::dispose()`）；本钩子留给"卸载时算点什么"的逻辑。
     */
    public function dispose(): void
    {
    }

    /**
     * 描述子层。
     *
     * 默认实现只为"直接产盒"的控件存在：它们的 `build()` 不会被调用。
     * 默认实现而非抽象：PHP/AOT 无法表达"`build()` 与 `createRenderObjectFromState()`
     * 二选一必填"（无反射）。返回零尺寸而非抛异常：遗漏 override 无害，真出错是
     * "控件不显示"不是崩溃。
     */
    public function build(BuildContext $ctx): Widget
    {
        return SizedBox::zero();
    }
}
