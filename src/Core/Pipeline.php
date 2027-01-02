<?php
declare(strict_types=1);

namespace Drift\Core;

use Drift\Diagnostics;
use Drift\Errors;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;

/**
 * 一帧管线的可变状态（结构/内容版本号、脏记账、换代序号、量具）。
 *
 * 一个应用（窗口）一份。**归属是结构化的**：挂到应用树上的节点在 attach / mount
 * 时绑定管线，之后永远用自己的引用；未挂到任何应用的游离树（单测 / 预览工具）落
 * `detached()` 这份独立账本。`current()` 反映的是**执行作用域**（帧 / 输入 / 命令 /
 * 后台 tick 经 `scoped()` 进入），树内对象与窗口服务**不得**读它 —— 作用域可能是
 * 另一个窗口的，读了就会静默错树。
 *
 * @internal 只给框架内部与测试 / devtools 用；应用代码不该读它（`@api` 没有它）。
 */
final class Pipeline
{
    // ── 整帧退化原因（`lastPaintFullReason()` 的值域，kebab）────────────────
    // 只在 `Frame::run()` 的退化判定链里选一个：同一次判定产出一个原因，`$region` 由
    // 「原因非 null」派生 —— 不维护「布尔 + 原因」两份状态（漏同步就是静默错归因）。

    /** 首帧（还没有可复用的后缓冲内容） */
    public const string FULL_FIRST = 'first';

    /** 整树重排（几何全变，局部损伤没有意义） */
    public const string FULL_LAYOUT = 'layout-full';

    /** 表面不支持损伤（软光栅 / 无损伤化能力的实现） */
    public const string FULL_UNSUPPORTED = 'no-damage-support';

    /** 本帧没有任何损伤登记（保守整帧，宁可多画不漏画） */
    public const string FULL_DAMAGE_EMPTY = 'damage-empty';

    /** 登记的损伤并集已覆盖整幅 */
    public const string FULL_DAMAGE_FULL = 'damage-full';

    /** 场景含背景模糊且定不了界（无法静态展开的层），只能整帧重画 */
    public const string FULL_BACKDROP_BLUR = 'backdrop-blur';

    /**
     * 当前执行上下文的管线（帧 / 输入 / 命令 / 后台 tick 等入口经 `scoped()` 设置）。
     * 作用域外为 `null` —— `active()` 只看它，不把"游离实例存在"误当成"有活跃窗口"。
     */
    private static ?Pipeline $current = null;

    /**
     * 游离管线：没有挂到任何 Application 的树（单测 / 预览工具 / 游离 Frame 与
     * FocusManager）的记账宿主。永远不会被 `scoped()` 设成执行上下文，也不被任何
     * 窗口驱动 —— 与 `$current` 分开存，否则一次 `current()` 就会把 `active()` 变成
     * 非 null，帧外提交的 IO / 任务会被错记到一条没人驱动的账本上。
     */
    private static ?Pipeline $detached = null;

    /** `scoped()` 的嵌套深度（仅调试 / 判据读：退出时用于确认作用域成对） */
    private static int $scopeDepth = 0;

    /**
     * 游离管线（惰性建）：**未绑定到任何窗口的树节点 / 游离 Frame / 游离 FocusManager
     * 的唯一回落**。它绝不等同于"当前正在跑的那个窗口"——多窗口交错时，一个游离节点
     * 写进这里不会污染任何真实窗口的账本。
     */
    public static function detached(): Pipeline
    {
        return self::$detached ??= new Pipeline();
    }

    /**
     * 当前执行作用域的管线（`active()`）或游离管线。
     *
     * 只给**树外观察者**用（探针 / 纯单测）：生产入口退出作用域后上下文已恢复，
     * 再读 `current()` 会落到游离管线。树内对象（`Element` / `State` / `RenderObject`）
     * 与窗口服务（`Frame` / `FocusManager`）只认结构化归属或 `detached()`，**禁止**
     * 读本方法 —— 多窗口交错时 `current()` 可能是另一个窗口的管线。
     * ★ 帧后读某一应用的计数请用 `$app->pipeline()`。
     */
    public static function current(): Pipeline
    {
        return self::$current ?? self::detached();
    }

    /**
     * 已进入过应用入口的管线；**不惰性建**。
     *
     * 只反映**当前正在执行的作用域**：入口（帧 / 输入 / 命令 / 后台 tick）退出后
     *   恢复为进入前的值（顶层通常为 `null`）。错误出口 / 异步归属不能用 `current()`
     *   的"残留"猜窗口 —— 没有活跃应用就返回 null，通用日志仍是兜底出口。
     */
    public static function active(): ?Pipeline
    {
        return self::$current;
    }

    /**
     * 把"当前管线"直接切到 `$pipeline`（不恢复）。
     *
     * ★ **只留给测试夹具**：生产入口一律用 `scoped()`。裸切换没有退出恢复，
     *   嵌套调用（A 窗帧内的回调驱动 B 窗）会把外层上下文永久劫持到 B，
     *   这正是 `scoped()` 要堵的洞。
     */
    public static function enter(Pipeline $pipeline): void
    {
        self::$current = $pipeline;
    }

