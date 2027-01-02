<?php
declare(strict_types=1);

namespace Drift\DevTools\Inspect;

use Drift\App\Application;
use Drift\Core\Pipeline;
use Drift\DevTools\Debug\Recorder;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;
use Drift\Rendering\Canvas;
use Drift\Rendering\ColorToken;
use Drift\Rendering\Paint;
use Drift\Text\Paragraph;
use Drift\Text\TextMetricsProvider;
use Drift\Text\TextRole;
use Drift\Theme\ThemeData;

/**
 * 性能 HUD：一帧耗时账 + 最近一次绘制帧的损伤区摘要（**不依赖选中节点**）。
 *
 * ## 为什么不是 FPS
 *
 * 事件驱动的帧循环在静止时不画帧；live attach 的 `waitHintMs` 又会按 25ms 叫醒
 * 主循环（帧号照涨）。拿帧号/时间戳算 FPS，静止应用会显示一个被调试桥制造出来的
 * 假数字。能跨形态比较的只有帧**成本**：最近 `WINDOW` 帧的均值/最差值，落到
 * 实际帧预算上（默认 60fps 的 `Application::BUDGET_MS`；`Inspector` 传
 * `Application::frameBudgetMs()`，随窗口所在显示器的刷新率变化）。
 *
 * ## 为什么预算不能写死 16.7ms
 *
 * `FrameClock::advance()` 把当前周期写进 `FrameBudgetMeter`（120Hz=8.3ms、30Hz=33.3ms），
 * 判超预算也按它。HUD 若固定用 `BUDGET_MS`，高刷屏少报、低刷屏多报 —— 同一批帧
 * 在 HUD 与诊断里得出两个结论。
 *
 * ## 数据与绘制只有一份
 *
 * `values()` 既喂 `paint()`，也喂 `inspect` 回执里的 `perf` 字段 —— 与 `Hud` 同一
 * 条纪律：判据拿回执与 `Recorder` / `Pipeline::lastPaintRegion()` 逐值对，不另算。
 *
 * ## 位置
 *
 * 固定在右上角（与右下角的选中 HUD 错开），宽度超过 `MAX_LINE` 换行；面板不参与
 * 命中测试（叠加层在 `DebugRuntime` 里，只上屏不进输入链）。
 *
 * @internal 叠加层绘制细节；`src` 不认识它
 */
final class PerfHud
{
    /** 耗时统计窗口：最近这么多帧（Recorder 环再长也只取尾部） */
    public const int WINDOW = 60;

    private const float PAD_X = 8.0;

    private const float PAD_Y = 6.0;

    private const float GAP = 2.0;

    private const float MARGIN = 12.0;

    private const float MAX_LINE = 380.0;

