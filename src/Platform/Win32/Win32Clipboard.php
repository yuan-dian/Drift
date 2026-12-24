<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Platform\Clipboard;

use function drift_win_clipboard_formats;
use function drift_win_clipboard_read_format;
use function drift_win_clipboard_write_formats;

/**
 * Win32 剪贴板端口：`text/plain`（`CF_UNICODETEXT`）+ `text/html`（CF_HTML）。
 *
 * ★ `OpenClipboard` 重试住在 C 侧（`openClipboardWithRetry`）：别的进程握着
 *   剪贴板时返回 `ERROR_ACCESS_DENIED` 是 Windows 既定行为；PHP 侧重试会把
 *   平台时序漏进上层。
 * ★ UTF-8 ⇄ UTF-16 换算与 CF_HTML header 构造 / 剥头全在 C 侧：跨边界只传
 *   UTF-8 字符串，PHP 侧拿到的 `text/html` 是**片段**（不含 CF_HTML 头）。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\Clipboard`
 */
final class Win32Clipboard implements Clipboard
{
    public function formats(): array
    {
        return drift_win_clipboard_formats();
    }

    public function has(string $format): bool
    {
        return \in_array(\strtolower($format), $this->formats(), true);
    }

    public function read(string $format): string
    {
        return drift_win_clipboard_read_format(\strtolower($format));
    }

    public function write(array $formats): bool
    {
        return drift_win_clipboard_write_formats(self::normalized($formats));
    }

    /**
     * MIME 名小写归一化（协议大小写不敏感；非字符串项丢弃）。
     *
     * @param array<string, string> $formats
     * @return array<string, string>
     */
    private static function normalized(array $formats): array
    {
        $out = [];
        foreach ($formats as $mime => $body) {
            if (\is_string($mime) && \is_string($body)) {
                $out[\strtolower($mime)] = $body;
            }
        }

        return $out;
    }
}