    /**
     * 在 `$pipeline` 的记账上下文里执行 `$fn`，退出（含异常）恢复调用前的上下文。
     *
     * 生产入口（帧 / 输入 / 命令 / 后台 tick / 挂载 …）一律经这里进入本应用的管线：
     * - **嵌套**（A 窗帧内的回调驱动 B 窗的输入 / 帧）：退出时恢复外层 A，不会把
     *   外层后续记账劫持到 B；
     * - **异常路径**同样恢复（`finally`），不会把脏上下文留给下一帧；
     * - 退出前若发现当前管线不是本作用域的（闭包里直接调了 `enter()`），记一条
     *   `[DX] pipeline/scope-leak` —— 那是两种切换方式混用，后续归属会错。
     *
     * @param \Closure(): mixed $fn
     * @internal 框架入口专用；测试夹具可用（`enter()` 仍保留直接切换）
     */
    public static function scoped(Pipeline $pipeline, \Closure $fn): mixed
    {
        $prev = self::$current;
        self::$current = $pipeline;
        ++self::$scopeDepth;

        try {
            return $fn();
        } finally {
            --self::$scopeDepth;
            if (self::$current !== $pipeline) {
                Diagnostics::degraded(
                    'pipeline/scope-leak',
                    'scoped() 内直接调了 Pipeline::enter()（退出时当前管线不是本作用域的）：'
                    . '入口请用 scoped()，裸 enter() 只留给测试夹具。',
                );
            }
            self::$current = $prev;
        }
    }

    /** @internal 判据用：`scoped()` 嵌套深度（正常应回到进入前的值） */
    public static function scopeDepth(): int
    {
        return self::$scopeDepth;
    }

    /**
     * @internal 测试夹具：丢弃游离管线（`SmokeTestCase` 每个用例开始调一次）。
     *
     * 游离管线只给未挂载节点 / 游离 Frame 与 FocusManager / 树外观察者兜底；跨用例
     * 共享它会把前一个用例留在上面的登记（约束观察者 / 黑匣子）串进下一个用例。
     * 作用域内调用是编程错误（会把当前帧的管线指针清掉），这里直接忽略。
     */
    public static function resetDetached(): void
    {
        if (self::$scopeDepth === 0) {
            self::$current = null;
        }
        self::$detached = null;
    }

    // ─────────────────────────────────────────────────────────────────
    // ① 树的结构 / 内容版本（`Element` 写，`Frame` / `FocusManager` 读）
    // ─────────────────────────────────────────────────────────────────

    private int $structureVersion = 0;

    private int $contentVersion = 0;

    /** 语义节点 id 序列（只涨不回；见 `nextSemanticsId()`） */
    private int $semanticsSeq = 0;

    /**
     * @internal 节点增删或重排了（`Element` 的 `$this->pipeline()->bumpStructure()`）
     * **只在真的变了时 +1**：`updateChildren()` 每次 rebuild 都会被调，
     *   无条件 +1 会让版本号每帧都变 ⇒ "结构没变"永远判不出来（等于没做）。
     */
    public function bumpStructure(): void
    {
        ++$this->structureVersion;
        ++$this->contentVersion;
        $this->pendingBuild = true;
        $this->pendingLayout = true;

        // 新挂载的节点可能一出生就在动（`Spinner` / 入场动画），做一次全树发现。
        $this->animationScan = true;
    }

    /** @internal 结构 ∪ 声明（`Element::update()` 的唯一写点）—— 只动内容号，不动结构号 */
    public function bumpContent(): void
    {
        ++$this->contentVersion;
    }

    /** @internal 只有增删/重排 —— `Frame::needsSettle()` 的判据之一 */
    public function structureVersion(): int
    {
        return $this->structureVersion;
    }

    /** @internal 结构 ∪ 声明 —— "从树里收一张全表"的消费者用（焦点链 / 语义树） */
    public function contentVersion(): int
    {
        return $this->contentVersion;
    }

    /**
     * 语义节点 id 的发号器（`Element::$semanticsId` 从这里取）。
     *
     * **单调、不复用**：读屏会把节点 id 攥在手里跨很多次推送再用（`Invoke` 回传的
     *   就是它），复用一次就是"点到了别人"。所以只发不收。
     * 一应用一份：窗口之间重复不要紧（各推各的 `uiaNodes`），**跨时间**重复才是灾难。
     */
    public function nextSemanticsId(): int
    {
        return ++$this->semanticsSeq;
    }

    // ─────────────────────────────────────────────────────────────────
    // ② 脏记账（`State` 写，`Element::settle()` / `Frame` / `Application` 读）
    // ─────────────────────────────────────────────────────────────────

    private int $pendingDirty = 0;

    /**
     * 自上次 settle 以来有没有新标脏。
     *
     * 不记"只增序号"：序号要求读侧保存上一帧的值做比对，新增变更点漏推进就静默
     *   跳过整帧；登记位由写侧一处置位、settle 一处清位，漏登记只影响它自己。
     */
    private bool $pendingBuild = false;

    /** 自上次 layout 以来有没有换盒 / 结构变化 —— 写侧在 `bump*` 里置位，消费在 `Frame::run()` */
    private bool $pendingLayout = false;

