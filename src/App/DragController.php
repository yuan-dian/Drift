<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Widget\Interaction\Draggable;
use Drift\Widget\Interaction\DragTarget;
use Drift\Widget\Element;

/**
 * 应用内拖放的状态机（零平台端口）：begin → hoverTo → drop / cancel。
 *
 * ★ 与焦点链同源：拖动目标靠命中的 Element，命中测试住 `FocusManager` ⇒ 本类只做
 *   状态与通知，指针坐标 → Element 的反查由 `InputRouter` 做（它是唯一驱动者）。
 * ★ `PointerEvent` 四相位经 `InputRouter` 驱动：down 记阈值起点（按下 ≠ 拖动）、
 *   move 过阈值才 begin、up 放下、leave 取消（无 SetCapture：拖出窗口即取消）。
 *
 * @internal 实现细节（公共面是 `Draggable` / `DragTarget` 两个声明）
 */
final class DragController
{
    private ?Draggable $dragging = null;

    private ?Element $source = null;

    /** 当前悬停的 `DragTarget` 声明者（`null` = 不在任何目标上） */
    private ?Element $hover = null;

    /**
     * 起拖。`$source` 是命中链上找到的 `Draggable` 声明者 —— **必填**：
     * 允许省略就等于允许"不知道从哪拖起来的"拖动，那是第二个真相源。
     */
    public function begin(Draggable $draggable, Element $source): void
    {
        $this->dragging = $draggable;
        $this->source = $source;
        $this->hover = null;
    }

    public function isDragging(): bool
    {
        return $this->dragging !== null;
    }

    public function active(): ?Draggable
    {
        return $this->dragging;
    }

    /** 拖动源（拖起来的那棵子树） */
    public function source(): ?Element
    {
        return $this->source;
    }

    public function hoverTarget(): ?Element
    {
        return $this->hover;
    }

    /**
     * 指针当前在哪个 Element 上 ⇒ 换目标才通知。
     * 只在目标变化时派发（进出各一次），回调里可放心 `setState` 不会每帧重画。
     */
    public function hoverTo(?Element $element): void
    {
        if ($this->dragging === null) {
            return;
        }

        $next = self::targetOwner($element);

        if ($next === $this->hover) {
            return;
        }

        $this->leave($this->hover);
        $this->hover = $next;
        $this->enter($this->hover);
    }

    /**
     * 放下：命中目标 ⇒ 交出负载并结束拖动。
     *
     * @return bool 是否被某个 `DragTarget` 接收（`false` = 拖空了，调用方自己决定怎么提示）
     */
    public function drop(): bool
    {
        if ($this->dragging === null) {
            return false;
        }

        $payload = $this->dragging->payload();
        $target = self::targetOf($this->hover);

        // 先结束状态再回调：回调里可能重建树，此时"仍在拖动"是错的
        $this->clear();

        if ($target === null) {
            return false;
        }

        $accept = $target->acceptHandler();
        if ($accept === null) {
            return false;
        }

        $accept($payload);

        return true;
    }

    /** 取消拖动（ESC / 指针离开窗口）—— 不派发任何回调 */
    public function cancel(): void
    {
        $this->leave($this->hover);
        $this->clear();
    }

    private function clear(): void
    {
        $this->dragging = null;
        $this->source = null;
        $this->hover = null;
    }

    private function enter(?Element $owner): void
    {
        $target = self::targetOf($owner);
        $handler = $target?->hoverHandler();

        if ($handler !== null) {
            $handler(true);
        }
    }

    private function leave(?Element $owner): void
    {
        $target = self::targetOf($owner);
        $handler = $target?->hoverHandler();

        if ($handler !== null) {
            $handler(false);
        }
    }

    /** 沿父链找**最近**的 `DragTarget` 声明者（子声明覆盖祖先） */
    private static function targetOwner(?Element $element): ?Element
    {
        for ($node = $element; $node !== null; $node = $node->parent()) {
            if ($node->widget()->interaction()->dragTarget !== null) {
                return $node;
            }
        }

        return null;
    }

    private static function targetOf(?Element $owner): ?DragTarget
    {
        return $owner?->widget()->interaction()->dragTarget;
    }
}
