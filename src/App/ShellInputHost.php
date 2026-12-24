<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Commands\CommandArg;
use Drift\Input\AcceleratorTable;
use Drift\Platform\Clipboard;
use Drift\Widget\Element;

/**
 * `InputHost` 的窄适配器：输入域只拿到焦点、根、命令派发、加速键表与剪贴板。
 * @internal 片间接口，不是应用契约
 */
final class ShellInputHost implements InputHost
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

    public function dispatch(string $name, ?CommandArg $arg = null): bool
    {
        return $this->shell->dispatch($name, $arg);
    }

    public function accelerators(): AcceleratorTable
    {
        return $this->shell->accelerators();
    }

    public function clipboard(): ?Clipboard
    {
        return $this->shell->clipboard();
    }
}