    /**
     * 自上次 paint 以来主树像素变过（`RenderObject::markPaintChanged()` 经
     * `bumpPaintEpoch()` 置位）。
     *
     * 与 `pendingBuild` 同一形状：写侧置位、画成清位。读侧不比对，
     *   新增像素变更通道忘了推进就静默漏画一帧。
     */
    private bool $pendingPaint = false;

    /**
     * 自上次 paint 以来**树外**的合成变了：浮层增删 / 焦点环 / 调试叠加 / 面板落后。
     *
     * 这些都不进主树，`pendingBuild` / `pendingLayout` / `pendingPaint` 一个都不动。
     *   写侧举手，`Frame` 只问"有没有人举手" —— 新增失效源不必改 `Frame`。
     */
    private bool $pendingComposite = false;

    /** 自上次 `takeDamage()` 以来登记的损伤（窗口逻辑坐标；`null` = 尚无） */
    private ?DamageRegion $damage = null;

    private bool $damageFull = false;

    /**
     * 最近一次真正进入绘制帧的损伤区（`Frame` 定稿后登记；`null` = 还没画过）。
     *
     * ★ 与 `$damage` 分开：那是**待消费**的累计账，`takeDamage()` 即清；这里是已经
     *   作用于本帧的最终区域（含退化成整帧的情况），供调试叠加层读同一份事实。
     */
    private ?DamageRegion $lastPaintRegion = null;

    /**
     * 最近绘制帧整帧退化的原因（`FULL_*` 之一）；`null` = 局部帧，或还没画过。
     * 与 `lastPaintRegion` 同一次登记写入、同帧定稿。
     */
    private ?string $lastPaintFullReason = null;

    private int $rebuiltCount = 0;

    /** @var list<object> 本帧挂载的 State（`callInit()` 登记，帧 ⑦ 段消费） */
    private array $mounted = [];

    /**
     * @internal 标脏一次（`State::markDirty()` 里"已脏就早退"之后调）
     * **帧外必须自己叫醒帧时钟**：帧外的脏没有任何泵会顺带消费它 ——
     *   不 schedule 就是"改了状态、画面不动、不报错"。
     */
    public function markDirty(): void
    {
        ++$this->pendingDirty;
        $this->pendingBuild = true;
        $this->wakeOutsideFrame();
    }

    public function consumeDirty(): void
    {
        --$this->pendingDirty;
    }

    /** @internal 未消费的脏数 —— `settle()` 收敛循环的 O(1) 提前退出条件 */
    public function pendingDirty(): int
    {
        return $this->pendingDirty;
    }

    /** @internal 自上次 `clearPendingBuild()` 以来有没有新标脏（`Frame` 判"要不要 settle"） */
    public function pendingBuild(): bool
    {
        return $this->pendingBuild;
    }

    /** @internal 开始 settle 时清位：settle 期间的新脏重新置位，留给下一帧 */
    public function clearPendingBuild(): void
    {
        $this->pendingBuild = false;
    }

    /** @internal 计数不漂移的保护：`settle()` 用前后差判"有没有重建" */
    public function rebuiltCount(): int
    {
        return $this->rebuiltCount;
    }

    public function noteRebuilt(): void
    {
        ++$this->rebuiltCount;
    }

    // ─────────────────────────────────────────────────────────────────
    // ②b 帧调度：是否跑下一帧的唯一真相源
    // ─────────────────────────────────────────────────────────────────

    /** 累计"要一帧"（两种档位都算） */
    private int $frameRequests = 0;

    /**
     * 自上次 `beginFrame()` 以来有没有"要立刻一帧"的账。
     *
     * 不用计数比较：`urgent > served` 拿"急账总数"比"已服务总数"，两个量纲不同 ——
     *   帧前有普通账时，帧内新增一笔急账会被判成"不急"，白等一帧。
     */
    private bool $pendingUrgent = false;

    /** **帧开始时**快照的 `$frameRequests` —— 差值就是"还欠几笔" */
    private int $frameServed = 0;

    /** 本帧消费了几笔请求（`beginFrame()` 算出；空转诊断读它） */
    private int $frameConsumed = 0;

    /** 是不是正在跑帧（帧外的 `setState()` 必须自己叫醒帧时钟，帧内的由本帧消费） */
    private bool $inFrame = false;

    /**
     * 本窗已销毁（见 {@see self::close()}）—— 异步完成事件不再归它。
     */
    private bool $closed = false;

    /**
     * 关闭时要跑的清场钩子（`onClose()` 登记，`close()` 跑完即清）。
     * 键 = `spl_object_id($source)`：同一对象只占一位（O(1) 去重），值序 = 登记序。
     *
     * @var array<int, array{source: object, hook: \Closure}>
     */
    private array $closeHooks = [];

    /** 连续"要了帧却什么都没干"的帧数 —— 见 `noteIdleSpin()` */
    private int $idleSpinFrames = 0;

    /**
     * **要下一帧**：一次性欠账，画一帧就清（像素脏 / 焦点环没画 / 面板落后）。
     * 等待层对它回 `0`（马上去跑）—— 多等一个帧间隔就是肉眼可见的延迟。
     * 幂等：同一帧内调 100 次与 1 次对调度完全等价。
     */
    public function scheduleFrame(): void
    {
        ++$this->frameRequests;
        $this->pendingUrgent = true;
    }

