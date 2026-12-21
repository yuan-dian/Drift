<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Layout\Traits\PaintsOwnBoxChrome;
use Drift\Layout\Traits\ScrollBarHostDefaults;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Canvas;
use Drift\Rendering\Color;
use Drift\Rendering\Paint;
use Drift\Text\Paragraph;
use Drift\Text\TextMetricsProvider;
use Drift\Text\TextStyle;

/**
 * 多行输入框的盒（对应单行版 `RenderTextField`）。
 * 垂直滚动：偏移是 readonly 构造参数（盒每帧重造，State 只夹下界 0）。
 * 本盒实现 `ScrollBarHost`，与 `RenderScrollView` / `RenderTable` 同一接口，
 * 所以 `ScrollBarFade` / `ScrollInputRouter` 不必认识"多行输入"。
 * ★ 条栏宽**恒定预留**（从文本可用宽度里扣）：折行宽度布局期就要定，按"这一帧
 *   溢出了吗"决定扣不扣是循环依赖，临界点会抖一帧。
 * @api
 */
final class RenderTextArea extends RenderBox implements TextInputBox, ScrollBarHost
{
    use PaintsOwnBoxChrome;
    use ScrollBarHostDefaults;

    private ?Paragraph $paragraph = null;

    /** 本次布局算出的最大可滚距离（`0` = 内容装得下） */
    private float $maxScroll = 0.0;

    /**
     * @param TextInputChrome $chrome 井与外观点这一份：外观只在换主题 / 换状态时变，
     *                                与每帧都可能变的内容、插入符、滚动量分开
     */
    public function __construct(
        private readonly string $text,
        private readonly TextInputChrome $chrome,
        private readonly string $placeholder,
        private readonly ?int $caretOffset,
        private readonly int $selectionStart,
        private readonly int $selectionEnd,
        private readonly TextMetricsProvider $metrics,
        /** 至少这么高（`minLines` 折算成像素）—— 空文本的框不该塌成一行以下 */
        private readonly float $minHeight = 0.0,
        /**
         * **固定框高**（`TextArea::lines()` 折算成像素，含内边距）；`0` = 按内容长。
         * ★ 它同时是上限与下限：给定 5 行就是 5 行高，内容更短也不缩 —— 框高是布局
         *   决定而非内容决定。没有它，多行框只能被内容撑开，永远滚不起来。
         */
        private readonly float $fixedHeight = 0.0,
        /** 已夹下界、**未夹上界**的滚动偏移（上界见 `appliedOffset()`） */
        private float $scrollOffset = 0.0,
        /** 滚动条色（主题 `Muted`，与 `ScrollView` 同一个 token） */
        private readonly Color $thumb = new Color(0, 0, 0, 0),
        /** 滚动条透明度（`ScrollBarFade` 每帧推；**不是** readonly） */
        private float $barOpacity = 1.0,
        /**
         * 这一帧要把哪个偏移处的插入符滚进视口；`null` = 不跟随（用户在滚，别拉回来）。
         * ★ 是**构造参数**而非让 State 在 build 里改偏移：段落与视口高只有盒 layout
         *   后才有，build 期拿的是上一帧的盒（按旧文本排的段），问新插入符行位会差一行。
         *   决定权在 build、执行权在 layout：State 知道插入符变没变，盒在 layout 完对齐。
         */
        private readonly ?int $revealCaret = null,
        /** 未提交组字区间（字节偏移）；`null` = 无组字 */
        private readonly ?int $composingStart = null,
        private readonly ?int $composingEnd = null,
    ) {
    }

    /**
     * 就地改滚动偏移，返回**夹取后**的值（`ScrollBarHost` 的接口方法）。
     * 不在 Widget 层改：偏移一变就重建 Widget 树会跑一遍调和；这里只改字段 + 标重绘。
     * 认不得的轴返回 `0.0`（接口纪律，同 `RenderScrollView`）：调用方按 `scrollAxes()` 循环。
     */
    public function setScrollOffset(Axis $axis, float $value): float
    {
        if ($axis !== Axis::Vertical) {
            return 0.0;
        }

        $this->scrollOffset = $value;

        if (!$this->hasSize()) {
            return $value;
        }

        $this->markPaintChanged();

        return $this->applied();
    }

