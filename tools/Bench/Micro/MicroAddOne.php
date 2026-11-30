<?php
declare(strict_types=1);

namespace Drift\Dev\Bench\Micro;

/**
 * `MicroAdder` 的唯一实现（单态调用点用）。
 *
 * ★ 单独一个文件而不是塞进接口文件：tpc 按翻译单元生成，同文件会走
 *   「同文件单实现」的精确类守卫快路径（技能 §6），那测到的就不是
 *   "跨文件的接口调用"—— 而 `LazyList` 与应用的 `UserRow` 必然不同文件。
 *
 * @internal 量具专用
 */
final class MicroAddOne implements MicroAdder
{
    public function add(int $x): int
    {
        return $x + 1;
    }
}
