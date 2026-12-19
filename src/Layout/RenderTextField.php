<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Geometry\TextDirection;
use Drift\Layout\Traits\PaintsOwnBoxChrome;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Canvas;
use Drift\Rendering\Paint;
use Drift\Text\Paragraph;
use Drift\Text\TextMetricsProvider;
use Drift\Text\TextStyle;
use Drift\Text\Utf8;

/**
 * 单行输入框的盒。
 *
 * ★ 只吃解析好的值（盒样式 / 文本色 / 内边距 / 插入符全在 `TextInputChrome` 里）：
 *   Layout 不许依赖 Theme，token → 值的解析在 widget 层，合并仍只发生一次。
 * ★ 单行：`style` 已 `maxLines(1)`（widget 层保证）⇒ 插入符 x 用 `advance(前缀)`
 *   直接量得，与排版一致，不必反查段落里的行。
 * ★ `caretOffset === null` = 不在编辑 ⇒ 不画插入符；焦点是渲染态，不放业务值。
 * ★ `caretRect()` 给盒内坐标；窗口坐标由编辑面 State 经 `RenderBox::absoluteOrigin()` 换算。
 * ★ 选区是「字节区间 → 两个 x」，与插入符共用 `advanceAt()`；
 *   `offsetAt()` 把盒内 x 翻回字节偏移（吸附最近的字符边界）。
 *
 * @api
 */
final class RenderTextField extends RenderBox implements TextInputBox
{
    use PaintsOwnBoxChrome;

    /** 遮蔽字符：固定宽度，每个原文码位一个（U+2022，UTF-8 三字节） */
    private const MASK_CHAR = "\xE2\x80\xA2";

    private ?Paragraph $paragraph = null;

    /**
     * @param TextInputChrome $chrome 井与外观点这一份：外观只在换主题 / 换状态时变，
     *                                与每帧都可能变的内容、插入符、选区分开
     */
    public function __construct(
        private readonly string $text,
        private readonly TextInputChrome $chrome,
        private readonly string $placeholder,
        private readonly ?int $caretOffset,
        private readonly int $selectionStart,
        private readonly int $selectionEnd,
        private readonly TextMetricsProvider $metrics,
        private readonly bool $obscure = false,
    ) {
    }

    /**
     * 显式声明 `Clip`：基类默认也是 `Clip`，覆写只为把决定写下来。
     * 单行字段在文本长过可用宽时必须选择舍弃方式，且默认值不许替它决定。
     */
    #[\Override]
    public function overflow(): Overflow
    {
        return Overflow::Clip;
    }

    /** 文本框恒裁：文本比盒宽是常态（长文本 + 光标），不裁就会画到相邻控件上 */
    #[\Override]
    public function clipsOverflow(): bool
    {
        return true;
    }

    /** 解析后的盒样式（`@internal` 冒烟 / 调试：断言"明暗换肤改表不改控件"） */
    public function boxStyle(): BoxStyle
    {
        return $this->chrome->box;
    }

    /** 实际显示的文本（空值 ⇒ 显示占位符） */
    private function shownText(): string
    {
        $display = $this->displayText();

        return $display === '' ? $this->placeholder : $display;
    }

    /**
     * 绘制源。遮蔽时换成等码位数的圆点串；`$this->text` 始终是原文，
     * 公开的字节偏移契约（构造参数、offsetAt、caretRect）也始终是原文偏移。
     */
    private function displayText(): string
    {
        if (!$this->obscure || $this->text === '') {
            return $this->text;
        }

        return str_repeat(self::MASK_CHAR, count($this->maskBounds()) - 1);
    }

    /** 原文每个码位的结束字节边界：`[0, b1, …, strlen]` */
    private function maskBounds(): array
    {
        $out = [0];
        foreach (Utf8::decode($this->text) as $glyph) {
            $out[] = $glyph[1] + $glyph[2];
        }

        return $out;
    }

    /** 原文偏移 → 绘制串偏移 */
    private function toDisplayOffset(int $offset): int
    {
        if (!$this->obscure) {
            return $offset;
        }

        $offset = max(0, min($offset, strlen($this->text)));
        $n = 0;
        foreach ($this->maskBounds() as $bound) {
            if ($bound >= $offset) {
                break;
            }
            $n++;
        }

        return $n * strlen(self::MASK_CHAR);
    }

    /** 绘制串偏移 → 原文偏移（吸附到码位边界） */
    private function fromDisplayOffset(int $offset): int
    {
        $bounds = $this->maskBounds();
        $n = intdiv(max(0, $offset), strlen(self::MASK_CHAR));

        return $bounds[min($n, count($bounds) - 1)];
    }

