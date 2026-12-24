<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\App;

use Drift\Platform\Clipboard;

/**
 * @internal 测试夹具：内存剪贴板（多格式；`$text` 为纯文本镜像兼容既有判据）。
 *
 * ★ `available=false` 让"端口在但不可用"也能测（验门控 ④）。
 * ★ 从 `EditApplication.php` 拆出来独立成文件：同文件第二个类 PSR-4 加载不到。
 */
final class FakeClipboard implements Clipboard
{
    /** 纯文本（`text/plain`）内容；测试可直接读写 */
    public string $text = '';

    /** @var array<string, string> 其它格式（`text/html` 等） */
    public array $extra = [];

    public bool $available = true;

    /**
     * `text/plain` 是否**存在**（内容可以是空串）。
     *
     * ★ 契约：空串不是"没有"，用 `has()` 区分 —— 写 `[TEXT => '']` 后 `has(TEXT)` 仍为真。
     *   直接赋值 `$clip->text = 'XY'` 的既有判据仍按内容非空视作存在。
     */
    private bool $textPresent = false;

    public function formats(): array
    {
        if (!$this->available) {
            return [];
        }

        $out = [];
        if ($this->textPresent || $this->text !== '') {
            $out[] = Clipboard::TEXT;
        }
        foreach ($this->extra as $mime => $body) {
            if (\is_string($mime) && \is_string($body)) {
                $out[] = $mime;
            }
        }

        return $out;
    }

    public function has(string $format): bool
    {
        return \in_array(\strtolower($format), $this->formats(), true);
    }

    public function read(string $format): string
    {
        if (!$this->available) {
            return '';
        }
        $mime = \strtolower($format);
        if ($mime === Clipboard::TEXT) {
            return $this->text;
        }

        return $this->extra[$mime] ?? '';
    }

    public function write(array $formats): bool
    {
        if (!$this->available) {
            return false;
        }

        $text = '';
        $extra = [];
        $wrote = false;
        $textWritten = false;
        foreach ($formats as $mime => $body) {
            if (!\is_string($mime) || !\is_string($body)) {
                continue;
            }
            $normalized = \strtolower($mime);
            if ($normalized === Clipboard::TEXT) {
                $text = $body;
                $textWritten = true;
            } else {
                $extra[$normalized] = $body;
            }
            $wrote = true;
        }
        if (!$wrote) {
            return false;
        }

        $this->text = $text;
        $this->extra = $extra;
        $this->textPresent = $textWritten;

        return true;
    }
}
