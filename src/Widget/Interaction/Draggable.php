<?php
declare(strict_types=1);

namespace Drift\Widget\Interaction;

/**
 * 拖动**源**的声明（§A.3.5，应用内拖放，零平台端口）。
 *
 * ```php
 * Row::make()->children([...])->draggable(Draggable::make(payload: $user->id))
 * ```
 *
 * ★ **拖的是数据，不是控件**：`$payload` 原样交给命中的 `DragTarget` ——
 *   框架不认识业务类型（同 §11.4.3 命令的"意图"纪律）。
 *
 * ★ **指针驱动已接线**（2026-10-17，§24.2 #16）：`down` 记拖动意图，
 *   `move` 过阈值（6 逻辑像素，平方比较免开方）begin，`up` 放置 ——
 *   `InputRouter::dispatchPointer()` 四相位派发直达 `DragController`。
 *   诚实边界：拖出窗口（无 SetCapture）`leave` 即取消。
 *
 * ★ **没有拖影**（拖动时跟随指针的浮层）：它要"跟随指针的第三棵树"，本仓不做。
 *   曾经留过一个 `feedback` 参数与 getter，但从没有消费者 —— 那正是"看起来能用、
 *   其实没人读"的假能力，已删；真要做时按当时的叠层机制重新设计。
 *
 * @api
 */
final class Draggable
{
    private mixed $data = null;

    private function __construct()
    {
    }

    public static function make(mixed $payload = null): self
    {
        $self = new self();
        $self->data = $payload;

        return $self;
    }

    public function payload(): mixed
    {
        return $this->data;
    }
}
