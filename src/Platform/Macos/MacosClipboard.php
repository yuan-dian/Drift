<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Platform\Clipboard;

use function drift_macos_clipboard_formats;
use function drift_macos_clipboard_read_format;
use function drift_macos_clipboard_write_formats;

/**
 * macOS 剪贴板端口：`text/plain`（`NSPasteboardTypeString`）+ `text/html`
 * （`NSPasteboardTypeHTML`）。
 *
 * ★ `NSPasteboard` 本身就是同步的，不需要 xclip 那种子进程去持有 selection
 *   owner；`formats()` 读 `types`，`write()` 一次 `clearContents` 后连写多个 type。
 * ★ 读取 `public.html` 拿到的是片段/文档原文，直接返回；写多 type 由系统按
 *   粘贴方偏好选用。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\Clipboard`
 */
final class MacosClipboard implements Clipboard
{
    public function formats(): array
    {
        return drift_macos_clipboard_formats();
    }

    public function has(string $format): bool
    {
        return \in_array(\strtolower($format), $this->formats(), true);
    }

    public function read(string $format): string
    {
        return drift_macos_clipboard_read_format(\strtolower($format));
    }

    public function write(array $formats): bool
    {
        return drift_macos_clipboard_write_formats(self::normalized($formats));
    }

    /**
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
