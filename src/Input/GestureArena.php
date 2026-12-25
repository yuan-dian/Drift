<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 手势竞技场（§9.1，与 Flutter 同口径）：一次按下 = 一个 arena，位移 + 时间两维裁决。
 *
 * - `move`：先做时间裁决（长按可能先到点），再按位移裁决；
 * - `poll` / `up`：只做时间裁决 —— 位移只由 `move` 推进（抬起坐标不触发拖动）；
 * - `up`：时间未裁决 ⇒ 第一个成员胜（默认胜者 —— 接线须把 `Tap` 放首位）；
 * - `leave`：关闭，不触发任何人。
 *
 * ★ 识别器仍是「无状态判定函数 + 成员资格」；本类只记起点与 `downMs`，
 *   时间由 `dispatchInput` / `tick()` 注入 ⇒ 判据可显式喂时间戳，不 sleep。
 *
 * @internal 实现细节；消费方是 `InputRouter::dispatchPointer()`。
 */
final class GestureArena
{
    /** 拖动/长按容差（**逻辑**像素，平方比较免开方）—— Windows `SM_CXDRAG` 同量级 */
    public const float DRAG_THRESHOLD_PX = 6.0;

    /** @var list<GestureRecognizer> */
    private array $members = [];

    private float $originX;

    private float $originY;

    private float $lastX;

    private float $lastY;

    private ?float $downMs;

    private bool $closed = false;

    public function __construct(float $x, float $y, ?float $downMs = null)
    {
        $this->originX = $x;
        $this->originY = $y;
        $this->lastX = $x;
        $this->lastY = $y;
        $this->downMs = $downMs;
    }

    /** 登记一个成员（顺序即默认胜者优先级；arena 关闭后忽略） */
    public function add(GestureRecognizer $recognizer): void
    {
        if (!$this->closed) {
            $this->members[] = $recognizer;
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** 指针移动：位移或时间先到点者胜 */
    public function move(float $x, float $y, ?float $nowMs = null): void
    {
        if ($this->closed) {
            return;
        }
        $this->lastX = $x;
        $this->lastY = $y;
        $this->decide($x, $y, $nowMs, true);
    }

    /** 帧时钟推进：指针不动时也能让长按到点胜出（只做时间裁决） */
    public function poll(float $nowMs): void
    {
        if (!$this->closed && $this->downMs !== null) {
            $this->decide($this->lastX, $this->lastY, $nowMs, false);
        }
    }

    /** 指针抬起：只补时间裁决；无人 claim ⇒ 第一个成员胜（默认胜者） */
    public function up(float $x, float $y, ?float $nowMs = null): void
    {
        if ($this->closed) {
            return;
        }

        $this->decide($x, $y, $nowMs, false);
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        if ($this->members !== []) {
            $this->members[0]->win($x, $y);
        }
    }

    /** 指针离开客户区 / ESC：关闭，不触发任何人 */
    public function leave(): void
    {
        $this->closed = true;
    }

    /** 最早到点时刻（绝对毫秒）；`null` = 没有定时成员或已裁决 */
    public function nextDeadlineMs(): ?float
    {
        if ($this->closed || $this->downMs === null) {
            return null;
        }

        $earliest = null;
        foreach ($this->members as $recognizer) {
            $hold = $recognizer->holdMs();
            if ($hold === null) {
                continue;
            }
            $due = $this->downMs + $hold;
            if ($earliest === null || $due < $earliest) {
                $earliest = $due;
            }
        }

        return $earliest;
    }

    /**
     * @param bool $spatial 是否跑位移类成员；`false` 时只让定时成员（长按）参与
     */
    private function decide(float $x, float $y, ?float $nowMs, bool $spatial): void
    {
        $dx = $x - $this->originX;
        $dy = $y - $this->originY;
        $elapsed = ($nowMs !== null && $this->downMs !== null)
            ? \max(0.0, $nowMs - $this->downMs)
            : -1.0;

        foreach ($this->members as $recognizer) {
            if (!$spatial && $recognizer->holdMs() === null) {
                continue;
            }
            if ($recognizer->claims($x, $y, $dx, $dy, $elapsed)) {
                $this->closed = true;
                $recognizer->win($x, $y);

                return;
            }
        }
    }
}
