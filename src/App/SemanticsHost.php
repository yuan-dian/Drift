<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Core\Pipeline;
use Drift\Input\CursorShape;
use Drift\Input\InputEvent;
use Drift\Widget\Element;

/**
 * 语义片的宿主要口：`SemanticsRuntime` 经这 6 个口子摸窗口。
 *
 * ★ 前四个是"每次现取"（根 / 焦点 / 管线会随挂载与重建变）；后两个是帧内事实。
 * ★ `dispatchInput()` 是**反向依赖**：语义激活复用"命中 → 激活"那一条链，
 *   不另写一条（另写会与鼠标点击行为漂移）。
 *
 * @internal 拆分片接口，同 `InputHost` / `OverlayHost` —— 不是应用契约
 */
interface SemanticsHost
{
    public function root(): ?Element;

    public function focus(): ?FocusManager;

    public function pipeline(): Pipeline;

    public function dispatchInput(InputEvent $event, ?float $timestampMs = null): ?CursorShape;

    public function isAnimating(): bool;

    public function isOverBudget(): bool;
}
