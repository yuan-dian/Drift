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
 * ★ 根 / 焦点 / 管线是"每次现取"（挂载与重建会换）；`isAnimating()` / `isOverBudget()`
 *   是帧内事实；`dispatchInput()` 是**反向依赖** —— 语义激活复用"命中 → 激活"那一条链，
 *   不另写一条（另写会与鼠标点击行为漂移）。
 *
 * @internal 拆分片接口，同 `InputHost` / `OverlayHost` —— 不是应用契约
 */
interface SemanticsHost
{
    /**
     * 语义树该读的根，**按绘制顺序**：主树在前，浮层按栈序在后。
     *
     * ★ 与 `AppShell::treeRoots()` 是同一份（唯一出口，见 `SecondTreeTest`）：它已经
     *   排除了出场中的浮层（A235）—— 那些层还在画，但不再接受交互。收进语义树会让
     *   读屏念出一份点不动的菜单（`invoke()` 在节点中心合成点击，而浮层命中跳过
     *   `closing` 的层 ⇒ 点击落到它下面那个控件上）。
     *
     * @return list<Element>
     */
    public function treeRoots(): array;

    public function focus(): ?FocusManager;

    public function pipeline(): Pipeline;

    public function dispatchInput(InputEvent $event, ?float $timestampMs = null): ?CursorShape;

    public function isAnimating(): bool;

    public function isOverBudget(): bool;
}
