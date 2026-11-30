<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Platform\Clipboard;

use function drift_win_clipboard_has_text;
use function drift_win_clipboard_read_text;
use function drift_win_clipboard_write_text;

/**
 * Win32 剪贴板端口：只做纯文本（`CF_UNICODETEXT`）。
 *
 * ★ 第一个消费者是 `Application` 的 `Ctrl+C/V/X`：焦点里有正在编辑的
 *   `TextFieldState` 时归它，加速键不让位。富文本 / 图片不进本端口 ——
 *   那要格式协商，是另一层的事。
 *
 * ★ `OpenClipboard` 重试住在 C 侧（`openClipboardWithRetry`）：别的进程握着
 *   剪贴板时返回 `ERROR_ACCESS_DENIED` 是 Windows 既定行为；PHP 侧重试会把
 *   平台时序漏进上层。
 *
 * ★ UTF-8 ⇄ UTF-16 换算也在 C 侧（`toWide` / `toUtf8`）：跨边界只传字符串。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\Clipboard`
 */
final class Win32Clipboard implements Clipboard
{
    public function readText(): string
    {
        return drift_win_clipboard_read_text();
    }

    public function writeText(string $text): void
    {
        drift_win_clipboard_write_text($text);
    }

    public function hasText(): bool
    {
        return drift_win_clipboard_has_text();
    }
}
