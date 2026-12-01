<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Core\Pipeline;
use Drift\Debug\Session\Recorder;
use Drift\Rendering\Canvas;
use Drift\Rendering\ColorToken;
use Drift\Rendering\Paint;
use Drift\Widget\Element;

/**
 * 调试装饰域：高亮描边、检查器叠加、帧出口快照、录制器绑定。
 *
 * ★ 这一层**绕开 `setState`**：树没变、浮层没变时 `Frame::run()` 会整帧跳过绘制，
 *   所以"设了但屏幕上什么都没有"是这个域最典型的静默失败（A51）。每个写入口因此
 *   都排一帧，并共用同一个失效信号 `$version`；帧末按"真的上屏了吗"记账，没上屏
 *   就留到下一帧重试。
 * ★ 两种"要重画"不是一回事，别合并：`$onDemand` 是"树没变也要画一遍"（画面通道
 *   补第一张图，画成即清），`$version` 是"叠加层自己的内容变了"（装 / 摘 / 开关 /
 *   选中）。合并之后"这一帧是谁要的"又变回一句猜。
 * ★ 壳只给时机：内容画完、快照拍完、`endFrame()` 之前。画什么、什么颜色全在
 *   `devtools/`（A72 的位置划界），所以叠加层是闭包而不是接口 —— `src` 不得引用
 *   `Drift\DevTools\`。
 *
 * @internal
 */
final class DebugRuntime
{
    /** 要描边的元素（`null` = 没有）。存 `Element` 不存节点号：号是调试层的词汇，壳读不懂。 */
    private ?Element $highlight = null;

    /** 上一次真的画上屏的描边目标（与 `InteractionRuntime::$paintedRing` 同一口径、同一类记账） */
    private ?Element $paintedHighlight = null;

    /**
     * 拾取模式是否开着。只影响 HUD 的一个标记：不改结构、不参与判据。
     *
     * ★ 真相在宿主（`LiveTicker::$pickArmed`）；这里只是让屏幕能说出来。
     */
    private bool $pickArmed = false;

    /**
     * 这个窗口的录制器（`null` = 没在录）。
     *
     * ★ 录制器**属于窗口**而不是进程：一个进程可以有两个窗口，一份录制器同时收两个
     *   窗口的帧就是串证据（节点表混进别人的节点、帧号被别人的帧推走、指纹跟着变）。
     *   存这里而不是每次问静态的"当前录制器"：静态那个在帧外没有窗口上下文。
     */
    private ?Recorder $recorder = null;

    /**
     * 帧出口观察者（`null` = 没人看）。在 `afterPaint` 最末调用，画布尚有效。
     *
     * ★ 存在的唯一理由是"给画面一个出口"：像素只有这一刻拿得到（`endFrame()` 之后
     *   画布就被释放了）。它**不参与任何决策** —— 不标脏、不请求帧、不改
     *   `paintRequested`，所以挂上它对被测对象零影响。
     *
     * @var null|\Closure(Canvas, int): void
     */
    private ?\Closure $frameObserver = null;

    /**
     * 叠加层的绘制闭包（`null` = 没装）。装它的是 devtools，而 `src` 不得引用
     * `Drift\DevTools\`（结构断言）—— 闭包是唯一不需要 `src` 认识对方类型的注入形状。
     *
     * @var null|\Closure(Canvas): bool 返回"这一帧画了东西吗"，壳只拿它记账
     */
    private ?\Closure $painter = null;

    /**
     * 叠加层的"该重画"版本号（`++` 于装 / 摘与显式请求）。
     *
     * ★ 为什么是版本号而不是比对闭包：闭包是同一个对象，策略层内部换了开关
     *   （`inspect --on=bounds`）它也没变。A51 的坑是"设了但屏幕上什么都没有" ——
     *   叠加层绕过了 `setState`，`Frame::run()` 的三条判据一条都不动，不给它一条
     *   自己的失效信号，整帧就被跳过。
     */
    private int $version = 0;

    /** 上一次真的上屏的叠加层版本 */
    private int $paintedVersion = 0;

    /**
     * 有人要一张图，但树没变 ⇒ 这一帧本来会整段跳过绘制（`Frame::run()` 的快路）。
     * 置上它，下一帧强制画一次，画完就清。
     *
     * ★ 与"环形重绘"不同：它是**一次性**的，且只由观察者触发。没有它的话，
     *   一个已经静止的应用永远拍不到第一张图 —— 画面通道对"起来就不动的窗口"
     *   完全失效，而那恰好是最常见的观察场景。
     */
    private bool $onDemand = false;

