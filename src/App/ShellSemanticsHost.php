<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Core\Pipeline;
use Drift\Input\CursorShape;
use Drift\Input\InputEvent;

/**
 * `SemanticsHost` 的窄适配器：语义运行时只拿到根表、焦点、管线与输入出口。
 * @internal 片间接口，不是应用契约
 */
final class ShellSemanticsHost implements SemanticsHost
{
    public function __construct(private readonly AppShell $shell)
    {
    }

    public function treeRoots(): array
    {
        return $this->shell->treeRoots();
    }

    public function focus(): ?FocusManager
    {
        return $this->shell->focus();
    }

    public function pipeline(): Pipeline
    {
        return $this->shell->pipeline();
    }

    public function dispatchInput(InputEvent $event, ?float $timestampMs = null): ?CursorShape
    {
        return $this->shell->dispatchInput($event, $timestampMs);
    }

    public function isAnimating(): bool
    {
        return $this->shell->isAnimating();
    }

    public function isOverBudget(): bool
    {
        return $this->shell->isOverBudget();
    }
}
