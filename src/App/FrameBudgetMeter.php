<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Errors;

/**
 * 帧预算与耗时记账（一个窗口一份）：最近一帧 / 最差一帧 / 连续超预算判定。
 *
 * ★ 量坏了（NaN / 负值）不立超预算：一次坏样本会把语义推送白白节流几帧。
 * ★ 只在刚立起来的那一帧报诊断：每帧报一次会把只有 100 条的环形缓冲刷满。
 *
 * @internal 由 `AppShell` 持有
 */
final class FrameBudgetMeter
{
    /** 连续超预算的帧数（0 = 本帧在预算内） */
    private int $overBudgetStreak = 0;

    /** 是否处于"超预算"状态（连续 {@see Application::OVER_BUDGET_FRAMES} 帧超了 ⇒ true） */
    private bool $overBudget = false;

    /** 当前帧周期（毫秒；预算 / 诊断随刷新率缩放，默认 60Hz） */
    private float $frameBudgetMs = Application::BUDGET_MS;

    /** 最近一帧的耗时（毫秒；0 = 还没量过） */
    private float $frameCostMs = 0.0;

    /** 观测到的最差一帧（毫秒） */
    private float $worstFrameMs = 0.0;

    /** 当前帧预算（毫秒）：帧时钟按刷新率写入，直调默认 60Hz。 */
    public function setBudgetMs(float $budgetMs): void
    {
        if (\is_finite($budgetMs) && $budgetMs > 0.0) {
            $this->frameBudgetMs = $budgetMs;
        }
    }

    public function budgetMs(): float
    {
        return $this->frameBudgetMs;
    }

    /** 最近一帧耗时（毫秒） */
    public function costMs(): float
    {
        return $this->frameCostMs;
    }

    /** 观测到的最差一帧（毫秒） */
    public function worstMs(): float
    {
        return $this->worstFrameMs;
    }

    public function isOverBudget(): bool
    {
        return $this->overBudget;
    }

    /** 记一次帧耗时（诊断 / 语义推送节流的输入） */
    public function noteFrameCost(float $milliseconds): void
    {
        // 量坏了（NaN / 负值）⇒ 不立超预算：一次坏样本会把语义推送白白节流几帧。
        if (!\is_finite($milliseconds) || $milliseconds < 0.0) {
            return;
        }

        $this->frameCostMs = $milliseconds;
        if ($milliseconds > $this->worstFrameMs) {
            $this->worstFrameMs = $milliseconds;
        }

        if ($milliseconds <= $this->frameBudgetMs) {
            $this->overBudgetStreak = 0;
            $this->overBudget = false;

            return;
        }

        $this->overBudgetStreak++;
        $this->overBudget = $this->overBudgetStreak >= Application::OVER_BUDGET_FRAMES;

        // 只在刚立起来的那一帧报：每帧报一次会把只有 100 条的环形缓冲刷满。
        if ($this->overBudgetStreak === Application::OVER_BUDGET_FRAMES) {
            Errors::report(\sprintf(
                '连续 %d 帧超过 %.1fms 预算（本帧 %.1fms，最差 %.1fms）'
                    . ' ⇒ 语义推送降到每 4 帧一次（焦点变化仍立即推）。'
                    . "\n" . '耗时预算分组：%s —— 超了先砍语义推送，layout / paint / present 永不砍（`06` §3.3）。'
                    . "\n" . '修法：① 打开分段计时看哪一段超了；'
                    . '② 检查本帧是否 rebuild 了整棵子树（动画应该用 setCompose 而不是 markDirty）。',
                Application::OVER_BUDGET_FRAMES,
                $this->frameBudgetMs,
                $milliseconds,
                $this->worstFrameMs,
                self::stageBudgetText($this->frameBudgetMs),
            ), Errors::DIAGNOSTIC);
        }
    }

    /** 耗时预算分组拼成一行（诊断文案用；60Hz 基表按当前周期缩放） */
    private static function stageBudgetText(float $budgetMs): string
    {
        $scale = $budgetMs / Application::BUDGET_MS;
        $parts = [];
        foreach (Application::STAGE_BUDGET_MS as $name => $ms) {
            $parts[] = \sprintf('%s %.1f', (string) $name, $ms * $scale);
        }

        return \implode(' / ', $parts);
    }
}