    /** @internal 见 `ScrollBarHost` —— 多行输入只有竖向 */
    public function scrollAxes(): array
    {
        return [Axis::Vertical];
    }

    /** 文本框恒裁：内容比视口高是常态（否则会画到相邻控件上） */
    #[\Override]
    public function overflow(): Overflow
    {
        return Overflow::Clip;
    }

    #[\Override]
    public function clipsOverflow(): bool
    {
        return true;
    }

    /** 该轴实际生效的偏移（已按 `maxScroll` 夹取） */
    public function appliedOffset(Axis $axis): float
    {
        return $axis === Axis::Vertical ? $this->applied() : 0.0;
    }

    /** @internal 见 `ScrollBarHost` —— 竖向可见区要扣内边距（`viewportHeight()`） */
    public function pageStep(Axis $axis): float
    {
        return $axis === Axis::Vertical ? $this->viewportHeight() : 0.0;
    }

    /** 本轴的实际偏移（内部用：绘制 / 命中不必为一个轴去走接口） */
    private function applied(): float
    {
        return min(max(0.0, $this->scrollOffset), $this->maxScroll);
    }

    /** 内容总高（含内边距，至少 `minHeight`）—— State 用它做插入符跟随 */
    public function contentHeight(): float
    {
        $paragraph = $this->paragraph?->height ?? $this->chrome->lineHeight();

        return $this->chrome->insets->vertical() + max($paragraph, $this->minHeight);
    }

    /** 该轴的可滚动上限（布局后才有意义；`0` = 不滚） */
    public function maxScroll(Axis $axis): float
    {
        return $axis === Axis::Vertical ? $this->maxScroll : 0.0;
    }

    /**
     * 可视区高度（**扣掉内边距**；未布局 ⇒ `0`）。
     * 必须公开：`size` 是 protected，State 侧算"插入符越界了吗"要它；
     * 返回扣过内边距的净高度（`caretRect()` 的 y 里那段内边距已算进去）。
     */
    public function viewportHeight(): float
    {
        if (!$this->hasSize()) {
            return 0.0;
        }

        return max(0.0, ($this->size?->height ?? 0.0) - $this->chrome->insets->vertical());
    }

    /** 内容区上边缘（= 上内边距）—— 插入符 / 选区矩形的 y 都从这里往下算 */
    public function contentTop(): float
    {
        return $this->chrome->insets->top;
    }

    /** 内容区左边缘（= 左内边距）—— "文本右缘有没有越过条栏"要拿它换算 */
    public function contentLeft(): float
    {
        return $this->chrome->insets->left;
    }

    private function shownText(): string
    {
        return $this->text === '' ? $this->placeholder : $this->text;
    }

    /** 段落（布局后才有）；State 要用它做行级移动 */
    public function textParagraph(): ?Paragraph
    {
        return $this->paragraph;
    }

