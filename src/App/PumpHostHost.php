<?php
declare(strict_types=1);

namespace Drift\App;

/**
 * **异步泵片的宿主要口**（S1 第 9 步）：`PumpHost` 经这 3 个口子摸应用。
 *
 * ```text
 * assertUiThread()     —— 三个泵 + 定时器都断言 UI 线程（响亮失败，非静默）
 * lastTimestampMs()    —— after() 的计时基准之一（上一帧时间戳）
 * lastInputMs()        —— after() 的计时基准之二（最近一次输入时刻）
 * ```
 *
 * ★ 时间基准走 host 口子：`$lastTimestampMs` / `$lastInputMs` 是帧与输入的时序状态，
 *   住 Application（组合根职责）；`after()` 只消费 ⇒ 片不持副本、每次现读（传副本会陈旧）。
 * ★ `taskHost()` **不在 host 口子上**：它是应用级资源归 `AppScope`，由 `attach()` 递进来 ——
 *   放在 host 上等于允许"每个窗口问出自己的那个"（两套队列）。
 *
 * @internal S1 的拆分片接口，同 `TextEditingHost` / `InputHost` / `OverlayHost` —— 不是应用契约
 */
interface PumpHostHost
{
    public function assertUiThread(string $where): void;

    public function lastTimestampMs(): float;

    public function lastInputMs(): float;

    /** 当前帧预算（毫秒）：异步交付按帧预算的固定比例分片 */
    public function frameBudgetMs(): float;
}
