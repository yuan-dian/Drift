<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Input\CursorShape;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderTextField;
use Drift\Text\TextStyle;
use Drift\Widget\Traits\ResolvesTextInputChrome;

/**
 * **原地编辑**的文本盒：只有文字 + 插入符 + 选区，**没有输入"井"的 chrome**。
 *
 * ## 为什么不是复用 `TextFieldBox`
 *
 * `TextFieldBox` 是一个**输入井**（`Pane` 底色 + 边框 + 圆角 + 主题内边距）——
 * 它在表单里是对的，在表格单元格里是错的：单元格已经有自己的列内边距与行高，
 * 再套一层井会得到"双重内边距 + 文字在进入编辑的瞬间横跳几个像素"。
 * 正确观感：文字一个像素都不动，只多出插入符与选区。
 *
 * ⇒ 两者的差别是**视觉契约**不同，不是参数不同；共用的那一层
 * （`RenderTextField` 的排版 / 插入符几何 / 选区绘制）已下沉在盒里，这里只喂"无装饰"的样式。
 *
 * ## 三个几何量必须同源（调用方的义务）
 *
 * 插入符偏移与选区起止**取自同一个 `TextDraft` 的同一次读**：分开取时很容易
 * 只更新其中两个（改了草稿却传了上一帧的选区），错误形态是"插入符与高亮不在
 * 同一个位置"—— 画面上很难看出是参数错。
 *
 * ★ 不把 `TextDraft` 本身传进来：Widget 是**值快照**（每次 build 都是新实例），
 *   塞一个可变状态机进去会让"这个盒子代表哪一帧"变得说不清。
 *
 * @internal 应用不直接用它（表格的编辑会话在 `TableState` 里）
 */
final class InlineEditorBox extends RenderBoxWidget
{
    use ResolvesTextInputChrome;

    private function __construct(
        private readonly string $text,
        private readonly int $caretOffset,
        private readonly int $selectionStart,
        private readonly int $selectionEnd,
        private readonly ?int $composingStart = null,
        private readonly ?int $composingEnd = null,
    ) {
        parent::__construct();
        // 编辑中的格子给 I 形光标（"这里能改字"的唯一提示）。声明在**自己产盒**的
        // Widget 上 —— `StatefulWidget` 那边的 `cursor()` 是静默无效的
        // （`Element::syncBox()` 只认自己产盒的）。
        $this->cursor(CursorShape::IBeam);
    }

    /** @internal */
    public static function make(
        string $text,
        int $caretOffset,
        int $selectionStart,
        int $selectionEnd,
        ?int $composingStart = null,
        ?int $composingEnd = null,
    ): self {
        return new self($text, $caretOffset, $selectionStart, $selectionEnd, $composingStart, $composingEnd);
    }

    /**
     * 编辑盒的文本样式 —— **唯一来源**。
     *
     * ★ 建盒（`createRenderObject()`）与"建盒之前算插入符"（表格双击：指针 x ⇒
     *   字符边界，见 `TableState::pointerCaretOffset()`）必须用同一个样式，
     *   否则量出来的宽度与实际排版差一点点 ⇒ 插入符落在相邻字符上。
     * ★ 单行（`maxLines(1)`）：`RenderTextField` 的插入符几何依赖它。
     *
     * @internal
     */
    public static function editorStyle(BuildContext $context): TextStyle
    {
        return TextEditorPalette::textStyle($context, false);
    }

    public function text(): string
    {
        return $this->text;
    }

    public function caretOffset(): int
    {
        return $this->caretOffset;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderTextField(
            $this->text,
            // ★ 无井、零内边距：文字位置与静态格逐像素一致。
            //   插入符宽仍取 BorderWidth —— 传 0 的后果是"进入编辑后看不见插入符"，
            //   不报错、不写日志（首版传过 0.0，1920×1017 整图 diff 为 0）。
            $this->textInputChrome($context, false, false, false, self::editorStyle($context)),
            '',                                   // 无占位符：单元格里没有"空值提示"这回事
            $this->caretOffset,
            $this->selectionStart,
            $this->selectionEnd,
            $context->metrics(),
            false,
            $this->composingStart,
            $this->composingEnd,
        );
    }
}