    protected function performLayout(BoxConstraints $constraints): Size
    {
        $inner = $constraints->deflate($this->chrome->insets);
        // 条栏宽常驻预留（见类注释）：折行宽度布局期就要定，不能等"这一帧溢出了"再扣。
        $maxWidth = $inner->hasBoundedWidth()
            ? max(0.0, $inner->maxWidth - ScrollBarGeometry::THICKNESS - ScrollBarGeometry::MARGIN)
            : INF;

        $this->paragraph = $this->metrics->layout($this->shownText(), $this->chrome->style, $maxWidth, true);

        // 多行是**块级**：有界宽就撑满（与单行"按内容宽参与 Row 分配"相反）；
        //   无界时才退回内容宽，否则空的多行框会在 `Row` 里塌成 0 宽。
        $width = $inner->hasBoundedWidth() ? $inner->maxWidth : $this->paragraph->width;

        // 自然高是**段落高**（内容多长就是多长），不是行高；`minHeight` 只是空文本下限，
        // 两者取大。写反了的现象是"多行框永远只有 minLines 高，多出的部分被裁且滚不动"。
        $natural = $this->chrome->insets->vertical() + max($this->paragraph->height, $this->minHeight);

        // 固定框高（`lines()`）优先：它是布局决定，不随内容变（见构造参数注释）。
        $target = $this->fixedHeight > 0.0 ? $this->fixedHeight : $natural;
        $height = $constraints->constrain(new Size($width, $target))->height;

        // 内容装不下 ⇒ 可滚；视口高扣掉内边距
        $viewport = max(0.0, $height - $this->chrome->insets->vertical());
        $this->maxScroll = max(0.0, $this->paragraph->height - $viewport);

        // 插入符跟随就在这一帧完成：此时段落与 `maxScroll` 都是本帧值，`applied()` 已夹取，
        // 算出的偏移本帧 paint 即用。State 只在 build 时回答"要不要跟随、跟到哪"。
        // 用局部 `$viewport` 而非 `viewportHeight()`：后者读 `$this->size`，在这里是上一帧值。
        if ($this->revealCaret !== null) {
            $caret = $this->caretRectAt($this->revealCaret);
            $top = $this->chrome->insets->top;
            $bottom = $top + $viewport;

            if ($caret->top < $top) {
                $this->scrollOffset = max(0.0, $this->applied() + $caret->top - $top);
            } elseif ($caret->top + $caret->height > $bottom) {
                $this->scrollOffset = $this->applied() + $caret->top + $caret->height - $bottom;
            }
        }

        return $constraints->constrain(new Size($width, $height));
    }

    protected function contentIntrinsicWidth(float $height): float
    {
        return $this->chrome->insets->horizontal() + $this->metrics->advance($this->shownText(), $this->chrome->style);
    }

    protected function contentIntrinsicHeight(float $width): float
    {
        if ($this->fixedHeight > 0.0) {
            return $this->fixedHeight;
        }

        return $this->chrome->insets->vertical() + max($this->chrome->lineHeight(), $this->minHeight);
    }

    public function visitChildren(callable $visitor): void
    {
    }

    /**
     * 插入符矩形（**盒内坐标**，已含内边距与滚动偏移）。
     * 高度取**整行高**（不是字号）：空行、行首行尾都要有可见的插入符。
     * 未编辑（`caretOffset === null`）⇒ 落在**文本末**：这是"这里有个编辑位置"的
     * 占位（IME 候选窗要一个几何），不是"插入符在末尾"。问"当前插入符在哪"用
     * `caretRectAt()` —— 两个语义混用会出真 bug。
     */
    public function caretRect(): Rect
    {
        return $this->caretRectAt($this->caretOffset ?? strlen($this->text));
    }

    /**
     * **指定偏移**处的插入符矩形（盒内坐标，已含内边距与滚动偏移）。
     * 必须与 `caretRect()` 分开：盒是上一帧布局的产物，点进输入框那帧盒还是"未编辑"
     * 的（`caretOffset === null`），`caretRect()` 兜底给文本末尾 ⇒ 视口滚到底、真实
     * 插入符在第 3 行，下一帧盒换了才纠正。「画/报候选窗」要"有没有编辑位置"，
     * 「滚动跟随」要"插入符在哪"，两条语义、两个入口。
     * 传 `$offset` 而非读字段，调用方不必等盒更新（State 侧自有当前插入符）。
     */
    public function caretRectAt(int $offset): Rect
    {
        $x = $this->paragraph?->caretX($offset) ?? 0.0;
        $line = $this->paragraph?->lineIndexAt($offset) ?? 0;
        $lineRect = $this->paragraph?->lineRect($line) ?? new Rect(0.0, 0.0, 0.0, $this->chrome->lineHeight());

        return new Rect(
            $this->chrome->insets->left + $x,
            $this->chrome->insets->top + $lineRect->top - $this->applied(),
            $this->chrome->caretWidth,
            $lineRect->height > 0.0 ? $lineRect->height : $this->chrome->lineHeight(),
        );
    }