    /**
     * **要下一帧，但按帧节奏**：动画还在跑 / 只能轮询的后端在途。
     * 与 `scheduleFrame()` 差别只在"等多久"，不在"要不要"。
     * 帧内调它是合法的且是必需的：`State::requestFrame()` 的意义就是
     * "这一帧跑完了，下一帧还要" ⇒ 它不看 `$inFrame`。
     */
    public function scheduleNextFrame(): void
    {
        ++$this->frameRequests;
    }

    /**
     * 帧外举手的通道必须自己叫醒帧时钟 —— **置位与叫醒是一件事，不是两件**。
     *
     * 三条通道（标脏 / 树外合成 / 像素变更）以前各抄一份 `if (!$inFrame) scheduleFrame()`；
     * 抄第 4 份时漏掉不报错，只会"改了状态、画面不动"。收在这里，新通道默认就是对的。
     *
     * `markNeedsPaint()` 刻意不接：它是绘制失败后的补位，那时本帧正在跑，
     *   再叫醒一次只会白多一帧。
     */
    private function wakeOutsideFrame(): void
    {
        if (!$this->inFrame) {
            $this->scheduleFrame();
        }
    }

    public function beginFrame(): void
    {
        $this->frameConsumed = $this->frameRequests - $this->frameServed;
        $this->frameServed = $this->frameRequests;
        $this->inFrame = true;
        // 帧前的急账由这一帧消费；帧内再举手的由 `scheduleFrame()` 重新置位
        $this->pendingUrgent = false;

        // 帧开始取一次时钟，帧末算总耗时。不再到 AppShell 里加第二个写入点：
        // 零视口早退等所有出口都经过这里，漏写会被读成"那段时间没发生"。
        $this->blackBoxStartNs = \hrtime(true);
        $this->blackBoxOpen = true;
        ++$this->blackBoxFrame;
        $this->settleSkipAtStart = $this->settleSkipCount;
        $this->paintSkipAtStart = $this->paintSkipCount;
    }

    public function endFrame(): void
    {
        $this->inFrame = false;

        if ($this->blackBoxOpen) {
            $this->blackBoxOpen = false;
            $elapsed = \hrtime(true) - $this->blackBoxStartNs;
            $this->blackBox()->record(
                $this->blackBoxFrame,
                (float) $elapsed / 1_000_000.0,
                0,
                0,
                0,
                $this->settleSkipCount === $this->settleSkipAtStart
                    && $this->paintSkipCount === $this->paintSkipAtStart,
            );
        }
    }

    /** @internal 本帧消费了几笔请求（`>0` 却没干活 ⇒ 有人空喊） */
    public function frameConsumed(): int
    {
        return $this->frameConsumed;
    }

    /** @internal 还欠帧吗 —— `wantsFrame()` 的唯一判据 */
    public function wantsFrame(): bool
    {
        return $this->frameRequests > $this->frameServed;
    }

    /**
     * @internal 欠的是急账吗（等待层给 `0`；否则按帧节奏给帧间隔）。
     *
     * 帧内新增的急账也算 —— 那一帧已画过，确实该再来一帧。
     */
    public function wantsFrameImmediately(): bool
    {
        return $this->pendingUrgent;
    }

    public function frameRequestCount(): int
    {
        return $this->frameRequests;
    }

    /**
     * **本窗已销毁**：不再有帧，于是"归属本窗的异步完成事件"永远不会被派发。
     *
     * 为什么需要这个标记：轮询器与 `curl_multi` 是**进程一份**、完成事件按窗归属
     *   （A184），而关窗只发生在 `EventLoop` 里 —— 没有标记，那些事件会挂在队列里
     *   等一个再也不存在的帧，`inFlight()` 永不为 0 ⇒ 帧时钟永不休息。
     * 清场由持有者**登记在 `onClose()` 上**、在这里同栈跑完：不留给
     *   "存活窗下一次 pump / poll 顺带扫" —— 最后一窗关掉后没有下一帧，条目连同它
     *   钉住的整棵树留到进程退出，丢弃诊断也永远不出。
     *
     * @internal 只有 `EventLoop` → `AppShell` 这条关窗路径会调
     */
    public function close(): void
    {
        $this->closed = true;

        // 先摘再跑：钩子里再登记的（关窗回调里发起的请求）看到 `$closed` 会当场自己生效。
        // 表当场清空 ⇒ 再 close 一次不会再跑第二遍。
        $hooks = $this->closeHooks;
        $this->closeHooks = [];

        foreach ($hooks as $registered) {
            try {
                ($registered['hook'])($this);
            } catch (\Throwable $e) {
                // 一条清场失败不挡其余：关窗还在半路，剩下的条目更需要被清。
                Diagnostics::degraded(
                    'lifecycle/close-hook-failed',
                    '关窗清场回调抛了异常（' . Errors::describe($e) . '）：'
                    . '本窗在共享表里的条目可能没被清掉。',
                );
            }
        }
    }