    /**
     * 这一帧性能 HUD 要展示的数值。
     *
     * `damage` = `null` 表示还没画过帧 / 没采集；否则是 `Frame` 定稿后的最终损伤区
     * （`full=true` 时整屏，`rects` 为空）。`stage` 沿用 `Hud::stageText()` 的渲染段
     * 口径，不另造一套阶段名。`$budgetMs` 由调用方给实际帧预算（`Application::frameBudgetMs()`），
     * 缺省/非法回退 60fps 的 `Application::BUDGET_MS`。`$fullReason` 是整帧退化原因
     * （`Pipeline::FULL_*`），只在 `$damage` 为整幅时进回执（局部帧不带原因）。
     *
     * @return array{
     *     frame: int,
     *     window: int,
     *     avgMs: float,
     *     worstMs: float,
     *     worstFrame: int,
     *     overBudget: int,
     *     budgetMs: float,
     *     rebuilt: int,
     *     stage: string|null,
     *     damage: null|array{full: bool, rects: list<array{x: float, y: float, w: float, h: float}>},
     *     fullReason: string|null,
     * }
     */
    public static function values(
        Recorder $recorder,
        ?DamageRegion $damage,
        float $budgetMs = Application::BUDGET_MS,
        ?string $fullReason = null,
    ): array {
        if (!\is_finite($budgetMs) || $budgetMs <= 0.0) {
            $budgetMs = Application::BUDGET_MS;   // 坏值不把每帧都判成超预算
        }
        $frames = \array_slice(\array_values($recorder->frames()), -self::WINDOW);
        $count = \count($frames);
        $sum = 0.0;
        $worst = 0.0;
        $worstFrame = 0;
        $overBudget = 0;
        foreach ($frames as $record) {
            $sum += $record->costMs;
            if ($worstFrame === 0 || $record->costMs > $worst) {
                $worst = $record->costMs;
                $worstFrame = $record->id;
            }
            if ($record->costMs > $budgetMs) {
                ++$overBudget;
            }
        }

        $last = $count > 0 ? $frames[$count - 1] : null;
        $damageShape = null;
        if ($damage !== null) {
            $rects = [];
            foreach ($damage->rects as $rect) {
                if ($rect->isEmpty()) {
                    continue;
                }
                $rects[] = [
                    'x' => $rect->left,
                    'y' => $rect->top,
                    'w' => $rect->width,
                    'h' => $rect->height,
                ];
            }
            $damageShape = ['full' => $damage->isFull(), 'rects' => $rects];
        }

        // 原因只在整幅损伤时成立：局部帧即便调用方传了也丢掉（防错配）
        $reason = $damage !== null && $damage->isFull() ? $fullReason : null;

        return [
            'frame' => $recorder->lastFrameId(),
            'window' => $count,
            'avgMs' => $count > 0 ? \round($sum / $count, 4) : 0.0,
            'worstMs' => $worst,
            'worstFrame' => $worstFrame,
            'overBudget' => $overBudget,
            'budgetMs' => $budgetMs,
            'rebuilt' => $last === null ? 0 : \count($last->rebuilt),
            'stage' => $last === null ? null : Hud::stageText($last),
            'damage' => $damageShape,
            'fullReason' => $reason,
        ];
    }

    /**
     * 数值 → 给人看的行。没有帧时仍给一行，避免"层开着但屏幕空白"被当成没接线。
     *
     * @param array<string, mixed> $values {@see self::values()}
     * @return list<string>
     */
    public static function lines(array $values): array
    {
        $window = (int) ($values['window'] ?? 0);
        if ($window === 0) {
            return ['性能 · 暂无帧（跑一帧后出现）'];
        }

        $overBudget = (int) ($values['overBudget'] ?? 0);
        $lines = [
            \sprintf('性能 · 帧 %d · 最近 %d 帧', (int) ($values['frame'] ?? 0), $window),
            \sprintf(
                '均 %sms · 最差 %sms (#%d) · 预算 %sms',
                Label::value((float) ($values['avgMs'] ?? 0.0)),
                Label::value((float) ($values['worstMs'] ?? 0.0)),
                (int) ($values['worstFrame'] ?? 0),
                Label::value((float) ($values['budgetMs'] ?? Application::BUDGET_MS)),
            ),
        ];

        $summary = [$overBudget > 0 ? \sprintf('超预算 %d 帧', $overBudget) : '全部在预算内'];
        $summary[] = \sprintf('重建 %d', (int) ($values['rebuilt'] ?? 0));
        if (($values['stage'] ?? null) !== null) {
            $summary[] = (string) $values['stage'];
        }
        $lines[] = \implode(' · ', $summary);
        $lines[] = self::damageLine(
            $values['damage'] ?? null,
            isset($values['fullReason']) && \is_string($values['fullReason']) ? $values['fullReason'] : null,
        );

        return $lines;
    }

    /**
     * 面板落位：固定在右上角；视口比方框还小时贴左上，绝不给负坐标。
     */
    public static function place(Rect $viewport, float $w, float $h): Rect
    {
        return new Rect(\max(self::MARGIN, $viewport->width - $w - self::MARGIN), self::MARGIN, $w, $h);
    }