    public function __construct(
        private readonly ApplicationHost $app,
        private readonly Pipeline $pipeline,
    ) {
    }

    /**
     * 绑定 / 解绑这个窗口的录制器（`null` = 解绑）。
     *
     * ★ 只改"这个窗口归谁记账"，不动 `Recorder::current()`：帧内的当前录制器由
     *   门面压栈决定，帧外那个是进程默认值。两件事混在一起写，就会出现"绑定顺手
     *   改全局"的副作用 —— 那等于把"录制器属于窗口"又变回进程单例。
     */
    public function setRecorder(?Recorder $recorder): void
    {
        $this->recorder = $recorder;
    }

    /** 这个窗口**绑定**的录制器（不走"借无主的"那条兜底）。 */
    public function boundRecorder(): ?Recorder
    {
        return $this->recorder;
    }

    /**
     * 这一帧该用哪一份录制器（`null` = 这一帧不录）。
     *
     * 自己的优先；没有自己的就只能借**无主**的那一份（测试 / bench 手工装的）。
     * 有主的一律不借：那是另一个窗口的证据，借到了就是静默串证据。
     */
    public function frameRecorder(): ?Recorder
    {
        return $this->recorder ?? Recorder::unowned();
    }

    /**
     * 设置叠加层的描边目标（`null` = 清除）。
     *
     * ★ 只改"下一帧画什么"：不标脏、不重建、不重排。高亮不是状态变更，它不该让
     *   settle 跑一遍 —— 想让它上屏靠的是 `paintRequested`，不是 `setState()`。
     * ★ 同值早退 + 排一帧：高亮恰恰发生在"页面已经稳定、没人会再标脏"的时候。
     */
    public function setHighlight(?Element $element): void
    {
        if ($this->highlight === $element) {
            return;
        }

        $this->highlight = $element;
        $this->pipeline->scheduleFrame();
    }

    /** 拾取模式开 / 关。与高亮同一条纪律：不排帧，HUD 上的 `PICK` 要等下次输入才出现。 */
    public function setPickArmed(bool $armed): void
    {
        if ($this->pickArmed === $armed) {
            return;
        }

        $this->pickArmed = $armed;
        $this->pipeline->scheduleFrame();
    }

    public function pickArmed(): bool
    {
        return $this->pickArmed;
    }

    /**
     * 装 / 摘检查器叠加层（`null` = 摘）。
     *
     * ★ 装摘都**请求一帧**：叠加层绕过 `setState`，树与浮层都没变时整帧跳过，
     *   表现就是"装了但屏幕上什么都没有"（A51 的原坑）。
     */
    public function setPainter(?\Closure $painter): void
    {
        $this->painter = $painter;
        ++$this->version;
        $this->pipeline->scheduleFrame();
    }

    /**
     * 叠加层的输入变了（开关、选中），要再画一帧。
     *
     * ★ 与 {@see self::requestOnDemandPaint()} 分工：那是画面通道"补第一张图"的
     *   一次性请求，语义是"树没变也画一遍"；这里是"叠加层自己该重画了"。
     * ★ 没装时早退：版本号空涨会让 `paintRequested` 恒真，把静止的应用打回满帧。
     */
    public function requestRepaint(): void
    {
        if ($this->painter === null) {
            return;
        }

        ++$this->version;
        $this->pipeline->scheduleFrame();
    }

    /**
     * 请求画一帧（一次性）。给画面通道在"应用已经静止"时补上第一张图。
     *
     * ★ 不打破"观察不改变被测对象"：它不改树、不改布局、不产生任何证据，只让本来
     *   就存在的这一帧真的走一遍绘制。帧**号**会 +1，所以调用方必须在取到图之后
     *   重新读帧号，不能拿调用前的号去配对。
     */
    public function requestOnDemandPaint(): void
    {
        $this->onDemand = true;
    }

    public function onDemandPaint(): bool
    {
        return $this->onDemand;
    }

    /**
     * 跑帧前取的叠加目标。
     *
     * ★ 判据 / 绘制 / 记账三处必须用**同一份**：传两个裸参数时早晚有人只改一处，
     *   表现是"画的是新目标、记的是旧目标"⇒ 每帧都判定没上屏，空转。
     */
    public function target(): DebugOverlayTarget
    {
        return new DebugOverlayTarget($this->highlight, $this->version);
    }

