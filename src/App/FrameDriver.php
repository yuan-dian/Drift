<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Geometry\BoxConstraints;

/**
 * 帧时钟的输入契约 —— `FrameClock` 只需要这五件事，不该认识 `Application` 的 82 个公开方法。
 *
 * 前四个是"何时跑下一帧"，`frame()` 是"跑一帧"，`noteFrameCost()` 是"跑完记一笔"。
 * `frame()` 必须由 `Application` 实现而不是壳：`Recorder` 的帧包夹在那一层（见 `Application::frame()`）。
 *
 * @internal 组合根把 `Application` 递进来；应用开发者不该实现它
 */
interface FrameDriver
{
    /** 跑一帧（时间戳由帧时钟注入，不读环境时钟） */
    public function frame(float $timestampMs, BoxConstraints $constraints): void;

    /** 帧时钟把当前帧周期交给预算记账（随刷新率缩放） */
    public function setFrameBudgetMs(float $budgetMs): void;

    /** 记一次帧耗时（帧时钟量，应用只收数字） */
    public function noteFrameCost(float $milliseconds): void;

    /** 本应用还需要下一帧吗 */
    public function wantsFrame(): bool;

    /** 欠的账是"立刻跑"那一档吗 */
    public function needsFrameImmediately(): bool;

    /** 下一个到点的定时器（绝对毫秒）；`null` = 没有 */
    public function nextDeadlineMs(): ?float;
}