    /**
     * 登记"本窗关闭时"的清场（`$source` 是登记者身份：同一对象在一份管线上只占一位）。
     *
     * 登记者是**进程级共享表**：表里属于本窗的条目只有它们自己摘得掉，而它们不知道
     *   窗什么时候关（关窗不经过表，只经过 `EventLoop`）。
     * 已关闭 ⇒ **当场跑一次**：登记与关窗可能在同一段代码里（关窗回调里发起的请求），
     *   那时表已清空，晚到的登记必须自己生效，否则条目照样留着。
     * 钩子收本管线当参数 —— 不要在闭包里捕 `$this`，那是给管线自己上一圈引用。
     *
     * @param callable(self): void $hook
     * @internal 只给持有"按窗归属的进程级表"的那几处用
     */
    public function onClose(object $source, callable $hook): void
    {
        // 统一收成闭包：tpc 下只验过闭包调用（数组 callable 直接 `$f()` 未验）。
        if ($this->closed) {
            \Closure::fromCallable($hook)($this);

            return;
        }

        $key = \spl_object_id($source);
        if (isset($this->closeHooks[$key])) {
            // 首次那条继续用：每次 push / submit 都追加一条，会让关闭时跑 N 遍同样的清扫。
            return;
        }

        $this->closeHooks[$key] = ['source' => $source, 'hook' => \Closure::fromCallable($hook)];
    }

    /** @internal 见 {@see self::close()} */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function idleSpinFrames(): int
    {
        return $this->idleSpinFrames;
    }

    /**
     * @internal 空转记账（`Application::frame()` 每帧调一次）
     * 抓"要了帧却连 settle 与 paint 都整段跳过"：某变更点无条件调
     * `scheduleFrame()`（如 `paint()` 里标脏）⇒ 每帧都被要 ⇒ 空转 + 输入饥饿。
     */
    public function noteIdleSpin(bool $idle): void
    {
        $this->idleSpinFrames = $idle ? $this->idleSpinFrames + 1 : 0;
    }

    public function queueMounted(object $state): void
    {
        $this->mounted[] = $state;
    }

    /**
     * 取走本帧挂载的 State 并清空登记表。
     * @return list<object>
     * @internal 由 `Application::frame()` 第 ⑦ 段调（每帧一次，必须调）
     */
    public function takeMounted(): array
    {
        $list = $this->mounted;
        $this->mounted = [];

        return $list;
    }

    /** @internal 夹具用：登记表必须被消费干净（不消费会无限累积） */
    public function mountedCount(): int
    {
        return \count($this->mounted);
    }

    // ─────────────────────────────────────────────────────────────────
    // ②b 动效活跃表（"谁在动"）—— 帧时钟的发现通道
    // ─────────────────────────────────────────────────────────────────

    /**
     * 待入"活跃表"的节点（`State::markDirty()` / 挂载补 tick 登记）。
     * 避免每帧递归整棵树问"有没有人在动"：只访问登记过的在动节点。
     * 登记单元是对象而不是 `Element`（`Core` 不能依赖 `Widget`，依赖方向 lint）。
     */
    private array $activeAnimations = [];

    /**
     * 下一帧做一次全树发现（重建活跃表）。
     * 全树只在"可能有新动画起步"时走：构造（首帧）、悬停目标切换、
     * 结构变化。其余帧只走活跃表。
     */
    private bool $animationScan = false;

    /**
     * @internal 登记"这个节点可能要动"（`State::markDirty()` 调，O(1) 追加）
     * 由 `Element` 自己的标记位去重，这里不查重 —— 队列是"待合并"，
     * 真正的去重在 `Application` 收表时做。
     */
    public function noteActiveAnimation(object $node): void
    {
        $this->activeAnimations[] = $node;
    }

    /**
     * 取走待入表的节点并清空。
     * @return list<object>
     * @internal `AppShell::tickAnimations()` 每帧调（全扫路径也要取走，否则累积）
     */
    public function takeActiveAnimations(): array
    {
        $list = $this->activeAnimations;
        $this->activeAnimations = [];

        return $list;
    }

    public function requestAnimationScan(): void
    {
        $this->animationScan = true;
    }

    public function takeAnimationScan(): bool
    {
        $scan = $this->animationScan;
        $this->animationScan = false;

        return $scan;
    }

    // ─────────────────────────────────────────────────────────────────
    // ②c 约束反馈登记表（"布局后还要再问一句"的节点）
    // ─────────────────────────────────────────────────────────────────

    /**
     * 登记单元是 `object`（`Core` 不能依赖 `Widget`，依赖方向 lint）；真正的
     * 语义在 `Drift\Widget\ConstraintObserver`，`Frame` 侧做 `instanceof` 过滤。
     * 表通常为空（只有 `LayoutBuilder` / 按尺寸分支的容器在里）。
     *
     * @var array<int, object> 键 = `spl_object_id` ⇒ 去重 / 注销 O(1)（保持登记序）
     */
    private array $constraintObservers = [];

    /**
     * @internal 登记（`LayoutBuilderState::initState()` 调）
     * 重复登记会让同一节点被问两次、标两次脏 ⇒ 身份去重。
     */
    public function addConstraintObserver(object $observer): void
    {
        $this->constraintObservers[\spl_object_id($observer)] = $observer;
    }

    /**
     * @internal 注销（`dispose()` 调）。**必须调**：漏了就是"卸载的 State 还被问"，
     * 它一标脏就重建一棵已经不在树里的子树（或直接读空 element）。
     */
    public function removeConstraintObserver(object $observer): void
    {
        unset($this->constraintObservers[\spl_object_id($observer)]);
    }

