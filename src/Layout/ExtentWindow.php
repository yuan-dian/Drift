<?php
declare(strict_types=1);

namespace Drift\Layout;

/**
 * 一串"长度可变"的段，落在视口里的窗口是哪些。
 *
 * ★ 为什么不是行虚拟化那套闭式：行高固定 ⇒ `first = floor(offset / rowH)` 是 O(1)；
 *   列宽可变（`Fixed` / `Flex` / 拖拽覆盖）⇒ 必须累加才知道第 j 列从哪开始。
 *   形状不同，抽不成同一个概念，但"求可见窗口"这件事本身与 Table 无关。
 *
 * ★ 纯函数、不持有状态：同一组入参永远同一结果，可脱离 `Table` / `State` 单测。
 *   语义实现已搬进 {@see ExtentIndex}：窗口一次建索引，后续 `TableGeometry` 的
 *   colAt / colX 共用同一份前缀和。本类保留独立入口给既有的纯算术判据。
 *
 * ★ `$cache`（两端各预取多远）不是可选优化：没有它，偏移动一像素窗口就变 ⇒ 每滚一帧都重建。
 *
 * @api 内部使用
 */
final class ExtentWindow
{
    /**
     * @param list<float> $extents 每段长度（不含 gap）
     * @param float $gap 段间空隙
     * @param float $offset 内容坐标下的可视起点（调用方负责已夹取）
     * @param float $viewport 可视长度
     * @param float $cache 两端各预取多远
     *
     * @return array{0: int, 1: int, 2: float} `[起, 止)`（止为开区间）+ 起点段在内容坐标里的位置
     */
    public static function visible(
        array $extents,
        float $gap,
        float $offset,
        float $viewport,
        float $cache,
    ): array {
        return ExtentIndex::of($extents, $gap)->visible($offset, $viewport, $cache);
    }

    /**
     * `[起, 止)` 这一段扫过去占的内容长度（含内部 gap，不含两端的 gap）。
     *
     * @param list<float> $extents
     */
    public static function extentOf(array $extents, int $first, int $end, float $gap): float
    {
        return ExtentIndex::of($extents, $gap)->extentOf($first, $end);
    }
}
