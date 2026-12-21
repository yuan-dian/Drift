<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Errors;
use Drift\Geometry\Axis;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Input\KeyEvent;
use Drift\Input\TextIntent;
use Drift\Input\TextKeymap;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderTextArea;
use Drift\Text\Paragraph;
use Drift\Widget\Animation\Curve;
use Drift\Widget\Traits\ScrollControllerHost;
use Drift\Widget\Traits\SingleAxisScrollHost;

/**
 * `TextArea` 的纯 UI 态（多行特有）。
 * 「焦点 / 通知 / 重画 / 编辑键」在 `EditableTextState`（与 `TextFieldState` 共用），
 * 本类只加**多行特有**的四件事：
 * ① `Enter` 换行、`Ctrl+Enter` 提交（单行里 `Enter` 无本职）；
 * ② 上下移行**按目标列**（单行只有一行，无"列"）；
 * ③ `Home` / `End` = 行首行尾（单行里即文本首尾）；
 * ④ 垂直滚动 + 插入符跟随（单行高度恒为一行，无滚动）。
 * ★ **目标列（goal column）**：连续上下移动时列要**保持**，不是从当前行尾重新出发。
 *   没有它：光标在长行右端按 ↓ 落短行行尾，再按 ↓ 停短列上，用户感觉"光标斜着跑"。
 *   任何其他编辑动作都把它清掉。
 * @api
 */
final class TextAreaState extends EditableTextState implements Scrollable, ScrollMetrics
{
    use SingleAxisScrollHost;

    use ScrollControllerHost;

    /** 上下移行时保持的列（逻辑像素）；`null` = 本次上下移是序列的第一步 */
    private ?float $goalX = null;

    private ?ScrollLane $lane = null;

    /** 外部句柄（`ScrollControllerHost` 只读写、不声明） */
    private ?ScrollController $boundController = null;

    /**
     * 上次对准过的**编辑位置**指纹：`[插入符, 选区起, 选区终]`。
     * ★ `null` = 还没对准过（首帧 / 刚退出编辑）。它是 `caretRevealOffset()` 的门控，
     *   也是"用户滚动"与"插入符跟随"能共存的开关。
     */
    private ?array $revealedAt = null;

    #[\Override]
    protected function controlledValue(): string
    {
        return $this->area()->valueText();
    }

    #[\Override]
    protected function adoptValue(Widget $widget): void
    {
        if (!$widget instanceof TextArea) {
            return;
        }

        $this->draft()->setText($widget->valueText());
    }

    #[\Override]
    public function initState(): void
    {
        parent::initState();
        $this->bindScrollController();
    }

    #[\Override]
    public function dispose(): void
    {
        $this->unbindScrollController();
        parent::dispose();
    }

    /** @internal 声明变了就换绑（换句柄 / 摘句柄都走这里） */
    #[\Override]
    public function didUpdateWidget(Widget $widget): void
    {
        parent::didUpdateWidget($widget);
        $this->bindScrollController();
    }

    #[\Override]
    protected function notifyChanged(string $text): void
    {
        $handler = $this->area()->changedHandler();
        if ($handler !== null) {
            $handler($text);
        }
    }

    // ── 行级按键 ────────────────────────────────────────────────────────

