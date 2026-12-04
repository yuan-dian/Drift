<?php
declare(strict_types=1);

namespace Drift\Core;

/**
 * 绘制事实的 Core 侧出口。
 *
 * Core 不能依赖 Debug，故 Trace 在这里只露一个 `object` 参数的口；
 * Debug 侧的 TraceSink 继承它，总线按帧把当前 sink 交给壳装到 Pipeline 上。
 *
 * @internal
 */
interface PaintObserver
{
    public function notePaint(object $box, bool $replayed, string $reason): void;
}
