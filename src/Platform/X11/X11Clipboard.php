<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

use Drift\Platform\Clipboard;

use function drift_x11_clipboard_formats;
use function drift_x11_clipboard_read_format;
use function drift_x11_clipboard_write_formats;

/**
 * X11 剪贴板端口：读多 target、写只有 `text/plain`（`UTF8_STRING`）。
 *
 * ★ **异步 selection 协议全在桥外**：xclip 子进程持有 CLIPBOARD owner 并响应
 *   别的程序的 SelectionRequest（headless 无 clipboard manager 时它就是那个 manager）；
 *   我们的 X connection 上只有 requestor 一半，故端口保持同步，不波及 TextEditingBridge。
 *   细节见 cpp-src/x11/clipboard.h。
 * ★ **读**：`formats()` 问 `TARGETS` 后映射为 MIME（`UTF8_STRING` 等 ⇒ `text/plain`，
 *   `text/html` ⇒ `text/html`）；`read()` 按 MIME 选 target（纯文本显式 `UTF8_STRING`，
 *   HTML 用 `text/html`）。xclip 一次只取一个 target，按格式各起一次有界子进程。
 * ★ **写**：xclip 一次只当一个 target 的 owner ⇒ 只写 `text/plain`（`UTF8_STRING`）；
 *   给 `text/html` 但没给 `text/plain` 时忽略（写不进，返回 `false`）。
 * ★ **失败语义**：空 / 无 owner / 超时 ⇒ 空串；与 Win32Clipboard 同口径，调用方无需平台分支。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\Clipboard`
 */
final class X11Clipboard implements Clipboard
{
    public function formats(): array
    {
        return drift_x11_clipboard_formats();
    }

    public function has(string $format): bool
    {
        return \in_array(\strtolower($format), $this->formats(), true);
    }

    public function read(string $format): string
    {
        return drift_x11_clipboard_read_format(\strtolower($format));
    }

    public function write(array $formats): bool
    {
        $normalized = [];
        foreach ($formats as $mime => $body) {
            if (\is_string($mime) && \is_string($body)) {
                $normalized[\strtolower($mime)] = $body;
            }
        }

        return drift_x11_clipboard_write_formats($normalized);
    }
}
