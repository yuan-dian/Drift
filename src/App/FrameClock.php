<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Errors;
use Drift\Geometry\BoxConstraints;

/**
 * 帧时钟：只出"何时跑下一帧、这一帧花了多久"的策略，**不持有平台资源**，叫醒归平台。
 * nextWaitMs(-1/0/>0) 告诉 Platform::waitEvents() 该等多久，advance() 跑一帧并记间隔/帧耗时。
 * 平台消息泵空闲时后台任务只能等用户消息捎带，故卡顿观测只看"两帧间隔"，且只在按帧节奏等的那轮量。
 * 实例周期由所在显示器的刷新率改写（`setRefreshRate()`），默认 60Hz。
 * @api 组合根不直接用 —— `EventLoop` 每轮问一次
 */
final class FrameClock
{
    /** 默认刷新率（Hz）。 */
    public const float DEFAULT_HZ = 60.0;

    /**
     * 60Hz 默认帧间隔（毫秒）＝ 16.667ms。实例周期用 `setRefreshRate()` 覆盖。
     * ★ 按真实帧率要时间：`SetTimer` 的超时会被系统 tick（~15.6ms）量化，
     *   请求 16 落到 31ms；等待层已换高精度定时器，不必再迁就。
     */
    public const float FRAME_MS = 1000.0 / 60.0;

    /** 明显卡顿阈值：4 帧；随实例周期缩放。 */
    private const float STALL_FRAMES = 4.0;

    /**
     * 冻结阈值：超过它就不是"抖了一下"，是"界面真的停了"。
     * 这一档走 `RECOVERABLE`（dev 弹框中止，release 只写日志），因为是应用有同步调用的确凿证据；
     * 阈值以上到 500ms 只记 `DIAGNOSTIC`（进环形缓冲，随任何一次中止一起落盘 —— 事后取证）。
     */
    public const float FREEZE_MS = 500.0;

    /** 本窗帧周期（毫秒），由刷新率换算。 */
    private float $periodMs = self::FRAME_MS;

    /** 未跑帧的轮次里积累的原生模态挂起时长（毫秒），下次 advance 扣掉后清零 */
    private float $suspendedMs = 0.0;

    /** 上一帧的时间戳（`null` = 还没跑过帧） */
    private ?float $lastTs = null;

    /**
     * 上一轮 `nextWaitMs()` 给出的等待时长（`null` = 没问过）。
     * 只服务一件事：判断**这一轮的间隔值不值得看**（见 `advance()`）。
     */
    private ?float $lastWaitMs = null;

    /**
     * 下一帧的目标时刻（单调毫秒；`null` = 没在按节奏跑）。
     * ★ 按**绝对时刻**排程，不是每帧从"现在"再睡一帧：等待有 ~0.5–1ms 唤醒
     *   延迟，相对排程会把它逐帧叠成固定偏差（实测 16.67ms 请求跑出 18ms）。
     */
    private ?float $nextFrameAt = null;

    /** 卡顿次数与最差间隔 —— devtools / 自检的观测面 */
    private int $stalls = 0;

    private float $worstGapMs = 0.0;

    /** 未到帧点的轮次记下原生模态挂起时长（毫秒），下次 advance 扣除后清零。 */
    public function noteSuspended(float $milliseconds): void
    {
        if (\is_finite($milliseconds) && $milliseconds > 0.0) {
            $this->suspendedMs += $milliseconds;
        }
    }

    /**
     * 跑一帧并记账，**不碰任何平台资源**。
     *
     * @param float $timestampMs 平台注入的单调毫秒（`Platform::now()`）
     */
    public function advance(FrameDriver $app, float $timestampMs, BoxConstraints $constraints): void
    {
        // 模态挂起先扣再比：不剔就会"弹一次框报一次卡顿"；只对模态生效，慢帧照样报。
        $suspended = $this->suspendedMs;
        $this->suspendedMs = 0.0;
        // 只在"上一轮是按帧节奏等的"时候量间隔：`-1`（无限等）与 `> periodMs`（定时器）都不算卡。
        $waited = $this->lastWaitMs;
        if ($waited !== null && $waited >= 0.0 && $waited <= $this->periodMs && $this->lastTs !== null) {
            $gap = \max(0.0, $timestampMs - $this->lastTs - $suspended);
            if ($gap > $this->stallThresholdMs()) {
                $this->observe($gap);
            }
        }

        $this->lastTs = $timestampMs;

        // 到期才推进目标；落后超过一帧就重新对齐（不回补一串帧）
        if ($this->nextFrameAt !== null && $timestampMs >= $this->nextFrameAt) {
            $this->nextFrameAt += $this->periodMs;
            if ($timestampMs - $this->nextFrameAt >= $this->periodMs) {
                $this->nextFrameAt = $timestampMs + $this->periodMs;
            }
        }

        // 帧耗时在这里量：应用只收一个数字（不自己读钟）。一对 `hrtime` 约 60ns，可忽略。
        $startedNs = \hrtime(true);
        $app->setFrameBudgetMs($this->periodMs);
        $app->frame($timestampMs, $constraints);
        $app->noteFrameCost((float) (\hrtime(true) - $startedNs) / 1e6);
    }