    protected function performLayout(BoxConstraints $constraints): Size
    {
        $inner = $constraints->deflate($this->chrome->insets);
        $maxWidth = $inner->hasBoundedWidth() ? $inner->maxWidth : INF;

        $this->paragraph = $this->metrics->layout($this->shownText(), $this->chrome->style, $maxWidth);

        // ★ 宽取"内容宽"而不是"可用宽"：字段在 Row 里要按内容宽参与分配，
        //   想要撑满的调用方用 Expanded 包（与 Button 的形态一致）。
        $contentWidth = $this->paragraph->width;
        if ($contentWidth > $maxWidth) {
            $contentWidth = $maxWidth;   // 超了 ⇒ 由 overflow() 的 Clip 裁掉
        }

        return $constraints->constrain($this->chrome->insets->inflate(new Size(
            $contentWidth,
            $this->chrome->lineHeight(),
        )));
    }

    protected function contentIntrinsicWidth(float $height): float
    {
        return $this->chrome->insets->horizontal()
            + $this->metrics->advance($this->shownText(), $this->chrome->style);
    }

    protected function contentIntrinsicHeight(float $width): float
    {
        return $this->chrome->insets->vertical() + $this->chrome->lineHeight();
    }

    public function visitChildren(callable $visitor): void
    {
    }

    /**
     * 插入符矩形（**盒内坐标**，已含内边距）。
     *
     * ★ `caretOffset` 为 `null`（不在编辑）时给"文本末尾"的位置 —— 那是下一个插入
     *   点会落的地方，不是随便一个值。
     */
    public function caretRect(): Rect
    {
        $offset = $this->caretOffset ?? strlen($this->text);

        return new Rect(
            $this->chrome->insets->left + $this->caretXAt($offset),
            $this->chrome->insets->top,
            $this->chrome->caretWidth,
            $this->chrome->lineHeight(),
        );
    }

    /**
     * 选区矩形（**盒内坐标**，已含内边距）；无选区 ⇒ `null`。
     *
     * ★ 与 `caretRect()` 共用 `advanceAt()`：插入符右边缘与选区右边缘必须是同一个
     *   换算，否则"选到插入符处"会差出亚像素级的缝。
     */
    public function selectionRect(): ?Rect
    {
        if ($this->selectionEnd <= $this->selectionStart) {
            return null;
        }

        $left = $this->caretXAt($this->selectionStart);
        $right = $this->caretXAt($this->selectionEnd);

        return new Rect(
            $this->chrome->insets->left + \min($left, $right),
            $this->chrome->insets->top,
            \abs($right - $left),
            $this->chrome->lineHeight(),
        );
    }

    /**
     * 盒内 x ⇒ 最近的插入点（字节偏移，恒字符边界）。
     *
     * ★ 判据是"哪个字符的**中点**更近"，与 `moveCaret()` 的吸附同向（不会把
     *   多字节字符切成半个）。指针拖动框选、以及"点一下落插入符"都用它。
     * ★ 换算只在 `offsetAtX()` 里写一次：表格的"双击落插入符"没有盒可问
     *   （编辑器要下一帧才建出来），必须能在**建盒之前**算同一个答案。
     */
    public function offsetAt(float $x): int
    {
        // 遮蔽时按圆点串量 x，再换算回原文偏移：调用方（指针框选 / 表格编辑）
        // 拿到的仍是原文的 UTF-8 字节偏移。
        $localX = $x - $this->chrome->insets->left;
        $display = $this->paragraph !== null
            ? self::indexAtMidpoint($this->paragraph, $localX)
            : self::offsetAtX($this->displayText(), $this->chrome->style, $localX, $this->metrics);

        return $this->obscure ? $this->fromDisplayOffset($display) : $display;
    }

    /**
     * `TextInputBox`：盒内 `(x, y)` ⇒ 插入点。
     *
     * ★ `y` **被忽略**：单行框只有一个字符间隙序列，点在上边还是下边都是同一个
     *   落点。这不是偷懒 —— 单行输入框里"点空了"没有语义（用户可以点框内任何
     *   高度来定位）。
     */
    #[\Override]
    public function offsetAtPoint(float $x, float $y): int
    {
        return $this->offsetAt($x);
    }

    /**
     * **文本区内** x ⇒ 最近的插入点（字节偏移，恒字符边界）—— `offsetAt()` 的唯一实现。
     *
     * ★ 静态是为了"还没建盒"的调用方（表格双击：指针落在哪一格、插入符该在哪个
     *   字符之间，必须在 `beginEdit()` 那一刻就定下来，而编辑盒要下一帧才存在）。
     *   两条路共用这一个换算 ⇒ 不会出现"点下去落这儿、盒子画在那儿"。
     * ★ `$x <= 0` ⇒ 0（左缘之前一律落到开头）；超出末字 ⇒ `strlen()`。
     */
    public static function offsetAtX(
        string $text,
        TextStyle $style,
        float $x,
        TextMetricsProvider $metrics,
    ): int {
        if ($text === '') {
            return 0;
        }

        // 走真实排版：RTL / bidi 的视觉顺序只有段落几何知道
        return self::indexAtMidpoint($metrics->layout($text, $style, INF), $x);
    }

