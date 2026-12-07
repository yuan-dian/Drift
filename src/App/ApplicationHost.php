<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Geometry\BoxConstraints;
use Drift\Input\AcceleratorTable;
use Drift\Platform\Clipboard;
use Drift\Text\TextMetricsProvider;
use Drift\Theme\ThemeData;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\Widget;

/**
 * `AppShell` 需要的应用能力。
 *
 * ★ 目的是把依赖方向收成 `AppShell → 接口 ← Application`：壳不认识具体门面，
 *   应用也不必为了被壳调用而暴露整个 `Application`。新增能力先改这里，壳与
 *   应用两侧的契约一眼可见。
 *
 * @internal 由 `Application` 实现；应用代码不直接引用
 */
interface ApplicationHost
{
    public function buildRoot(): Widget;

    /** @return iterable<string, \Drift\Commands\CommandHandler> */
    public function commands(): iterable;

    /** @return iterable<string, \Drift\Commands\CommandGate> */
    public function commandGates(): iterable;

    public function theme(): ThemeData;

    /**
     * 根语境值（locale / 消息表 / 应用自定义）。默认空快照。
     *
     * 只在这一处注入：子树要换，用 `EnvironmentScope` 包一层，不要在子类里
     * 覆写第二次 —— 那会变成"两个真相"。
     */
    public function environmentValues(): EnvironmentValues;

    public function metrics(): TextMetricsProvider;

    public function accelerators(): AcceleratorTable;

    public function clipboard(): ?Clipboard;

    public function frame(float $timestampMs, BoxConstraints $constraints): void;
}
