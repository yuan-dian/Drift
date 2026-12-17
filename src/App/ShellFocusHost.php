<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Widget\Element;
use Drift\Widget\Interaction\FocusHost;

/**
 * `FocusHost` / `FocusReadHost` 的窄适配器：前者供控件层请求移焦，后者供只要焦点链
 * 的片（`ScrollInputRouter`）读当前焦点 —— 不递 `ShellTextEditingHost`，免得顺带拿到
 * 剪贴板口子（接口宽度就是能力授予）。
 * @internal 片间接口，不是应用契约
 */
final class ShellFocusHost implements FocusHost, FocusReadHost
{
    public function __construct(private readonly AppShell $shell)
    {
    }

    public function requestFocus(Element $target): void
    {
        $this->shell->requestFocus($target);
    }

    public function focus(): ?FocusManager
    {
        return $this->shell->focus();
    }
}