    #[\Override]
    protected function interceptKey(KeyEvent $event): bool
    {
        $chord = $event->chord;

        // 行级动作要段落信息，只有这里能执行；其余动作落回 TextKeymap。
        $intent = TextKeymap::intentOf($chord);
        if ($intent !== null && $intent->isLineScoped()) {
            // 行级移动换了列基准，目标列不能跨过去（否则 Home 后 ↓ 会斜着跑）。
            $this->goalX = null;

            return $this->applyLineIntent($intent);
        }

        // 上下移是**唯一**保留目标列的键（翻页也是行移动，同样保留）；其余任何键都把它清掉
        $vertical = $chord->key === 'Up' || $chord->key === 'Down'
            || $chord->key === 'PageUp' || $chord->key === 'PageDown'
            || ($chord->control && ($chord->key === 'N' || $chord->key === 'P'));
        if (!$vertical) {
            $this->goalX = null;
        }

        if ($chord->key === 'Enter') {
            // ★ `Ctrl+Enter` = 提交，其余（含 `Shift+Enter`）= 换行。
            //   没接 `onSubmitted()` ⇒ **不吞** `Ctrl+Enter`（交给加速键），
            //   否则应用绑的"提交"命令会被没有消费者的控件挡掉。
            if ($chord->ctrl) {
                $handler = $this->area()->submittedHandler();
                if ($handler === null) {
                    return false;
                }
                $handler($this->text());

                return true;
            }

            if ($chord->alt) {
                return false;   // `Alt+Enter` 归应用
            }

            $this->settle($this->draft()->insert("\n"));

            return true;
        }

        if ($vertical) {
            if ($chord->key === 'PageUp' || $chord->key === 'PageDown') {
                $this->moveVerticalByPage($chord->key === 'PageDown' ? 1 : -1, $chord->shift);
            } else {
                $this->moveVertical($chord->key === 'Down' || $chord->key === 'N' ? 1 : -1, $chord->shift);
            }

            return true;
        }

        return false;
    }

    /** `MoveLine*` / `SelectLine*` / `DeleteToLine*`：只有多行框有"行"这一层。 */
    private function applyLineIntent(TextIntent $intent): bool
    {
        switch ($intent) {
            case TextIntent::MoveLineStart:
                $this->moveToLineEdge(false, false);

                return true;
            case TextIntent::MoveLineEnd:
                $this->moveToLineEdge(true, false);

                return true;
            case TextIntent::SelectLineStart:
                $this->moveToLineEdge(false, true);

                return true;
            case TextIntent::SelectLineEnd:
                $this->moveToLineEdge(true, true);

                return true;
            case TextIntent::DeleteToLineStart:
                return $this->deleteToLineStart();
            case TextIntent::DeleteToLineEnd:
                return $this->deleteToLineEnd();
            default:
                return false;
        }
    }

    /**
     * 翻一页：行数 = 视口高 ÷ 行高（至少 1 行），落在同一列。
     *
     * ★ 行数**量**出来而不是写死：字号 / DPI / 行高主题一改，常量立刻错。
     * ★ 盒没挂（首帧前）⇒ 退化成一行，与 `moveVertical()` 同口径：不崩、不猜。
     */
    private function moveVerticalByPage(int $direction, bool $extend): void
    {
        $paragraph = $this->paragraph();
        if ($paragraph === null || $paragraph->lineCount() === 0) {
            return;
        }

        $line = $paragraph->lineIndexAt($this->draft()->caretOffset());
        $lineHeight = $paragraph->lineRect($line)->height;
        $size = $this->box()?->size();
        $viewHeight = $size === null ? 0.0 : $size->height;

        $rows = 1;
        if ($lineHeight > 0.0 && $viewHeight > 0.0) {
            $rows = max(1, (int) \floor($viewHeight / $lineHeight));
        }

        $this->moveVertical($direction * $rows, $extend);
    }

    /**
     * 上下移一行，**落到同一列**。
     * 到顶 / 到底 ⇒ 去文本首 / 文本末（与主流编辑器一致）。
     * 段落取自**上一次布局**的盒：上下移不改文本 ⇒ 那份几何仍正确；首帧前无盒则不动作。
     */
    private function moveVertical(int $delta, bool $extend): void
    {
        $paragraph = $this->paragraph();
        if ($paragraph === null) {
            return;
        }

        $draft = $this->draft();
        $offset = $draft->caretOffset();
        $line = $paragraph->lineIndexAt($offset);
        $target = $line + $delta;

        if ($target < 0) {
            $this->settle($extend ? $draft->extendSelectionTo(0) : $draft->moveCaret(0));

            return;
        }
        if ($target >= $paragraph->lineCount()) {
            $end = strlen($draft->text());
            $this->settle($extend ? $draft->extendSelectionTo($end) : $draft->moveCaret($end));

            return;
        }

        // 目标列在**第一次**上下移时定下来，序列内不再变 —— 这就是 goal column
        $x = $this->goalX ?? $paragraph->caretX($offset);
        $this->goalX = $x;

        $rect = $paragraph->lineRect($target);
        $hit = $paragraph->indexAt($x, $rect->top + $rect->height * 0.5);

        $this->settle($extend ? $draft->extendSelectionTo($hit) : $draft->moveCaret($hit));
    }