    /**
     * @return list<object>
     * @internal `Frame` 每帧 layout 之后遍历
     */
    public function constraintObservers(): array
    {
        return \array_values($this->constraintObservers);
    }

    /** @internal 夹具用：登记表必须被注销干净（不泄漏） */
    public function constraintObserverCount(): int
    {
        return \count($this->constraintObservers);
    }

    // ─────────────────────────────────────────────────────────────────
    // ②d 焦点宿主（"能把焦点交给别人"的对象）
    // ─────────────────────────────────────────────────────────────────

    /**
     * 登记单元是 `object`（`Core` 不能依赖 `Widget`，依赖方向 lint）；真语义在
     * `Drift\Widget\Interaction\FocusHost`，`Element` 侧做 `instanceof` —— 与
     * `constraintObservers` 同一形状。
     *
     * 为什么不放 `Element` 的字段：那要"根设一次、子树继承"的传播，而传播有
     *   三个静默缺口（`attach()` 与 `mount()` 的先后、根被自己的 `mount()` 抹掉、
     *   浮层是第二棵根）。记在管线上三个缺口都不存在。
     */
    private ?object $focusHost = null;

    /** @internal `Application::attach()` 调一次 */
    public function setFocusHost(object $host): void
    {
        $this->focusHost = $host;
    }

    /** @internal `Element::requestFocus()` 读 */
    public function focusHost(): ?object
    {
        return $this->focusHost;
    }

    // ─────────────────────────────────────────────────────────────────
    // ②e 图片取源（本窗的异步图片端口；`AppShell::attach()` 从 `AppScope` 绑）
    // ─────────────────────────────────────────────────────────────────

    /** `object` 同 focusHost：Core 不依赖 Rendering，`ImageState` 侧做 `instanceof ImageSource`。 */
    private ?object $imageSource = null;

    /** @internal `AppShell::attach()` 调一次（AppScope 持有 ImageAssets） */
    public function bindImageSource(?object $source): void
    {
        $this->imageSource = $source;
    }

    /** @internal `ImageState` 读 */
    public function imageSource(): ?object
    {
        return $this->imageSource;
    }

    // ─────────────────────────────────────────────────────────────────
    // ②f 定时器宿主（`State::after()` 的落点；`AppShell::attach()` 绑本窗 `PumpHost`）
    // ─────────────────────────────────────────────────────────────────

    /** `object` 同 focusHost：Core 不依赖 Widget，`State::after()` 做 `instanceof TimerHost`。 */
    private ?object $timerHost = null;

    /** @internal `AppShell::attach()` 调一次 */
    public function setTimerHost(?object $host): void
    {
        $this->timerHost = $host;
    }

    /** @internal `State::after()` / `cancelAfter()` 读 */
    public function timerHost(): ?object
    {
        return $this->timerHost;
    }

    // ─────────────────────────────────────────────────────────────────
    // ③ 两个换代序号（`Frame` 的"整段跳过"判据）
    // ─────────────────────────────────────────────────────────────────

    private int $layoutEpoch = 0;

    private int $paintEpoch = 0;

    /**
     * @internal 换过盒（`Element::syncBox()` 经 `$this->pipeline()->bumpLayoutEpoch()`）
     * 盒就地更新时（如滚动偏移推给盒）本帧没 rebuild 也没换盒，
     *   不 bump 就是画面停在旧位置（且不报错）。
     * **不触发绘制**，也**不走滚动偏移**：滚动偏移只改子盒 `offset`，
     * 借这条通道会让 `Frame` 重排整棵树。
     * ★ 换盒不再一律置 `pendingLayout`：非根换盒由 `Element::markLayoutDirtyUp()`
     *   把最近祖先盒标脏、上传到重排边界；根换盒 / 首次建盒才 `noteFullLayout()`。
     */
    public function bumpLayoutEpoch(): void
    {
        ++$this->layoutEpoch;
        // 换盒 ⇒ 新盒没有 size ⇒ 父级要 adopt、命中测试要重算 ⇒ 同样欠一次 settle
        $this->pendingBuild = true;
    }

    /** @internal 结构变化 / 根换盒 / 约束反馈 / 自校验：下一帧从根整树重排 */
    public function noteFullLayout(): void
    {
        $this->pendingLayout = true;
    }

    /**
     * 待局部重排的重排边界（`RenderBox` 登记，`RenderBox::flushDirtyLayout()` 消费）。
     * Core 不依赖 Layout ⇒ 存 `object`，消费侧 `instanceof RenderBox` 过滤。
     *
     * @var array<int, object> 键 = `spl_object_id` ⇒ 登记 / 撤回 O(1)（保持登记序）
     */
    private array $dirtyLayout = [];

    /**
     * @internal 登记一个重排边界；重复登记去重。
     * 上溯规则保证只有"边界"进表（`RenderBox::markNeedsLayout()`）⇒ 表项数 = 脏边界数。
     */
    public function noteLayoutDirty(object $box): void
    {
        $this->dirtyLayout[\spl_object_id($box)] = $box;
    }

    /** @internal 盒被替换：撤掉它之前登记的脏项 */
    public function forgetLayoutDirty(object $box): void
    {
        unset($this->dirtyLayout[\spl_object_id($box)]);
    }

