<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Widget\Element;
use Drift\Widget\FocusHost;

/**
 * `FocusHost` 的窄适配器：控件层经管线拿到它，只能请求移焦。
 * @internal 片间接口，不是应用契约
 */
final class ShellFocusHost implements FocusHost
{
    public function __construct(private readonly AppShell $shell)
    {
    }

    public function requestFocus(Element $target): void
    {
        $this->shell->requestFocus($target);
    }
}