    /**
     * `Home` / `End`：**行首 / 行尾**；已在边界 ⇒ 跳到文本首 / 末。
     * 再按一次去全文两端：用户在多行框按 `Home` 常是"回到开头"的意图，只落行首会
     * 让人以为键坏了。
     */
    private function moveToLineEdge(bool $toEnd, bool $extend): void
    {
        $paragraph = $this->paragraph();
        if ($paragraph === null) {
            return;
        }

        $draft = $this->draft();
        $offset = $draft->caretOffset();
        $line = $paragraph->lines[$paragraph->lineIndexAt($offset)];
        $lineStart = $line->textStart;
        $lineEnd = $line->textStart + $line->textLength;

        if ($toEnd) {
            $target = $offset === $lineEnd ? strlen($draft->text()) : $lineEnd;
        } else {
            $target = $offset === $lineStart ? 0 : $lineStart;
        }

        $this->settle($extend ? $draft->extendSelectionTo($target) : $draft->moveCaret($target));
    }

    /** ⌘Backspace：删到行首（不含换行）。已在行首也吞，不跨行。 */
    private function deleteToLineStart(): bool
    {
        $paragraph = $this->paragraph();
        if ($paragraph === null) {
            return false;
        }

        $draft = $this->draft();
        $offset = $draft->caretOffset();
        $line = $paragraph->lines[$paragraph->lineIndexAt($offset)];
        $lineStart = $line->textStart;
        if ($lineStart >= $offset) {
            // 边界也吞：返回 false 会让 TextKeymap 把它降级成"删到文档首"，跨行删。
            return true;
        }

        $this->settle($draft->deleteBackwardTo($lineStart));

        return true;
    }

    /** ⌃K / ⌘Delete：删到行尾（不含换行）。已在行尾也吞，不跨行。 */
    private function deleteToLineEnd(): bool
    {
        $paragraph = $this->paragraph();
        if ($paragraph === null) {
            return false;
        }

        $draft = $this->draft();
        $offset = $draft->caretOffset();
        $line = $paragraph->lines[$paragraph->lineIndexAt($offset)];
        $lineEnd = $line->textStart + $line->textLength;
        if ($lineEnd <= $offset) {
            // 边界也吞：返回 false 会让 TextKeymap 把它降级成"删到文档尾"，跨行删。
            return true;
        }

        $this->settle($draft->deleteForwardTo($lineEnd));

        return true;
    }

    // ── 滚动（`Scrollable`）──────────────────────────────────────────────

    /**
     * 滚动 Δ（正 = 内容上移）。夹取与"回写盒夹过的值"在 `ScrollLane`（与
     * `ScrollView` / `LazyList` / `Table` 共用一份）。
     */
    public function scrollBy(float $delta): void
    {
        /** @var RenderTextArea|null $box */
        $box = $this->box();

        $this->lane()->move(
            $delta,
            static fn(float $value): float => $box === null
                ? $value
                : $box->setScrollOffset(Axis::Vertical, $value),
        );

        // 唯一的写入口 ⇒ 句柄通知只挂这里（滑行动画帧也经此处落地）。
        // 不判"真动没动"：去重是 `ScrollController::sync()` 的事。
        $this->syncController();
    }