    /**
     * 画性能面板；返回"真的画了"。
     *
     * @param array<string, mixed> $values {@see self::values()}
     */
    public static function paint(
        Canvas $canvas,
        Rect $viewport,
        array $values,
        ThemeData $theme,
        TextMetricsProvider $metrics,
    ): bool {
        $lines = self::lines($values);
        if ($lines === []) {
            return false;
        }

        $style = $theme->textStyle(TextRole::Caption);
        /** @var list<Paragraph> $paragraphs */
        $paragraphs = [];
        $textWidth = 0.0;
        $textHeight = 0.0;
        foreach ($lines as $i => $line) {
            $paragraph = $metrics->layout($line, $style, self::MAX_LINE);
            $paragraphs[] = $paragraph;
            $textWidth = \max($textWidth, $paragraph->width);
            $textHeight += $paragraph->height + ($i > 0 ? self::GAP : 0.0);
        }

        $w = $textWidth + self::PAD_X * 2.0;
        $h = $textHeight + self::PAD_Y * 2.0;
        $panel = self::place($viewport, $w, $h);
        $canvas->drawRect($panel, Paint::fill($theme->color(ColorToken::Pane)->withAlpha(230)), 6.0);

        $strong = Paint::fill($theme->color(ColorToken::Text));
        $muted = Paint::fill($theme->color(ColorToken::Muted));
        $warn = Paint::fill($theme->color(ColorToken::Warning));
        $over = (int) ($values['overBudget'] ?? 0) > 0;

        $cursor = $panel->top + self::PAD_Y;
        foreach ($paragraphs as $i => $paragraph) {
            if ($i > 0) {
                $cursor += self::GAP;
            }
            $paint = match ($i) {
                0 => $strong,
                1 => $over ? $warn : $muted,
                default => $muted,
            };
            $canvas->drawParagraph($paragraph, $paint, $panel->left + self::PAD_X, $cursor);
            $cursor += $paragraph->height;
        }

        return true;
    }

    /** @param mixed $damage `values()['damage']` */
    private static function damageLine(mixed $damage, ?string $fullReason = null): string
    {
        if (!\is_array($damage)) {
            return '损伤：未采集';
        }
        if (($damage['full'] ?? false) === true) {
            return $fullReason === null
                ? '损伤：整屏'
                : '损伤：整屏（' . self::fullReasonLabel($fullReason) . '）';
        }

        $rects = \is_array($damage['rects'] ?? null) ? $damage['rects'] : [];
        if ($rects === []) {
            return '损伤：无';
        }

        $largest = $rects[0];
        $largestArea = self::area($largest);
        foreach ($rects as $rect) {
            $area = self::area($rect);
            if ($area > $largestArea) {
                $largest = $rect;
                $largestArea = $area;
            }
        }

        return \sprintf(
            '损伤：%d 块 · 最大 %s',
            \count($rects),
            Label::size((float) ($largest['w'] ?? 0.0), (float) ($largest['h'] ?? 0.0)),
        );
    }

    /**
     * 整帧退化原因 code → 人话；未知值原样显示（不吞，免得新原因变成"整屏"查无此因）。
     */
    private static function fullReasonLabel(string $reason): string
    {
        return match ($reason) {
            Pipeline::FULL_FIRST => '首帧',
            Pipeline::FULL_LAYOUT => '整树重排',
            Pipeline::FULL_UNSUPPORTED => '表面不支持损伤',
            Pipeline::FULL_DAMAGE_EMPTY => '无损伤登记',
            Pipeline::FULL_DAMAGE_FULL => '损伤覆盖整幅',
            Pipeline::FULL_BACKDROP_BLUR => '背景模糊',
            default => $reason,
        };
    }

    /** @param mixed $rect @return float */
    private static function area(mixed $rect): float
    {
        if (!\is_array($rect)) {
            return 0.0;
        }

        return (float) ($rect['w'] ?? 0.0) * (float) ($rect['h'] ?? 0.0);
    }
}
