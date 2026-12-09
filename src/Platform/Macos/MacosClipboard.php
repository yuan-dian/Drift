<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Platform\Clipboard;

use function drift_macos_clipboard_has_text;
use function drift_macos_clipboard_read_text;
use function drift_macos_clipboard_write_text;

/**
 * macOS 剪贴板端口（§5.1 壳服务）：只做 UTF-8 纯文本，与 Win32 / X11 同契约。
 *
 * ★ 比 X11 那条链路短得多：`NSPasteboard` 本身就是同步的，不需要 xclip 那种
 *   子进程去持有 selection owner。三个方法直接过桥。
 * ★ **UTF-8 直通**：`NSPasteboardTypeString` 就是 UTF-8；没有 Win32 的
 *   UTF-16 转换负担，也不需要 X11 那样显式指定 `UTF8_STRING` target。
 * ★ **失败语义**：空 / 无内容 / 非文本 ⇒ `readText()` 空串、`hasText()` false；
 *   `writeText()` 失败静默（`clearContents` 之后的写入在系统层面不会失败）。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\Clipboard`
 */
final class MacosClipboard implements Clipboard
{
    public function readText(): string
    {
        return drift_macos_clipboard_read_text();
    }

    public function writeText(string $text): void
    {
        drift_macos_clipboard_write_text($text);
    }

    public function hasText(): bool
    {
        return drift_macos_clipboard_has_text();
    }
}
