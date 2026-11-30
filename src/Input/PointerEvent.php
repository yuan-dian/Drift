<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 一次指针事件。
 *
 * 坐标是逻辑单位，相对视口左上角 —— 与 `RenderBox::hitTest()` 同一坐标系
 * （物理像素是 Platform 层的事）。
 *
 * ★ 四相位 `Down` / `Move` / `Up` / `Leave`：down 给焦点/激活，move 驱动光标
 *   刷新与悬停派发（只在目标变化时通知），up 放下与释放，leave 悬停全退出与
 *   拖放取消（无 SetCapture：拖出窗口即取消，不卡死）。
 * ★ 相位住本类而非四个事件类：四相位同坐标系、同命中链、同三方消费。
 *   滚轮无相位、不参与焦点/光标 ⇒ `ScrollEvent` 独立。
 * ★ `clickCount` 由 `TapTracker` 用壳注入的时间算出，不是平台的字段；
 *   未标注恒 `1`。
 *
 * @api
 */
final readonly class PointerEvent implements InputEvent
{
    private function __construct(
        public float $x,
        public float $y,
        public int $button,
        public PointerPhase $phase = PointerPhase::Down,
        public bool $ctrl = false,
        public bool $alt = false,
        public bool $shift = false,
        public int $clickCount = 1,
    ) {
    }

    /**
     * `$button`：0 = 主键（左键），1 = 中键，2 = 右键。
     *
     * ★ 后三个是按下这一刻的修饰键，是 Ctrl/Shift+点击的唯一通道：
     *   表格多选（Ctrl 切换 / Shift 连选）靠它，缺了它 Shift 连选表达不出来。
     *   都有默认值 ⇒ 既有调用点不用改。
     */
    public static function down(
        float $x,
        float $y,
        int $button = 0,
        bool $ctrl = false,
        bool $alt = false,
        bool $shift = false,
    ): self {
        return new self($x, $y, $button, PointerPhase::Down, $ctrl, $alt, $shift);
    }

    /** 移动。`$button` 是**当前按住**的键（没按 = 0）—— 拖动过程由此识别 */
    public static function move(
        float $x,
        float $y,
        int $button = 0,
        bool $ctrl = false,
        bool $alt = false,
        bool $shift = false,
    ): self {
        return new self($x, $y, $button, PointerPhase::Move, $ctrl, $alt, $shift);
    }

    /** 抬起。`$button` 是**松开**的那个键 */
    public static function up(
        float $x,
        float $y,
        int $button = 0,
        bool $ctrl = false,
        bool $alt = false,
        bool $shift = false,
    ): self {
        return new self($x, $y, $button, PointerPhase::Up, $ctrl, $alt, $shift);
    }

    /**
     * 离开客户区。坐标是**最后已知位置**（系统不再给新坐标）—— 消费方只看
     * "离开了"，不用坐标。
     */
    public static function leave(float $x, float $y): self
    {
        return new self($x, $y, 0, PointerPhase::Leave);
    }

    /**
     * 桥的事件（`phase` = ABI 编号）→ 本类实例。
     *
     * 映射只此一处：改 `PointerPhase` 的 value 只需同步这里。
     * 未知 phase 按 Down 兜（防御性）。
     */
    public static function fromBridge(
        float $x,
        float $y,
        int $button,
        int $phase,
        bool $ctrl = false,
        bool $alt = false,
        bool $shift = false,
    ): self {
        return match (PointerPhase::tryFrom($phase) ?? PointerPhase::Down) {
            PointerPhase::Down => self::down($x, $y, $button, $ctrl, $alt, $shift),
            PointerPhase::Move => self::move($x, $y, 0, $ctrl, $alt, $shift),
            PointerPhase::Up => self::up($x, $y, $button, $ctrl, $alt, $shift),
            // Leave 不带修饰键：消费方只看"离开了"
            PointerPhase::Leave => self::leave($x, $y),
        };
    }

    /** 有没有按住任何修饰键（"纯点击" vs "带修饰的点击"的分叉点） */
    public function hasModifier(): bool
    {
        return $this->ctrl || $this->alt || $this->shift;
    }

    /**
     * 标上"这是第几次点击"（返回新实例：事件是值，标注也是值）。
     *
     * 唯一生产者是 `TapTracker`：四条规则（间隔 / 距离 / 按键 / 修饰键）住在那里，
     * 不散到控件里 —— 否则每个消费方各写一遍，同一台机器会有两套手感。
     * 未标注的事件恒 `1`。
     */
    public function withClickCount(int $count): self
    {
        return new self(
            $this->x,
            $this->y,
            $this->button,
            $this->phase,
            $this->ctrl,
            $this->alt,
            $this->shift,
            $count,
        );
    }

    /**
     * 是不是双击的第二下（`clickCount === 2`；三击及以上不算）。
     *
     * 判"是不是双击"别用它 —— 三击的第三下会落到 false，而那一下通常也要处理。
     */
    public function isDoubleClick(): bool
    {
        return $this->clickCount === 2;
    }

    public function isPrimary(): bool
    {
        return $this->button === 0;
    }

    /**
     * 右键（`button === 2`）。
     *
     * 判等于 2 而不是"非主键"：中键（1）不是右键。
     */
    public function isSecondary(): bool
    {
        return $this->button === 2;
    }

    public function isDown(): bool
    {
        return $this->phase === PointerPhase::Down;
    }

    public function isMove(): bool
    {
        return $this->phase === PointerPhase::Move;
    }

    public function isUp(): bool
    {
        return $this->phase === PointerPhase::Up;
    }

    public function isLeave(): bool
    {
        return $this->phase === PointerPhase::Leave;
    }
}
