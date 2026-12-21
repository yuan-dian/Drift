<?php
declare(strict_types=1);

namespace Drift\Input;

/**
 * 系统输入法（IME）组字事件：预编辑串更新 / 提交。
 *
 * 平台桥把原生回调（Win32 `WM_IME_COMPOSITION`、macOS `NSTextInputClient`）译成
 * 这种事件；候选窗仍归系统输入法，预编辑串由框架在编辑框里画（下划线）。
 *
 * ★ 偏移一律是 `$text` 内的 **UTF-8 字节偏移**（与 `TextDraft` 同口径）：
 *   `$caret` 是组字光标（选区活动端），`$selectionLength` > 0 表示从
 *   `$caret - $selectionLength` 到 `$caret` 有选区（IME 选中的子串）。
 *   平台侧的 UTF-16 / 字符下标换算在桥里做完一次，PHP 只认字节。
 *
 * @api
 */
final readonly class ImeEvent implements InputEvent
{
    private function __construct(
        public ImePhase $phase,
        public string $text,
        public int $caret,
        public int $selectionLength,
    ) {
    }

    /**
     * 预编辑串更新。`$caret` 缺省 = 末尾；`$text` 为空串 = 取消组字。
     *
     * 偏移越界时夹进 `[0, strlen($text)]`；选区长度不超过 `$caret`。
     */
    public static function preedit(string $text, ?int $caret = null, int $selectionLength = 0): self
    {
        $length = \strlen($text);
        if ($length === 0) {
            return new self(ImePhase::Preedit, '', 0, 0);
        }

        $at = $caret ?? $length;
        $at = \max(0, \min($at, $length));
        $selected = \max(0, \min($selectionLength, $at));

        return new self(ImePhase::Preedit, $text, $at, $selected);
    }

    /** 提交上屏（替换正在组字的区间；没有组字时等价于普通插入） */
    public static function commit(string $text): self
    {
        return new self(ImePhase::Commit, $text, 0, 0);
    }

    public function isPreedit(): bool
    {
        return $this->phase === ImePhase::Preedit;
    }
}
