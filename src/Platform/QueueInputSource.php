<?php
declare(strict_types=1);

namespace Drift\Platform;

use Drift\Input\InputEvent;

/**
 * 平台输入队列：只做入队 / 出队，归一化归桥与 `Platform::translate()`。
 *
 * ★ 队列而不是单槽：一帧可能积累多条（快速连按 / resize 紧跟点击）；
 *   无界是因为生产者是消息泵、消费者一帧抽干一次，长度天然受限。
 *
 * @internal 平台实现；应用只认 `InputSource`
 */
final class QueueInputSource implements InputSource
{
    /** @var list<InputEvent> */
    private array $queue = [];

    public function poll(): ?InputEvent
    {
        $event = array_shift($this->queue);

        return $event instanceof InputEvent ? $event : null;
    }

    public function push(InputEvent $event): void
    {
        $this->queue[] = $event;
    }

    /** 队列长度（自检用：断言"一帧抽干"时数得出来） */
    public function pending(): int
    {
        return \count($this->queue);
    }
}
