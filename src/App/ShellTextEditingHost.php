<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Platform\Clipboard;

/**
 * `TextEditingHost` 的窄适配器：只把焦点与剪贴板两个读取口交给编辑桥。
 * @internal 片间接口，不是应用契约
 */
final class ShellTextEditingHost implements TextEditingHost
{
    public function __construct(private readonly AppShell $shell)
    {
    }

    public function focus(): ?FocusManager
    {
        return $this->shell->focus();
    }

    public function clipboard(): ?Clipboard
    {
        return $this->shell->clipboard();
    }
}