    /** @internal 有没有待局部重排的边界（`Frame` 判"要不要进 layout"） */
    public function hasDirtyLayout(): bool
    {
        return $this->dirtyLayout !== [];
    }

    /**
     * 取走待局部重排的边界并清空（顶层 `layout()` 收口时消费；整树重排同样收口）。
     *
     * @return list<object>
     * @internal
     */
    public function takeDirtyLayout(): array
    {
        $list = \array_values($this->dirtyLayout);
        $this->dirtyLayout = [];

        return $list;
    }

    /** @internal 自上次 layout 以来有没有换盒（`Frame` 判"要不要重排"） */
    public function pendingLayout(): bool
    {
        return $this->pendingLayout;
    }

    /** @internal 本帧要重排时清位：重排期间的新换盒重新置位，留给下一帧 */
    public function clearPendingLayout(): void
    {
        $this->pendingLayout = false;
    }

    /** @internal 自上次 paint 以来主树像素有没有变（`Frame` 判"要不要画"） */
    public function pendingPaint(): bool
    {
        return $this->pendingPaint;
    }

    /**
     * @internal 主树像素变了（`bumpPaintEpoch()` 的置位部分）。
     *
     * 绘制失败时也用它把位补回来 —— 屏幕可能只上了半帧，必须重画。
     */
    public function markNeedsPaint(): void
    {
        $this->pendingPaint = true;
        $this->noteFullDamage();
    }

    /** @internal 画成之后清位 */
    public function clearPendingPaint(): void
    {
        $this->pendingPaint = false;
    }

    /**
     * @internal 树外合成变了（浮层栈 / 应用级叠加）—— 不改主树，但必须重画。
     *
     * 帧外自动叫醒帧时钟：这类变更不经过 `setState`，没有泵会顺带消费它。
     *   帧内不 schedule：本帧的 paint 门控读的就是这一位。
     */
    public function markNeedsComposite(): void
    {
        $this->pendingComposite = true;
        $this->noteFullDamage();
        $this->wakeOutsideFrame();
    }

    /** @internal 写点登记：窗口逻辑坐标下的变化外接框 */
    public function noteDamage(Rect $rect): void
    {
        if ($this->damageFull || $rect->isEmpty()) {
            return;
        }
        $current = $this->damage ?? DamageRegion::empty();
        $this->damage = $current->with($rect);
    }

    /** @internal 本帧是否已登记整帧损伤（布局期跳过逐盒外接框计算） */
    public function damageIsFull(): bool
    {
        return $this->damageFull;
    }

    /** @internal 无法定界的变更（布局、浮层、背景效果）⇒ 整帧重绘 */
    public function noteFullDamage(): void
    {
        $this->damageFull = true;
        $this->damage = null;
    }

    /** @internal 取走本帧累计损伤并清空；写侧未登记时为空，由 `Frame` 决定回退 */
    public function takeDamage(): DamageRegion
    {
        $region = $this->damageFull
            ? DamageRegion::full()
            : ($this->damage ?? DamageRegion::empty());
        $this->damage = null;
        $this->damageFull = false;

        return $region;
    }

    /**
     * @internal `Frame` 定稿本帧损伤区后登记（含整帧退化后的最终值）
     *
     * @param string|null $fullReason 整帧退化原因（`FULL_*` 之一）；局部帧传 `null`（清掉上一帧的原因）
     */
    public function notePaintRegion(DamageRegion $region, ?string $fullReason = null): void
    {
        $this->lastPaintRegion = $region;
        $this->lastPaintFullReason = $fullReason;
    }

    /**
     * @internal 最近一次绘制帧实际使用的损伤区；`null` = 还没画过
     */
    public function lastPaintRegion(): ?DamageRegion
    {
        return $this->lastPaintRegion;
    }

    /**
     * @internal 最近绘制帧整帧退化的原因（`FULL_*` 之一）；`null` = 局部帧或还没画过
     */
    public function lastPaintFullReason(): ?string
    {
        return $this->lastPaintFullReason;
    }

    public function pendingComposite(): bool
    {
        return $this->pendingComposite;
    }

    public function clearPendingComposite(): void
    {
        $this->pendingComposite = false;
    }

    public function layoutEpoch(): int
    {
        return $this->layoutEpoch;
    }

    /**
     * @internal 画面变过（`RenderObject::markPaintChanged()` 是这一笔的唯一入口）
     * 帧外自动叫醒帧时钟：这是"只改像素"的通道，新增此类通道不必再
     * 回头教调度器问新问题。帧内不 schedule：本帧 paint 门控读的就是登记位。
     */
    public function bumpPaintEpoch(): void
    {
        ++$this->paintEpoch;
        $this->pendingPaint = true;
        $this->wakeOutsideFrame();
    }
    public function paintEpoch(): int
    {
        return $this->paintEpoch;
    }

    // ─────────────────────────────────────────────────────────────────
    // ④ 量具（只增不减；消费者是测试 / 探针 / 真机诊断）
    // ─────────────────────────────────────────────────────────────────

    private int $layoutCount = 0;

    private int $paintCount = 0;

    private int $replayCount = 0;

    private int $pairChecks = 0;

    private int $settleRunCount = 0;