    /**
     * 跟随窗口所在显示器的刷新率（Hz）；`null` / 非法值回退 60Hz。
     * 周期变化时清掉旧相位，下一帧按新周期重新起算（避免切屏瞬间挤出一帧）。
     */
    public function setRefreshRate(?float $hz): void
    {
        $periodMs = self::periodMsFor($hz);
        if (\abs($periodMs - $this->periodMs) < 1e-9) {
            return;
        }
        $this->periodMs = $periodMs;
        $this->nextFrameAt = null;
        $this->lastWaitMs = null;
    }

    /** @internal 刷新率 → 周期（1–1000Hz 之外或非法值回退 60Hz） */
    public static function periodMsFor(?float $hz): float
    {
        if ($hz === null || !\is_finite($hz) || $hz < 1.0 || $hz > 1000.0) {
            return self::FRAME_MS;
        }

        return 1000.0 / $hz;
    }

    /** 这一轮该跑帧吗：急账不等周期；节奏帧必须有欠账且到点（没欠账的旧相位不算）。 */
    public function shouldAdvance(FrameDriver $app, float $nowMs): bool
    {
        if ($app->needsFrameImmediately()) {
            return true;
        }

        return $app->wantsFrame()
            && $this->nextFrameAt !== null
            && $nowMs >= $this->nextFrameAt;
    }

    /**
     * 下一轮**该等多久**（毫秒）—— 三态，与 `Platform::waitEvents()` 同一表示：
     * `< 0` 无限等（无动画/定时器/异步在途/欠账），`0` 尽快跑帧（有一笔立刻要画的欠账），
     * `> 0` 等到点（按帧节奏，或等最早定时器）。
     * ★ `0` 与 `> 0` 的分界不是"有没有活"，而是"**这笔活是不是只欠一次**"：
     *   `0` 意味着"能跑多快跑多快"——本仓没有 vsync，会空转到 300fps 烧 CPU。
     */
    public function nextWaitMs(FrameDriver $app, float $nowMs): float
    {
        $pending = $app->wantsFrame();
        $due = $app->nextDeadlineMs();

        // 没欠账就没有节奏相位：留着旧 nextFrameAt 会让下一轮定时器唤醒误判"到期"。
        if (!$pending) {
            $this->nextFrameAt = null;
        }

        // 真的没事 —— 既没有欠账、也没有定时器在等
        if (!$pending && $due === null) {
            return $this->lastWaitMs = -1.0;
        }

        // ① 欠账：**一次性**的给 `0`（马上去跑），**按节奏**的等到下一帧目标时刻。
        //    分界不是"有没有活"，而是"这笔活是不是只欠一次"。
        $wait = \PHP_FLOAT_MAX;
        if ($pending) {
            if ($app->needsFrameImmediately()) {
                $wait = 0.0;
            } else {
                $this->nextFrameAt ??= $nowMs + $this->periodMs;
                $wait = \max(0.0, $this->nextFrameAt - $nowMs);
            }
        }

        // ② 定时器：到点才醒（可能比帧节奏近得多，也可能远得多）。
        //    定时器回答"什么时候才要"，故与 ① 取较早者，而不是并进"要帧"。
        if ($due !== null) {
            $until = $due - $nowMs;
            if ($until < 0.0) {
                $until = 0.0;   // 已经过期 ⇒ 下一轮立刻跑
            }
            if ($until < $wait) {
                $wait = $until;
            }
        }

        // 浮点归一：整帧的等待值精确等于周期（`目标 - 现在` 会引入 1 ulp 误差）
        if ($wait > 0.0 && \abs($wait - $this->periodMs) < 1e-9) {
            $wait = $this->periodMs;
        }

        return $this->lastWaitMs = $wait;
    }

    private function stallThresholdMs(): float
    {
        return $this->periodMs * self::STALL_FRAMES;
    }

    /** @internal devtools / 自检：间隔超阈值的次数 */
    public function stallCount(): int
    {
        return $this->stalls;
    }

    /** @internal devtools / 自检：观测到的最差两帧间隔（毫秒；0 = 从未卡顿） */
    public function worstGapMs(): float
    {
        return $this->worstGapMs;
    }

    /**
     * 记录一次卡顿。间隔来自 `Platform::now()`（µs 级，**真实耗时**，不是"量级"）。
     */
    private function observe(float $gap): void
    {
        $this->stalls++;

        if ($gap > $this->worstGapMs) {
            $this->worstGapMs = $gap;
        }

        Errors::report(
            \sprintf(
                '帧时钟：两帧间隔 %.0fms（阈值 %.0fms）—— 上一帧里有阻塞调用'
                . '（同步 IO / 重计算 / 忘了走 TaskHost？）',
                $gap,
                $this->stallThresholdMs(),
            ),
            $gap >= self::FREEZE_MS ? Errors::RECOVERABLE : Errors::DIAGNOSTIC,
        );
    }
}