    /**
     * 文本区内 x ⇒ 最近插入点（按字形**中点**吸附，RTL 按视觉左右映射逻辑字节）。
     */
    private static function indexAtMidpoint(Paragraph $paragraph, float $x): int
    {
        if ($paragraph->lines === []) {
            return 0;
        }
        $line = $paragraph->lines[0];
        $pen = $line->offsetX;
        foreach ($line->runs as $run) {
            $rtl = $run->isRtl();
            foreach ($run->glyphs as $glyph) {
                $end = $pen + $glyph->advance;
                $start = $glyph->cluster;
                $clusterEnd = $glyph->clusterEnd();
                if ($x < $pen) {
                    return $rtl ? $clusterEnd : $start;
                }
                if ($x < $end) {
                    $mid = $pen + $glyph->advance * 0.5;
                    if ($rtl) {
                        return $x < $mid ? $clusterEnd : $start;
                    }

                    return $x < $mid ? $start : $clusterEnd;
                }
                $pen = $end;
            }
        }

        return $paragraph->style->direction === TextDirection::Rtl
            ? $line->textStart
            : $line->textStart + $line->textLength;
    }

    /** 字节偏移 ⇒ 文本区内 x（RTL 走段落视觉几何） */
    private function caretXAt(int $offset): float
    {
        $display = $this->toDisplayOffset($offset);
        if ($this->paragraph !== null) {
            return $this->paragraph->caretX($display);
        }

        return $this->metrics->advance(
            substr($this->displayText(), 0, $display),
            $this->chrome->style,
        );
    }

    /**
     * 字节偏移 ⇒ **文本区内**的 x（已减去左内边距）。
     *
     * ★ `caretRect()` / `selectionRect()` / `paint()` 共用它 ⇒ 「插入符右边缘」与
     *   「选区右边缘」不可能算出两个值。偏移夹取到 `[0, strlen]`。
     */
    private function advanceAt(int $offset): float
    {
        if ($offset < 0) {
            $offset = 0;
        }
        if ($offset > strlen($this->text)) {
            $offset = strlen($this->text);
        }

        return $this->metrics->advance(
            substr($this->displayText(), 0, $this->toDisplayOffset($offset)),
            $this->chrome->style,
        );
    }

    /** @internal 冒烟 / 调试：解析后的字号（主题 → 这里） */
    public function styleSize(): float
    {
        return $this->chrome->style->size;
    }

    /** @internal 冒烟 / 调试：解析后的完整样式（正文色在 `argb` 里，不是第二个参数） */
    public function style(): TextStyle
    {
        return $this->chrome->style;
    }

    /** @internal 冒烟 / 调试：解析后的完整外观（井 / 内边距 / 插入符 / 选区） */
    public function inputChrome(): TextInputChrome
    {
        return $this->chrome;
    }

    /** @internal 冒烟 / 调试：当前显示的是占位符还是真实文本 */
    public function isShowingPlaceholder(): bool
    {
        return $this->text === '' && $this->placeholder !== '';
    }

    /** 反馈落在边框上（描边，不填满整盒）：井底与 `Hover` token 太近，填充叠色看不见 */
    #[\Override]
    protected function interactionStrokeWidth(): float
    {
        return $this->chrome->box->borderWidth;
    }

    protected function paintContent(Canvas $canvas): void
    {
        // ★ 裁剪由基类 `RenderBox::paint()` 统一兑现（`clipsOverflow()` 恒真）；
        //   chrome 已搬进 `paintOwnChrome()`（在裁剪之外），这里只剩内容。
        $canvas->save();
        $canvas->translate($this->chrome->insets->left, $this->chrome->insets->top);

        if ($this->paragraph !== null && $this->paragraph->lineCount() > 0) {
            $color = $this->text === '' ? $this->chrome->placeholderColor : TextPaint::color($this->chrome->style);

            $canvas->drawParagraph($this->paragraph, Paint::fill($color), 0.0, 0.0);
        }

        // 选区画在文本**下面**：先铺色，再落字 —— 高亮是背景，不是前景
        // （否则选中的字符会被同色墨盖掉，变成"看得见选了一块、看不出选了什么"）。
        $selection = $this->selectionRect();
        if ($selection !== null) {
            $canvas->drawRect(
                new Rect(
                    $selection->left - $this->chrome->insets->left,
                    $selection->top - $this->chrome->insets->top,
                    $selection->width,
                    $selection->height,
                ),
                Paint::fill($this->chrome->selectionColor),
            );
        }

        if ($this->caretOffset !== null) {
            $caret = $this->caretRect();
            $canvas->drawRect(
                new Rect(
                    $caret->left - $this->chrome->insets->left,
                    $caret->top - $this->chrome->insets->top,
                    $caret->width,
                    $caret->height,
                ),
                Paint::fill($this->chrome->caretColor),
            );
        }

        $canvas->restore();
    }
}