    private int $settleSkipCount = 0;

    private int $paintRunCount = 0;

    private int $paintSkipCount = 0;

    /** @internal 量具：`layout()` 累计次数（"滚动不重排"唯一可断言形式） */
    public function bumpLayout(): void
    {
        ++$this->layoutCount;
    }

    public function layoutCount(): int
    {
        return $this->layoutCount;
    }

    // S2 常驻黑匣子：每应用一份，帧内唯一写入点在下面的 begin/endFrame。
    private ?BlackBox $blackBox = null;

    /** 帧开始的 hrtime 刻度；$blackBoxOpen 才是"这一帧 begin 过"的真相 */
    private int $blackBoxStartNs = 0;

    private bool $blackBoxOpen = false;

    /** 黑匣子单调帧号：不用 frameServed（一帧可 +N，会跳号） */
    private int $blackBoxFrame = 0;

    /** 帧开始时的跳过计数：本帧整段跳过就靠这两个差值判 */
    private int $settleSkipAtStart = 0;

    private int $paintSkipAtStart = 0;

    /**
     * 常驻黑匣子。懒建：没有帧跑过的纯单测不必付落盘路径的代价。
     * 文件名带管线对象号 —— 多窗口各写各的，不串（A53）。
     */
    public function blackBox(): BlackBox
    {
        if ($this->blackBox === null) {
            $this->blackBox = new BlackBox(
                BlackBox::DEFAULT_CAPACITY,
                \getcwd() . '/.drift/blackbox-' . \spl_object_id($this) . '.json',
            );
        }

        return $this->blackBox;
    }

    /**
     * 替换黑匣子写点，只给测试与内嵌宿主；`null` = 恢复懒建。
     * 测试用它避开 `getcwd()` 的落盘路径，不改被测的写入时机。
     *
     * @internal
     */
    public function setBlackBox(?BlackBox $box): void
    {
        $this->blackBox = $box;
    }

    /**
     * 绘制事实的观察者；未安装调试器时恒 `null`。
     *
     * Core 不能依赖 Debug：这里只认 PaintObserver，壳按帧把总线的当前 sink 装进来。
     */
    private ?PaintObserver $paintObserver = null;

    /** @internal 壳每帧设置；`null` = 不采集。 */
    public function setPaintObserver(?PaintObserver $observer): void
    {
        $this->paintObserver = $observer;
    }

    /** @internal 量具：层缓存**真画**次数；`$reason` 是层缓存重录原因 */
    public function bumpPaint(object $box, string $reason): void
    {
        ++$this->paintCount;
        $this->paintObserver?->notePaint($box, false, $reason);
    }

    /**
     * 没有层缓存的盒直接画。
     *
     * 不计入 `paintCount`：那个数一直是"层缓存未命中次数"，命中率靠它算；
     * 把每个叶子盒都算进去会让命中率失去意义。
     *
     * @internal
     */
    public function notePaintNode(object $box): void
    {
        $this->paintObserver?->notePaint($box, false, 'direct');
    }

    public function paintCount(): int
    {
        return $this->paintCount;
    }

    /** @internal 量具：层缓存**重放**次数（命中率 = replay / (paint + replay)） */
    public function bumpReplay(object $box): void
    {
        ++$this->replayCount;

        $this->paintObserver?->notePaint($box, true, 'hit');
    }

    public function replayCount(): int
    {
        return $this->replayCount;
    }

    /** @internal 量具：`updateChildren()` 的配对尝试次数（防 O(n²) 回潮） */
    public function bumpPairCheck(): void
    {
        ++$this->pairChecks;
    }

    public function pairChecks(): int
    {
        return $this->pairChecks;
    }

    /** @internal 量具：settle 段**真跑**的帧数 */
    public function bumpSettleRun(): void
    {
        ++$this->settleRunCount;
    }

    public function settleRunCount(): int
    {
        return $this->settleRunCount;
    }

    /** @internal 量具：settle 段**整段跳过**的帧数 */
    public function bumpSettleSkip(): void
    {
        ++$this->settleSkipCount;
    }

    public function settleSkipCount(): int
    {
        return $this->settleSkipCount;
    }

    /** @internal 量具：paint 段**真跑**的帧数 */
    public function bumpPaintRun(): void
    {
        ++$this->paintRunCount;
    }

    public function paintRunCount(): int
    {
        return $this->paintRunCount;
    }

    /** @internal 量具：paint 段**整段跳过**的帧数 */
    public function bumpPaintSkip(): void
    {
        ++$this->paintSkipCount;
    }

    public function paintSkipCount(): int
    {
        return $this->paintSkipCount;
    }

    // ─────────────────────────────────────────────────────────────────
    // ⑤ 约束收敛量具（帧内跑了几轮）
    // ─────────────────────────────────────────────────────────────────

    private int $constraintRounds = 0;

    /**
     * @internal 本帧 `settle → layout` 跑了几轮（稳态 1，约束真变 2）。
     * 自动机制必须可 inspect：只收敛不记账 ⇒ 没人看得出"这帧排了两遍"。
     */
    public function noteConstraintRounds(int $rounds): void
    {
        $this->constraintRounds = $rounds;
    }

    public function constraintRounds(): int
    {
        return $this->constraintRounds;
    }
}
