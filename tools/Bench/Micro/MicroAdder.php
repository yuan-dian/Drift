<?php
declare(strict_types=1);

namespace Drift\Dev\Bench\Micro;

/**
 * 「存好的可调用物，被反复调用」的最小载体。
 *
 * ★ 与 `MicroShape` 的分工：那个有两个实现，调用点**多态**；这个只有**一个**实现，
 *   调用点单态 —— 正好对应 `LazyList::items($rows, $builder)` 的真实形状
 *   （一个列表实例只放一种 builder）。
 *
 * ★ 存在的理由：`L10 closure` 量的是「创建闭包 + 立即调」，而热路径上的闭包
 *   是**创建一次、每帧调 N 次**。两者成本结构不同，不分开量就没法回答
 *   「把 `itemBuilder` 换成具名接口到底省不省」，也就没法给 C4 定性。
 *
 * @internal 量具专用
 */
interface MicroAdder
{
    public function add(int $x): int;
}
