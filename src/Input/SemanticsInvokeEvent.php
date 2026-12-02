<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 无障碍客户端要求激活一个语义节点（UIA `IInvokeProvider::Invoke()`）。
 *
 * 必须走输入事件：Invoke 跑在 COM RPC 线程，不能重入 PHP（进程会静默消失）；
 * 在消息泵里直接跑 PHP 又可能下一帧不跑，状态变了但画面不动。
 * 事件入队后交 `EventLoop`，紧接着 `FrameClock::advance()`，重建当轮落盘。
 *
 * `Application::dispatchInput()` 在节点中心派发合成 tap，读屏点与鼠标点共用一条路。
 *
 * ★ 节点用 **id** 寻址，不是前序下标：下标会随增删漂移，而平台手里的 provider
 *   可能比推送快照活得久 —— 那时下标指的是**别的**控件。id 是节点自己的身份
 *   （单调、不复用），找不到 / 零面积 ⇒ 消费方返回 false，绝不猜一个近的。
 *
 * @api
 */
final readonly class SemanticsInvokeEvent implements InputEvent
{
    /**
     * @param int $id 语义节点 id（`SemanticsTree::toArrays()['nodes'][i]['id']`）
     */
    public function __construct(
        public int $id,
    ) {
    }
}
