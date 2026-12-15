<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Rendering\AnimatedValue;
use Drift\Rendering\Modifier;

/**
 * 会**追目标**的代理盒：`setMods()` 收到的声明是目标，每帧把当前值插过去。
 *
 * ```text
 * setMods(padding 16) ──▶ 记 from = 当前值，起一条 0..1 的斜坡
 * 每帧 tickAnimations() ──▶ mods = Modifier::lerp(from, target, t)
 * ```
 *
 * ★★ **动画住盒里，不住 `State` 里**（A114）：`AppShell::tickElement()` 每帧对每个盒
 *   调 `tickAnimations()`（hover / press 那两条斜坡早就这么走）⇒ 不需要 State、
 *   不需要重建，也就不存在"`build()` 该交当前值还是目标值"那个坑。
 * ★ 斜坡是一条 0..1 的进度，**不是每字段一条曲线**：共用一个 `t`，字段才会同时到位；
 *   各走各的指数曲线会让"边距先到、颜色后到"。
 * ★ **首次挂载不播**（没有 `from` 就落目标）；**没有可插值的差就不起斜坡**（只改了
 *   `disabled` / `clip` 这类意图字段时 t=0 已等于目标 ⇒ 起斜坡就是白转一秒 + 空闲空转）。
 *
 * @api 由 `AnimatedBox` 产出，应用不直接 new
 */
final class RenderAnimatedProxy extends RenderProxyBox
{
    /**
     * 隐式动画的节律（毫秒）：每过这么久，离目标的**剩余距离**减半。
     *
     * ★ `AnimatedOpacity` **引用**这个数，不抄一份 —— 隐式动画只有一条节奏，两个数会
     *   漂成"这个控件比那个慢一点"，而那种漂移不报错、也没人去查。
     * ★ 不是 `AnimatedValue` 的默认 55：55 是给跟手的滚动 / 淡出定的，用在隐式动画上
     *   1.0 → 0.25 只要 0.37s、前 100ms 走完 2/3，肉眼读成"一帧跳过去"（真机反馈）；
     *   150ms ⇒ 约 0.93s，前 450ms 是看得清的主体。
     */
    public const float HALF_LIFE_MS = 150.0;

    /** 声明（目标）。`mods()` 是**当前值**，两者在斜坡上不同 */
    private ?Modifier $target = null;

    /** 斜坡起点 = 改目标那一刻的当前值 */
    private ?Modifier $rampFrom = null;

    /** 进度 0..1；`null` = 没有斜坡 */
    private ?AnimatedValue $ramp = null;

    public function setMods(Modifier $mods): void
    {
        // 首次 / 没有当前值 ⇒ 直接落，不起斜坡
        $current = $this->mods();
        if ($this->target === null || $current === null) {
            $this->target = $mods;
            parent::setMods($mods);

            return;
        }

        // 目标没变 ⇒ 让斜坡继续（重建不该把动画打回起点）
        if ($this->target->equals($mods)) {
            return;
        }

        $this->target = $mods;

        // t=0 的口径："可插值的留在原地，不可插值的立刻生效"。它若已经等于目标
        //   ⇒ 这一趟没有可插值的差 ⇒ 不起斜坡。
        $start = Modifier::lerp($current, $mods, 0.0);
        if ($start->equals($mods)) {
            $this->ramp = null;
            $this->rampFrom = null;
            parent::setMods($mods);

            return;
        }

        $this->rampFrom = $current;
        $this->ramp = new AnimatedValue(0.0, self::HALF_LIFE_MS);
        $this->bindAnimationOwner($this->ramp);
        $this->ramp->toward(1.0);
        parent::setMods($start);

        // ★★ 本方法在 **settle 期间**跑，而 `tickAnimations()` 在 settle **之前**
        //   已经跑过 ⇒ 不排下一帧就永远没人 tick 这条斜坡（现象：改了修饰，
        //   画面一动不动，且不报错）。`toward()` 已把宿主节点登记进活跃表
        //   （`bindAnimationOwner`），下一帧直接走表找到我们（不再全扫）。
        $this->pipeline()->scheduleNextFrame();
    }

    public function tickAnimations(float $timestampMs): bool
    {
        // hover / press 也在本盒上，不短路
        $busy = parent::tickAnimations($timestampMs);

        $ramp = $this->ramp;
        $from = $this->rampFrom;
        $to = $this->target;
        if ($ramp === null || $from === null || $to === null) {
            return $busy;
        }

        $before = $ramp->value();
        $more = $ramp->tick($timestampMs);
        $t = $ramp->value();

        // ★ 判"值变了"而不是"`tick()` 返回 true"：收口那帧返回 false，但值恰好
        //   落到 1.0 —— 那一帧必须写进盒，否则画面停在 0.99。
        if ($t !== $before) {
            parent::setMods(Modifier::lerp($from, $to, $t));
        }

        if (!$more) {
            $this->ramp = null;
            $this->rampFrom = null;
        }

        return $more || $busy;
    }

    public function isConfigurationFree(): bool
    {
        return true;
    }
}