    /** 单轴容器：交叉轴什么都不做（`Scrollable` 的接口纪律） */
    public function scrollByAxis(Axis $axis, float $delta): void
    {
        if ($axis !== Axis::Vertical) {
            return;
        }

        $this->scrollBy($delta);
    }

    /** 滚轮专用：摊成若干帧（`ScrollLane::glide()`） */
    public function glideByAxis(Axis $axis, float $delta): void
    {
        if ($axis !== Axis::Vertical) {
            return;
        }

        $this->lane()->glide($delta);
    }

    // ── 绝对位置（`ScrollMetrics`：读屏 / 外部句柄 / 翻页键兜底）──────────

    /**
     * 外部句柄。每次问 Widget：句柄是应用声明的，State 不缓存第二份。
     */
    protected function scrollController(): ?ScrollController
    {
        return $this->area()->controllerValue();
    }

    /** 单轴（竖向） */
    public function scrollAxes(): array
    {
        return [Axis::Vertical];
    }

    public function offset(): float
    {
        return $this->offsetOn(Axis::Vertical) ?? 0.0;
    }

    /** 横向不是本容器的轴 ⇒ `null`（不是"在顶端"） */
    public function offsetOn(Axis $axis): ?float
    {
        return $axis === Axis::Vertical ? $this->lane()->offset() : null;
    }

    public function maxOffset(): float
    {
        return $this->maxOffsetOn(Axis::Vertical) ?? 0.0;
    }

    /** 能滚到的上限（盒没挂 ⇒ 0，调用方据此当成"没有可滚"） */
    public function maxOffsetOn(Axis $axis): ?float
    {
        if ($axis !== Axis::Vertical) {
            return null;
        }

        $box = $this->box();

        return $box === null ? 0.0 : $box->maxScroll(Axis::Vertical);
    }

    public function scrollTo(float $offset): void
    {
        $this->scrollToOn(Axis::Vertical, $offset);
    }

    /** 滚到绝对偏移（用 Δ 表达 ⇒ 夹取仍只有 `ScrollLane::move()` 一条路径） */
    public function scrollToOn(Axis $axis, float $offset): void
    {
        if ($axis !== Axis::Vertical) {
            return;
        }

        $this->scrollBy($offset - $this->lane()->offset());
    }

    public function animateTo(float $offset, float $durationMs, Curve $curve): void
    {
        $this->animateToOn(Axis::Vertical, $offset, $durationMs, $curve);
    }

    public function animateToOn(Axis $axis, float $offset, float $durationMs, Curve $curve): void
    {
        if ($axis !== Axis::Vertical) {
            return;
        }

        $this->lane()->animateTo($offset, $durationMs, $curve);
    }

    public function scrollAxis(): Axis
    {
        return Axis::Vertical;
    }

    /**
     * 视口取**可见区**（扣内边距）—— 与 `RenderTextArea::pageStep()` 同口径。
     * 盒没挂 ⇒ 零尺寸：调用方据此不吞键、不算"主视口"。
     */
    public function viewportExtent(): Size
    {
        $box = $this->box();
        if ($box === null) {
            return Size::zero();
        }

        $size = $box->size();
        if ($size === null) {
            return Size::zero();
        }

        return new Size($size->width, $box->viewportHeight());
    }

    /** 把**内容坐标**里的矩形滚进视口（`FocusManager::revealFocused()` 用） */
    public function ensureVisible(Rect $target, float $margin = 8.0): void
    {
        $box = $this->box();
        if ($box === null || !$box->hasSize()) {
            return;
        }

        $viewport = $box->viewportHeight();
        $offset = $box->appliedOffset(Axis::Vertical);
        // `$target` 是**内容坐标**（与滚动偏移无关）⇒ 直接和偏移比，不掺内边距
        if ($target->top - $margin < $offset) {
            $this->scrollBy($target->top - $margin - $offset);
        } elseif ($target->top + $target->height + $margin > $offset + $viewport) {
            $this->scrollBy($target->top + $target->height + $margin - $viewport - $offset);
        }
    }

