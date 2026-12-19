<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 设备资源表条目：字节账 + 逐出时释放后端句柄。
 *
 * @internal
 */
interface DeviceResource
{
    public function bytes(): int;

    public function release(): void;
}