    /**
     * 选区矩形（**每行一段**，盒内坐标）；无选区 ⇒ 空数组。
     * 空行段宽度为 0（段落层不知插入符多粗）⇒ 这里补到 `caretWidth`，
     * 否则"选中含空行"会少一条细高亮，看起来像漏了。
     * @return list<Rect>
     */
    public function selectionRects(): array
    {
        if ($this->selectionEnd <= $this->selectionStart || $this->paragraph === null) {
            return [];
        }

        $rects = [];
        foreach ($this->paragraph->selectionRects($this->selectionStart, $this->selectionEnd) as $rect) {
            $rects[] = new Rect(
                $this->chrome->insets->left + $rect->left,
                $this->chrome->insets->top + $rect->top - $this->applied(),
                max($rect->width, $this->chrome->caretWidth),
                $rect->height > 0.0 ? $rect->height : $this->chrome->lineHeight(),
            );
        }

        return $rects;
    }

    /**
     * 预编辑串下划线：按行拆成 1px 底线矩形（盒内坐标，已含内边距与滚动偏移）。
     * @return list<Rect>
     */
    private function composingRects(): array
    {
        if ($this->paragraph === null || $this->composingStart === null || $this->composingEnd === null
            || $this->composingEnd <= $this->composingStart) {
            return [];
        }

        $rects = [];
        foreach ($this->paragraph->selectionRects($this->composingStart, $this->composingEnd) as $rect) {
            $rects[] = new Rect(
                $this->chrome->insets->left + $rect->left,
                $this->chrome->insets->top + $rect->top - $this->applied() + $rect->height - 1.0,
                \max(1.0, $rect->width),
                1.0,
            );
        }

        return $rects;
    }

    /**
     * 盒内 `(x, y)` ⇒ 最近的插入点（字节偏移，恒字符边界）。
     * `y` 要**加上滚动偏移**才回到内容坐标 —— 少了这步的现象是"滚动后点哪儿都落错行"。
     */
    public function offsetAt(float $x, float $y): int
    {
        if ($this->paragraph === null) {
            return 0;
        }

        return $this->paragraph->hitTestIndexAt(
            max(0.0, $x - $this->chrome->insets->left),
            $y - $this->chrome->insets->top + $this->applied(),
        );
    }

    /** `TextInputBox`：与 `offsetAt()` 同一份换算（多行**不能**忽略 `y`） */
    #[\Override]
    public function offsetAtPoint(float $x, float $y): int
    {
        return $this->offsetAt($x, $y);
    }

    /** @internal 冒烟 / 调试：解析后的盒样式 */
    public function boxStyle(): BoxStyle
    {
        return $this->chrome->box;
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

    /** @internal 断言用：当前滚动条透明度 */
    public function barOpacity(): float
    {
        return $this->barOpacity;
    }

    /** 反馈落在边框上（描边，不填满整盒）：井底与 `Hover` token 太近，填充叠色看不见 */
    #[\Override]
    protected function interactionStrokeWidth(): float
    {
        return $this->chrome->box->borderWidth;
    }

    protected function paintContent(Canvas $canvas): void
    {
        // `caretRect()` / `selectionRects()` 已扣过滚动偏移（盒内视口坐标），
        // 所以只把**文字**上移：再 translate 一次会让光标/选区比文字多滚一段。
        $canvas->save();

        // **选区在文本之前**：高亮是背景，反过来"选中一块却看不出选了什么"（混色不透明盖字形）。
        foreach ($this->selectionRects() as $selection) {
            $canvas->drawRect($selection, Paint::fill($this->chrome->selectionColor));
        }

        if ($this->paragraph !== null && $this->paragraph->lineCount() > 0) {
            $color = $this->text === '' ? $this->chrome->placeholderColor : TextPaint::color($this->chrome->style);
            $canvas->drawParagraph(
                $this->paragraph,
                Paint::fill($color),
                $this->chrome->insets->left,
                $this->chrome->insets->top - $this->applied(),
            );
        }

        foreach ($this->composingRects() as $underline) {
            $canvas->drawRect($underline, Paint::fill($this->chrome->caretColor));
        }

        if ($this->caretOffset !== null) {
            $canvas->drawRect($this->caretRect(), Paint::fill($this->chrome->caretColor));
        }

        $canvas->restore();

        // 条画在 `restore()` **之后**：它是视口坐标系的东西，跟着内容平移会在
        //   offset=max 时整条飞出盒外被裁干净（与 `RenderScrollView` 同一条）。
        $this->paintScrollbar($canvas, Axis::Vertical);
    }
}