    // ── 渲染 ────────────────────────────────────────────────────────────

    /**
     * 插入符矩形（**窗口逻辑坐标**，盒内坐标已扣滚动偏移再经绝对原点换算）——
     * IME 候选窗的几何来源；与 `TextFieldState::caretRect()` 同契约。
     * 未挂盒 / 未布局 ⇒ `null`：壳收到"无插入符"会把候选框贴左上角，编造 `(0,0)` 更坏。
     */
    #[\Override]
    public function caretRect(): ?Rect
    {
        $box = $this->box();
        if ($box === null || !$box->hasSize()) {
            return null;
        }

        return $this->windowRect($box, $box->caretRect());
    }

    public function build(BuildContext $ctx): Widget
    {
        $this->textDirection = $ctx->textDirection();
        $area = $this->area();

        $box = TextAreaBox::make(
            $this->text(),
            $area->placeholderText(),
            $this->isEditing() ? $this->caretOffset() : null,
            $this->selectionStart(),
            $this->selectionEnd(),
            $area->minLinesValue(),
            $area->linesValue(),
            $this->lane()->offset(),
            $this->lane()->fade()->opacity(),
            $this->caretRevealOffset(),
            $this->draft()->composingStart(),
            $this->draft()->composingEnd(),
        );

        $label = $area->labelText();
        if ($label === null) {
            return $box;
        }

        return Column::make()->spacing(4.0)->children([
            Text::make($label)->caption(),
            $box,
        ]);
    }

    /**
     * 这一帧要不要把插入符滚进视口；要的话，跟到哪个偏移。
     * 返回 `null` = 不跟随（用户在滚 / 不在编辑态）。
     * 指纹（插入符 + 选区两端）是"用户滚动"与"插入符跟随"能共存的开关：
     * 没有它，任何一次 rebuild 都会把视口拽回插入符，用户"滚一半弹回去"。
     * 选区两端也进指纹：`Ctrl+A` / Shift+方向键可能只动选区不动插入符，
     * 活动端跑出视口同样要跟随。未编辑 ⇒ 指纹清空（下次进编辑必然重新对准）。
     * 这里只改字段、**不标脏**（build 里标脏会被 E-FLUSH-CYCLE 拦）。
     * 跟随不在 tickFrame() 做：那跑在 settle 前、盒还是上一帧的 ⇒ 放在盒的
     * `performLayout()` 里。
     */
    private function caretRevealOffset(): ?int
    {
        if (!$this->isEditing()) {
            $this->revealedAt = null;

            return null;
        }

        /** @var array{0: int, 1: int, 2: int} $now 插入符 / 选区起 / 选区终 */
        $now = [$this->caretOffset(), $this->selectionStart(), $this->selectionEnd()];
        if ($now === $this->revealedAt) {
            return null;   // 编辑位置没动 ⇒ 这一帧的 rebuild 与"跟随"无关（是用户在滚）
        }

        $this->revealedAt = $now;

        return $now[0];
    }

    // ── 内部 ────────────────────────────────────────────────────────────

    private function paragraph(): ?Paragraph
    {
        return $this->box()?->textParagraph();
    }

    /** 渲染盒（穿过 label 包装层找） */
    private function box(): ?RenderTextArea
    {
        $box = $this->element()?->findBox(
            static fn(RenderBox $candidate): bool => $candidate instanceof RenderTextArea,
        );

        /** @var RenderTextArea|null $box */
        return $box;
    }

    private function area(): TextArea
    {
        $widget = $this->widget();
        if (!$widget instanceof TextArea) {
            // 框架不变量：StatefulElement 按 get_class 配对，配错不可能发生
            Errors::report('TextAreaState 只能配 TextArea（框架内部不变量被破坏）');
        }

        /** @var TextArea $widget */
        return $widget;
    }
}
