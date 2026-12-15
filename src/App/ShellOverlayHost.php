<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Core\Pipeline;
use Drift\Text\TextMetricsProvider;
use Drift\Theme\ThemeData;
use Drift\Widget\Element;

/**
 * `OverlayHost` 的窄适配器：浮层管理器只拿到焦点 / 根 / 管线 / 主题 / 度量 / 定时器。
 * @internal 片间接口，不是应用契约
 */
final class ShellOverlayHost implements OverlayHost
{
    public function __construct(private readonly AppShell $shell)
    {
    }

    public function focus(): ?FocusManager
    {
        return $this->shell->focus();
    }

    public function root(): ?Element
    {
        return $this->shell->root();
    }

    public function pipeline(): Pipeline
    {
        return $this->shell->pipeline();
    }

    public function theme(): ThemeData
    {
        return $this->shell->theme();
    }

    public function metrics(): TextMetricsProvider
    {
        return $this->shell->metrics();
    }

    public function after(int $milliseconds, \Closure $callback): int
    {
        return $this->shell->after($milliseconds, $callback);
    }

    public function cancelAfter(int $id): void
    {
        $this->shell->cancelAfter($id);
    }
}
