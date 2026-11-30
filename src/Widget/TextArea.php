<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Input\SemanticsRole;
use Drift\Widget\Traits\TextInputConfig;

/**
 * 多行输入框。
 *
 * ★ 不是 `TextField(maxLines: n)`：后者的几何前提是单行（插入符 x 量前缀、选区单矩形、
 *   高度恒一行），塞进多行逻辑会让单行也背上分支。
 * ★ 受控：`value()` 唯一来源，`onChanged()` 唯一写回出口。
 * ★ `Enter` 换行、提交走 `Ctrl+Enter`；让 Enter 既换行又提交就没法在段落里换行。
 * ★ `lines()` 固定框高（上下限同时锁定），不给则内容撑到自然高 ⇒
 *   `maxScroll` 恒 0、滚动条永不出现；名字刻意不叫 `maxLines`（那个名字属于
 *   `TextStyle` 的截断语义）。
 *
 * @api
 */
final class TextArea extends StatefulWidget implements SemanticsValueEditable
{
    use TextInputConfig;

    private string $value = '';
    private ?string $label = null;
    private string $placeholder = '';
    private ?\Closure $onChanged = null;
    private ?\Closure $onSubmitted = null;
    private int $minLines = 3;
    private int $lines = 0;

    public function __construct()
    {
        parent::__construct();
        $this->markFocusable();
        $this->semantics(SemanticsRole::TextField); // 与单行共用角色：读屏认为是同一概念
    }

    public static function make(): self
    {
        return new self();
    }

    /** 至少显示几行高（空文本时的下限，默认 3） */
    public function minLines(int $lines): static
    {
        $this->mutate();
        $this->minLines = max(1, $lines);

        return $this;
    }

    /**
     * **固定框高**：恰好这么多行（`0` = 按内容长，默认）。
     *
     * ★ 它同时是上限与下限 —— 内容比它短也不缩（`<textarea rows>` 的语义）。
     * ★ 不加它的后果不是"少个选项"而是"滚动永远不发生"：在 `Column` 里
     *   `TextArea` 会被内容撑到自然高 ⇒ `maxScroll` 恒 0 ⇒ 右缘那条滚动条
     *   永远不出现。
     */
    public function lines(int $lines): static
    {
        $this->mutate();
        $this->lines = max(0, $lines);

        return $this;
    }

    public function minLinesValue(): int
    {
        return $this->minLines;
    }

    public function linesValue(): int
    {
        return $this->lines;
    }

    public function createState(): State
    {
        return new TextAreaState();
    }
}
