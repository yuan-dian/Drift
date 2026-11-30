<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 一条底部通知的描述（不是 Widget）。
 *
 * ★ 不是 Widget 是刻意的：动作按钮要关掉自己，而 Widget seal 后拿不到 `Application`
 *   （禁 `Widget → App`），只能由 `Application` 组面板时注入关闭动作；且通知是一次性的
 *   （显示 → 消失 → 丢弃），没有 diff 复用需求。与 `OverlayEntry` 同形。
 * ★ 没有 `$this->application()` 访问器：浮层由 `Application` 管，应用侧要触发只有
 *   组合根接线或框架托管（声明式）两条路。AOT 下调用不存在的方法会直接崩。
 * ★ 链式不调 `mutate()`：对象在 `showSnackbar()` 时就被消费，没有封存纪律。
 *
 * @api
 */
final class Snackbar
{
    /**
     * 默认停留时长（毫秒）。
     *
     * ★ 4000 是 Material 的默认值，也是"够读完两行中文"的量级。
     */
    public const int DEFAULT_DURATION_MS = 4000;

    /** 面板宽度上限（逻辑像素）：一行通知不该横穿整个窗口 */
    public const float MAX_WIDTH = 480.0;

    /**
     * 面板内容最小宽（逻辑像素）。
     *
     * ★ 是必须的：`Button` 在无界高度下 `intrinsicWidth()` 失真，内容宽会被算成
     *   正文那行字的宽，动作按钮放不下而中止。给内容最小宽绕开这条路径。
     *   长文案不受影响（`max(220, 全文宽)` 再被 `MAX_WIDTH` 夹住）。
     */
    public const float MIN_WIDTH = 220.0;

    /** 离客户区底边的留白（逻辑像素） */
    public const float MARGIN = 24.0;

    private string $message;

    /** 动作按钮文字；**空串 = 没有动作按钮**（不用 `?string`，见 `actionLabelValue()`） */
    private string $actionLabel = '';

    /** 动作处理器；`null` = 没有 */
    private ?\Closure $actionHandler = null;

    private int $duration = self::DEFAULT_DURATION_MS;

    private function __construct(string $message)
    {
        $this->message = $message;
    }

    public static function make(string $message): self
    {
        return new self($message);
    }

    /**
     * 加一个动作按钮（通常是「撤销」/「查看」）。
     * 点击后先调 `$handler` 再收掉通知（Material 行为）；这个顺序不影响队列结果，
     * 只为读起来符合因果。
     */
    public function action(string $label, \Closure $handler): static
    {
        $this->actionLabel = $label;
        $this->actionHandler = $handler;

        return $this;
    }

    /**
     * 停留时长（毫秒）。`0` = 永不自动消失，要显式 `dismissSnackbar()`。
     * `0` 在这里是合法语义（"0 毫秒后消失"无意义），错误提示要用户确认时给 0。
     */
    public function duration(int $milliseconds): static
    {
        $this->duration = $milliseconds < 0 ? 0 : $milliseconds;

        return $this;
    }

    public function messageValue(): string
    {
        return $this->message;
    }

    /**
     * 动作按钮文字。空串 = 没有动作。
     * 不用 `?string`：可选标量在 AOT 下退化 `php::Var`。
     */
    public function actionLabelValue(): string
    {
        return $this->actionLabel;
    }

    public function actionHandlerValue(): ?\Closure
    {
        return $this->actionHandler;
    }

    /** 停留时长（毫秒；`0` = 永不自动消失） */
    public function durationValue(): int
    {
        return $this->duration;
    }
}