    /** 这份目标还没上屏吗（本帧要不要画）。`null` ⇒ 用当前状态（帧末问"还欠不欠一帧"）。 */
    public function paintPending(?DebugOverlayTarget $target = null): bool
    {
        $target ??= $this->target();

        return $this->onDemand
            || $target->highlight !== $this->paintedHighlight
            || $target->version !== $this->paintedVersion;
    }

    /** 真的上屏了才记账：跳过或 paint 抛异常 ⇒ 不记账 ⇒ 下一帧继续请求。 */
    public function markPainted(DebugOverlayTarget $target): void
    {
        $this->paintedHighlight = $target->highlight;
        $this->paintedVersion = $target->version;
        // 一次性：画成就清。留着不清就成了"每帧都强制重画"，静止的应用空转烧 CPU。
        $this->onDemand = false;
    }

    /**
     * 挂 / 摘帧出口观察者（`null` = 摘）。
     *
     * ★ 不写 `paintRequested`：观察者多一个，帧就该多画一帧 —— 那会让"打开调试视图"
     *   改变应用的帧节奏，而这套系统所有证据都建立在"观察不改变被测对象"上。
     */
    public function setFrameObserver(?\Closure $observer): void
    {
        $this->frameObserver = $observer;
    }

    /**
     * 帧出口的快照：`endFrame()` 之前**唯一**能取像素的时刻（画布随后被释放）。
     *
     * 调用方保证它落在任何调试标记之前：快照回答"应用长什么样"，不回答"调试器
     * 刚才点了谁"（A81）。帧号取录制器的号而不是 `frameSerial` —— 观察者要拿它去
     * 和 `boxes?frame=N` 配对，两个计数器各走一条线，混用就是"图与框差一帧"。
     */
    public function capture(Canvas $canvas): void
    {
        if ($this->frameObserver === null) {
            return;
        }

        ($this->frameObserver)($canvas, $this->recorder?->frameId() ?? 0);
    }

    /**
     * 调试叠加：检查器层（填充）+ 高亮（描边），**只上屏、不进快照**。
     *
     * 检查器层先画：它是填充，高亮是描边，描边压在上面才看得见"选中的是哪个"；
     * 反过来 2px 主框会被色块盖住。整体压在所有内容之上，也包括焦点环 —— 旧顺序是
     * "更短暂、更该立刻看见的在上"，与快照纪律冲突后按"当前调试目标优先"取舍，
     * 这是有意的，不是漏改。
     *
     * ★ 高亮**不改结构**：不标脏、不重建、不重排，只在已画好的画布上多一圈描边，
     *   所以它进不了 `Digest::ofFrame()`（`rebuilt` / `causes` / `stages` / `skip`
     *   都不该变），"高亮真的上了屏"只能由像素或这笔记账来证明。
     *
     * @return list<string> 真的画了哪几层（`inspect` / `highlight`），由壳写进 devFacts
     */
    public function paint(Canvas $canvas, DebugOverlayTarget $target): array
    {
        $drew = [];

        // 它自己回答画没画（可能开着但一个盒都不在视口里），这里不替它猜 ——
        // 一层一个布尔，正是 A51 说的"别再各加一组字段"。
        if ($this->painter !== null && ($this->painter)($canvas) === true) {
            $drew[] = 'inspect';
        }

        $highlight = $target->highlight;

        if ($highlight !== null) {
            $box = $highlight->effectiveBox();
            // 已卸载 / 没有尺寸 ⇒ 这一帧画不出来。**不报**：让"上屏"停在上一次成功
            // 那一帧，读者才分得清"请求了"与"上屏了"。
            if ($box !== null && $box->hasSize()) {
                $box->paintOutline(
                    $canvas,
                    Paint::stroke($this->app->theme()->color(ColorToken::Warning), 2.0),
                );
                $drew[] = 'highlight';
            }
        }

        return $drew;
    }
}

/**
 * 一帧的调试叠加目标：描谁 + 哪个版本。
 *
 * ★ 两个字段必须一起走：判据比的是它、画的是它、记账记的也是它。拆成两个裸参数
 *   传三处，就是"某天只改了其中一处"的温床。
 *
 * @internal 见 {@see DebugRuntime::target()}
 */
final readonly class DebugOverlayTarget
{
    public function __construct(
        public ?Element $highlight,
        public int $version,
    ) {
    }
}
