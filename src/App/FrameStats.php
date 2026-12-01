<?php
declare(strict_types=1);

namespace Drift\App;

/**
 * 一帧的完整事实（不可变快照）。
 *
 * 为什么是一次快照而不是八个 getter：耗时只有帧结束才知道，分两次读会拿到
 * 不同帧的数（`frameCostMs()` 与 `overBudget()` 之间可能又跑了一帧）。
 * Flutter 的 `TimingsCallback` 是同一件事的回调形态 —— 都是"帧结束了才谈得上这一帧"。
 *
 * `facts` 只在开了录制时有内容（段名 / 跳过标记）；`animationVisits` 是累计值，
 * 不是本帧的。
 */
final readonly class FrameStats
{
    /**
     * @param int $frames 跑过的帧数（含 `attach()` 那一帧）
     * @param float $lastMs 最近一帧耗时（0 = 还没量过）
     * @param float $worstMs 观测到的最差一帧
     * @param bool $overBudget 是否处于超预算状态（连续 N 帧超了才立）
     * @param int $zeroViewport 被跳过的零视口帧数
     * @param int $animationVisits 累计访问过的动画节点数（只增）
     * @param int $activeAnimations 当前活跃动画节点数
     * @param list<string> $facts 本帧段名 / 跳过标记（未开录制时为空）
     */
    public function __construct(
        public int $frames,
        public float $lastMs,
        public float $worstMs,
        public bool $overBudget,
        public int $zeroViewport,
        public int $animationVisits,
        public int $activeAnimations,
        public array $facts,
    ) {
    }
}
