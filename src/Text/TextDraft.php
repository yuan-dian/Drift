<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 单行文本的编辑状态机：缓冲 + 插入符 + 选区，零 Widget / 零 State 依赖。
 *
 * 三条不变量（错则静默：按退格删掉半个汉字、选区高亮来路不明的文本）：
 * ① 插入符与选区端点恒在**字素簇**边界（UAX #29 吸附，见 {@see Grapheme}）；
 * ② 锚点 == 活动端 ⇔ 无选区（无第三个标志）；
 * ③ 文本一变就折叠选区。
 *
 * 为什么是字素簇而不是码位：一个簇才是"用户眼里一个字符"——emoji 家庭（ZWJ 串）、
 *   带肤色 / 组合记号的字都是**一个簇多个码位**，按码位吸附时退格会切掉半个。
 * 输入长度上限仍按**码位**计（`Utf8::length()`）：那是"还能输几个字"的容量语义，
 *   与光标粒度是两件事，别顺手统一。
 *
 * 不通知、不重画、不认识焦点 / 键位；每个动作返回 {@see TextChange}。
 *
 * 组字（IME 预编辑）：区间内的文本在 `$buffer` 里（渲染 / 光标 / 命中单源），
 *   但不属于已提交值 —— `committedText()` 去掉它，`setText()` 回灌该值时保留组字；
 *   组字期间的修改不进撤销栈，`commitComposing()` 等价于"从组字前状态做一次普通输入"，
 *   `cancelComposing()` 还原组字前快照。非 IME 修改动作会先取消未提交组字。
 *
 * @api
 */
final class TextDraft
{
    /** 文本（UTF-8 字节串） */
    private string $buffer;

    /** 插入符字节偏移；恒为字素簇边界 */
    private int $caret;

    /** 选区锚点（字节偏移，恒字素簇边界）；与 $extent 相等 ⇔ 无选区 */
    private int $anchor;

    /** 选区活动端（字节偏移，恒字素簇边界）—— Shift+方向键 / 指针拖动挪的是它 */
    private int $extent;

    /**
     * 撤销栈：每项 = 一次可撤销动作之前的完整状态 `[文本, 插入符, 锚点, 活动端]`。
     *
     * 快照而非逆操作：逆操作写错的表现是"撤销之后文本坏了"，比多占内存坏得多。
     *
     * @var list<array{0: string, 1: int, 2: int, 3: int}>
     */
    private array $undo = [];

    /** @var list<array{0: string, 1: int, 2: int, 3: int}> 重做栈（结构同 $undo） */
    private array $redo = [];

    /** 未提交组字区间起点（字节偏移）；`null` = 不在组字 */
    private ?int $composeStart = null;

    /** 未提交组字区间长度（字节） */
    private int $composeLength = 0;

    /**
     * 组字开始前的状态快照（取消时还原；提交时作为普通输入前的基准）。
     * 非 `null` ⇔ `$composeStart !== null`。
     *
     * @var array{0: string, 1: int, 2: int, 3: int}|null
     */
    private ?array $composeBase = null;

    /**
     * 上一次入栈的动作类别，只用于合并连续同类动作：`'type'` / `'delete'` / `null`。
     *
     * 合并按"同类且连续"而非时间窗：纯逻辑、可测，且 IME 组合串每更新都是一次
     * `'type'` 连续 ⇒ 自动并成一步（撤销一次不会只退掉一个拼音字母）。
     */
    private ?string $lastKind = null;

    /**
     * 输入长度上限（码位）；`null` = 不限。
     *
     * 只截用户输入，不截 `setText()`：后者是外部受控值，应用是真相源。
     */
    private ?int $maxLength = null;

    /** 用户输入格式化器（按顺序执行）；外部推值与撤销/重做都不过它们 */
    private array $formatters = [];

    /**
     * 撤销栈上限，超过丢最旧的。100 而非无限：每页几十个输入框，无限栈是隐蔽内存增长。
     */
    private const int UNDO_LIMIT = 100;

    /**
     * @param string $text 初值；插入符落在末尾（与外部推值同约定）
     */
    public function __construct(string $text = '')
    {
        $this->buffer = $text;
        $this->caret = \strlen($text);
        $this->anchor = $this->caret;
        $this->extent = $this->caret;
    }

    /** 设输入长度上限（码位）；`null` 解除，负数按 0。不回头删已有文本（那是应用的裁决） */
    public function limit(?int $max): void
    {
        $this->maxLength = $max === null ? null : \max(0, $max);
    }

    /** @param list<TextInputFormatter> $formatters 空数组 = 不格式化 */
    public function setFormatters(array $formatters): void
    {
        $this->formatters = $formatters;
    }

    // ── 读 ──────────────────────────────────────────────────────────────

    /** 当前文本（已包含未提交的编辑） */
    public function text(): string
    {
        return $this->buffer;
    }

    public function caretOffset(): int
    {
        return $this->caret;
    }

    /** 有没有选区（锚点 ≠ 活动端） */
    public function hasSelection(): bool
    {
        return $this->anchor !== $this->extent;
    }

    /** 选区起点（两个端里小的；展示与删除用，别用锚点） */
    public function selectionStart(): int
    {
        return $this->anchor < $this->extent ? $this->anchor : $this->extent;
    }

    /** 选区终点（两个端里大的） */
    public function selectionEnd(): int
    {
        return $this->anchor > $this->extent ? $this->anchor : $this->extent;
    }

    /** 选中的文本（无选区 ⇒ 空串） */
    public function selectedText(): string
    {
        if ($this->anchor === $this->extent) {
            return '';
        }

        $start = $this->selectionStart();

        return \substr($this->buffer, $start, $this->selectionEnd() - $start);
    }

    // ── 外部推值 ────────────────────────────────────────────────────────

    /**
     * 外部推新值 ⇒ 采纳，插入符移到末尾、选区作废。
     *
     * 同值不动：否则每帧重传同一值会把插入符打回末尾，用户中间插入跟手不丢失效。
     * 不进撤销栈且清空栈：受控组件每次重建都灌 value，留旧历史会让撤销退到已被外部
     * 取代的文本（"撤销把新数据撤没了"）；浏览器对 input.value = x 也重置 undo 栈。
     */
    public function setText(string $text): TextChange
    {
        if ($this->composeBase !== null) {
            // 受控组件每帧回灌的是上次提交值（不含组字）：同值 ⇒ 保留组字。
            if ($text === $this->committedText()) {
                return TextChange::None;
            }

            $this->cancelComposing();
            if ($text === $this->buffer) {
                return TextChange::Compose;   // 取消组字已落成外部想要的状态，只需重画
            }
        }

        if ($text === $this->buffer) {
            return TextChange::None;
        }

        $this->buffer = $text;
        $this->caret = \strlen($text);
        $this->collapse();
        $this->forgetHistory();

        return TextChange::Text;
    }

    // ── IME 组字 ────────────────────────────────────────────────────────

    public function isComposing(): bool
    {
        return $this->composeBase !== null;
    }

    public function composingStart(): ?int
    {
        return $this->composeStart;
    }

    public function composingEnd(): ?int
    {
        return $this->composeStart === null ? null : $this->composeStart + $this->composeLength;
    }

    /** 当前未提交的预编辑串（无组字 ⇒ 空串） */
    public function preeditText(): string
    {
        if ($this->composeStart === null) {
            return '';
        }

        return \substr($this->buffer, $this->composeStart, $this->composeLength);
    }

    /** 去掉未提交组字后的文本（与外部受控值同一口径） */
    public function committedText(): string
    {
        if ($this->composeStart === null) {
            return $this->buffer;
        }

        return \substr($this->buffer, 0, $this->composeStart)
            . \substr($this->buffer, $this->composeStart + $this->composeLength);
    }

    /**
     * 设预编辑串（替换当前组字区间；无组字时替换选区或在光标处插入）。
     * `$text` 为空 ⇒ 取消组字。
     *
     * `$caret` 是 `$text` 内的字节偏移（`-1` = 末尾），`$selectionLength` 是
     * 活动端左侧的选区字节长度；按字素簇吸附。不进撤销栈：整段组字在
     * `commitComposing()` 时合成一次普通输入。
     */
    public function setComposing(string $text, int $caret = -1, int $selectionLength = 0): TextChange
    {
        if ($text === '') {
            return $this->cancelComposing();
        }

        if ($this->composeBase === null) {
            $this->breakMerge();
            $this->composeBase = $this->capture();
            $start = $this->selectionStart();
            $length = $this->selectionEnd() - $start;
        } else {
            $start = $this->composeStart;
            $length = $this->composeLength;
        }

        $textLength = \strlen($text);
        $offset = $caret < 0 ? $textLength : \min($textLength, $caret);
        $selected = \max(0, \min($selectionLength, $offset));

        $next = \substr($this->buffer, 0, $start)
            . $text
            . \substr($this->buffer, $start + $length);

        $caretAbs = \max($start, Grapheme::before($next, $start + $offset));
        $anchorAbs = $selected > 0
            ? \max($start, Grapheme::before($next, $start + $offset - $selected))
            : $caretAbs;
        if ($anchorAbs > $caretAbs) {
            $anchorAbs = $caretAbs;
        }

        $unchanged = $this->buffer === $next
            && $this->composeStart === $start
            && $this->composeLength === $textLength
            && $this->caret === $caretAbs
            && $this->anchor === $anchorAbs;

        $this->buffer = $next;
        $this->composeStart = $start;
        $this->composeLength = $textLength;
        $this->caret = $caretAbs;
        $this->anchor = $anchorAbs;
        $this->extent = $caretAbs;

        return $unchanged ? TextChange::None : TextChange::Compose;
    }

    /**
     * 提交组字：`$text` 缺省 = 当前预编辑串原样上屏。
     *
     * 还原到组字前状态后走一次普通输入（格式化 / 长度上限 / 撤销合并同一套）；
     * `$text` 为空串等价于取消。没有组字时退化成 `insert($text)`。
     */
    public function commitComposing(?string $text = null): TextChange
    {
        if ($this->composeBase === null) {
            if ($text === null || $text === '') {
                return TextChange::None;
            }

            return $this->insert($text);
        }

        $commit = $text ?? $this->preeditText();
        $base = $this->composeBase;
        $this->composeBase = null;
        $this->composeStart = null;
        $this->composeLength = 0;
        $this->buffer = $base[0];
        $this->caret = $base[1];
        $this->anchor = $base[2];
        $this->extent = $base[3];

        if ($commit === '') {
            return TextChange::Compose;
        }

        // 提交被长度上限 / 格式化拒成空串时，组字区间已从缓冲消失，仍要重画
        $change = $this->insert($commit);

        return $change === TextChange::None ? TextChange::Compose : $change;
    }

    /** 取消组字：还原组字前快照（文本 / 插入符 / 选区），不进撤销栈 */
    public function cancelComposing(): TextChange
    {
        if ($this->composeBase === null) {
            return TextChange::None;
        }

        $base = $this->composeBase;
        $this->composeBase = null;
        $this->composeStart = null;
        $this->composeLength = 0;
        $this->buffer = $base[0];
        $this->caret = $base[1];
        $this->anchor = $base[2];
        $this->extent = $base[3];
        $this->breakMerge();

        return TextChange::Compose;
    }

    // ── 编辑动作（每个都返回"改到了什么"）────────────────────────────────

    /** 在插入符处插入；有选区 ⇒ 整段替换（覆盖选中文本） */
    public function insert(string $text): TextChange
    {
        $had = $this->endComposition();

        if ($text === '') {
            return $had ? TextChange::Compose : TextChange::None;
        }

        if ($this->hasSelection()) {
            return $this->afterComposition($this->replaceSelection($text), $had);
        }

        $text = $this->clampInput($text);
        if ($text === '') {
            return $had ? TextChange::Compose : TextChange::None;
        }

        return $this->afterComposition($this->commitInput(
            \substr($this->buffer, 0, $this->caret) . $text . \substr($this->buffer, $this->caret),
            $this->caret + \strlen($text),
            'type',
        ), $had);
    }

    /** 退格：有选区 ⇒ 删整段；否则删插入符前一个字素簇 */
    public function deleteBackward(): TextChange
    {
        $had = $this->endComposition();

        return $this->afterComposition($this->deleteBackwardTo($this->previousBoundary()), $had);
    }

    /**
     * 向后删到 $start（Ctrl+Backspace 传 previousWordStart()）。
     *
     * 字符级与词级删除只差落点算法，其余相同 ⇒ 共用此层，不抄第二份。
     */
    public function deleteBackwardTo(int $start): TextChange
    {
        $had = $this->endComposition();

        if ($this->hasSelection()) {
            return $this->afterComposition($this->deleteSelection(), $had);
        }

        $start = $this->snap($start);
        if ($start >= $this->caret) {
            return $had ? TextChange::Compose : TextChange::None;   // 已在最前 / 落点就在插入符处 ⇒ 无字符可删
        }

        return $this->afterComposition($this->applyText(
            \substr($this->buffer, 0, $start) . \substr($this->buffer, $this->caret),
            $start,
            'delete',
        ), $had);
    }

    /** Delete：有选区 ⇒ 删整段；否则删插入符后一个字符 */
    public function deleteForward(): TextChange
    {
        $had = $this->endComposition();

        return $this->afterComposition($this->deleteForwardTo($this->nextBoundary()), $had);
    }

    /**
     * 向前删到 $end（Ctrl+Delete 传 nextWordEnd()）。
     *
     * @param int $end 删除区间的右端（字节偏移，不含）
     */
    public function deleteForwardTo(int $end): TextChange
    {
        $had = $this->endComposition();

        if ($this->hasSelection()) {
            return $this->afterComposition($this->deleteSelection(), $had);
        }

        $end = $this->snap($end);
        if ($end <= $this->caret) {
            return $had ? TextChange::Compose : TextChange::None;   // 已在最后 / 落点就在插入符处 ⇒ 无字符可删
        }

        return $this->afterComposition($this->applyText(
            \substr($this->buffer, 0, $this->caret) . \substr($this->buffer, $end),
            $this->caret,
            'delete',
        ), $had);
    }

    /**
     * 移动插入符（按字节偏移，吸附到不大于它的最近字符边界）。
     *
     * 落点在字符内部 ⇒ 吸附而非报错（输入层给的是像素，天然可能落字符中间）。
     */
    public function moveCaret(int $offset): TextChange
    {
        $had = $this->endComposition();
        $snapped = $this->snap($offset);

        // 早退要带着选区看：偏移没变但有选区时也得走（再点一下取消选择是可见变化）。
        if ($snapped === $this->caret && !$this->hasSelection()) {
            return $had ? TextChange::Compose : TextChange::None;
        }

        $this->caret = $snapped;
        $this->collapse();   // 不带 Shift 的移动 = 折叠选区
        $this->breakMerge();

        return TextChange::Caret;
    }

    public function moveCaretToEnd(): TextChange
    {
        $had = $this->endComposition();

        return $this->afterComposition($this->moveCaret(\strlen($this->buffer)), $had);
    }

    /** 全选（Ctrl+A）；空文本没有全选 */
    public function selectAll(): TextChange
    {
        $had = $this->endComposition();
        $end = \strlen($this->buffer);
        if ($end === 0) {
            return $had ? TextChange::Compose : TextChange::None;
        }

        if ($this->selectionStart() === 0 && $this->selectionEnd() === $end && $this->caret === $end) {
            return $had ? TextChange::Compose : TextChange::None;   // 已经全选 ⇒ 无变化不重画（G2：宁可少报）
        }

        $this->anchor = 0;
        $this->extent = $end;
        $this->caret = $end;
        $this->breakMerge();

        return TextChange::Caret;
    }

    /** 折叠选区（两端归位插入符）；无选区 ⇒ 无事发生 */
    public function clearSelection(): TextChange
    {
        $had = $this->endComposition();

        if (!$this->hasSelection()) {
            return $had ? TextChange::Compose : TextChange::None;
        }

        $this->collapse();
        $this->breakMerge();

        return TextChange::Caret;
    }

    /**
     * 扩展选区到 $offset（吸附）—— Shift+方向键的手感来源。
     *
     * 只挪活动端、锚点不动：从起点选到当前、从当前往回选是同一模型。
     */
    public function extendSelectionTo(int $offset): TextChange
    {
        $had = $this->endComposition();
        $snapped = $this->snap($offset);

        // 活动端没动、且本来就没选区 ⇒ 真的无事发生。
        if ($snapped === $this->extent && !$this->hasSelection()) {
            return $had ? TextChange::Compose : TextChange::None;
        }

        $this->caret = $snapped;
        $this->extent = $snapped;
        $this->breakMerge();

        return TextChange::Caret;
    }

    /**
     * 选中 [start, end)（两端吸附；顺序反了按大小取）。
     *
     * 活动端落 end，与 extendSelectionTo() 同模型；start === end ⇒ 折叠不报错。
     *
     * 小的那头**向下**吸附、大的那头**向上**吸附。两头都向下时，落点若在簇内
     *   （双击一个 emoji 家庭、拖选到簇中间）选区会缩成空 —— 用户看到"选了个寂寞"；
     *   两头都向上则会让选区凭空多吃掉右侧半个簇。
     * 折叠不适用上面的规则：`start === end` 就是"落在一点"，不能因为那点在簇内
     *   就展开成整簇。
     */
    public function selectRange(int $start, int $end): TextChange
    {
        $had = $this->endComposition();
        $from = $this->snap(\min($start, $end));
        $to = $start === $end ? $from : $this->snapCeil(\max($start, $end));

        if ($this->anchor === $from && $this->extent === $to) {
            return $had ? TextChange::Compose : TextChange::None;
        }

        $this->anchor = $from;
        $this->extent = $to;
        $this->caret = $to;
        $this->breakMerge();

        return TextChange::Caret;
    }

    /** 选中插入符处的词（双击）；边界算法在 TextBoundary（纯函数），这里只做转换 */
    public function selectWordAt(int $offset): TextChange
    {
        $had = $this->endComposition();
        $range = TextBoundary::wordAt($this->buffer, $this->snap($offset));

        return $this->afterComposition($this->selectRange($range[0], $range[1]), $had);
    }

    /** 选中插入符处的段（三击；单行编辑器里就是整串） */
    public function selectParagraphAt(int $offset): TextChange
    {
        $had = $this->endComposition();
        $range = TextBoundary::paragraphAt($this->buffer, $this->snap($offset));

        return $this->afterComposition($this->selectRange($range[0], $range[1]), $had);
    }

    /**
     * 用 $text 整段替换选区；无选区 ⇒ 退化成在插入符处插入。
     *
     * 键入 / 粘贴 / 剪切共用这一个落点 ⇒ 不可能走出两种语义。
     */
    public function replaceSelection(string $text): TextChange
    {
        $had = $this->endComposition();

        if (!$this->hasSelection()) {
            return $this->afterComposition($this->insert($text), $had);
        }

        $start = $this->selectionStart();
        $text = $this->clampInput($text, $start, $this->selectionEnd());
        $next = \substr($this->buffer, 0, $start) . $text . \substr($this->buffer, $this->selectionEnd());

        // $text === '' 归 'delete'：语义上替换成空串就是删除；kind 不给默认值，
        // 每个调用点必须表态。
        return $this->afterComposition(
            $this->commitInput($next, $start + \strlen($text), $text === '' ? 'delete' : 'type'),
            $had,
        );
    }

    /** 删掉选区（无选区 ⇒ 无事发生） */
    public function deleteSelection(): TextChange
    {
        $had = $this->endComposition();

        if (!$this->hasSelection()) {
            return $had ? TextChange::Compose : TextChange::None;
        }

        return $this->replaceSelection('');
    }

    // ── 撤销 / 重做 ──────────────────────────────────────────────────────

    /**
     * 撤销一步（Ctrl+Z）；没有可撤的 ⇒ null。
     *
     * 返回 null 而非 TextChange::None：前者"这一步不存在"（栈空），后者"撤了但文本没变"
     * （不可能发生，快照不变量保证每次撤销都改文本）。撤销也恢复选区，不只文本。
     * 组字中按撤销 ⇒ 只取消未提交的组字（整段组字还没进撤销栈）。
     */
    public function undo(): ?TextChange
    {
        if ($this->composeBase !== null) {
            return $this->cancelComposing();
        }

        $snapshot = \array_pop($this->undo);
        if ($snapshot === null) {
            return null;
        }

        $this->redo[] = $this->capture();
        $this->lastKind = null;   // 撤销之后的新编辑不许和前一段合并

        return $this->restore($snapshot);
    }

    /** 重做一步（Ctrl+Y / Ctrl+Shift+Z）；没有可重做的 ⇒ null。 */
    public function redo(): ?TextChange
    {
        if ($this->composeBase !== null) {
            return $this->cancelComposing();
        }

        $snapshot = \array_pop($this->redo);
        if ($snapshot === null) {
            return null;
        }

        $this->undo[] = $this->capture();
        $this->lastKind = null;

        return $this->restore($snapshot);
    }

    public function canUndo(): bool
    {
        return $this->undo !== [];
    }

    public function canRedo(): bool
    {
        return $this->redo !== [];
    }

    // ── 边界换算 ────────────────────────────────────────────────────────

    /**
     * 插入符前一个字素簇边界（0 = 已在最前）。
     *
     * 不能写成 moveCaret($caret - 1)：字节差 1 可能落字符中间，吸附会吸回原地
     * （按了没反应）。向左必须自己找上一个边界。
     *
     * 复杂度 **O(簇长)**，不是 O(1)：emoji 家庭 / 组合记号要整簇跳过，按码位回退会切掉半个簇。
     */
    public function previousBoundary(): int
    {
        return Grapheme::before($this->buffer, $this->caret - 1);
    }

    /** 插入符后一个字素簇边界（末尾 = 已在最后）—— 同样 O(簇长)，见 `previousBoundary()` */
    public function nextBoundary(): int
    {
        return Grapheme::after($this->buffer, $this->caret);
    }

    /**
     * 所有合法插入点的字节偏移（含 0 与末尾），升序。
     *
     * 这是"字素边界"的**参照定义**：`snap()` / `previousBoundary()` / `nextBoundary()`
     *   为了 O(簇长) 不走它，各自局部扫描；三者逐值等价由 `TextDraftTest` 穷举钉住。
     *   别在热路径里调它。
     *
     * @return list<int>
     */
    public function boundaries(): array
    {
        $bounds = [0];
        $length = \strlen($this->buffer);
        $at = 0;
        while ($at < $length) {
            $at = Grapheme::after($this->buffer, $at);
            $bounds[] = $at;
        }

        return $bounds;
    }

    /**
     * 插入符左侧最近的词首（Ctrl+←）；已在开头 ⇒ 0。
     *
     * 在此包一层而非让 TextKeymap 直接调 TextBoundary：避免把"插入符口径"漏给调用方。
     * 与 previousBoundary() 区别只在粒度（字符 vs 同类段）。
     */
    public function previousWordStart(): int
    {
        return TextBoundary::previousWordStart($this->buffer, $this->caret);
    }

    /** 插入符右侧最近的词首（Ctrl+→）；已在末尾 ⇒ 文本长度 */
    public function nextWordStart(): int
    {
        return TextBoundary::nextWordStart($this->buffer, $this->caret);
    }

    /** 插入符右侧最近的词尾（Ctrl+Delete）；已在末尾 ⇒ 文本长度。 */
    public function nextWordEnd(): int
    {
        return TextBoundary::nextWordEnd($this->buffer, $this->caret);
    }

    // ── 内部 ────────────────────────────────────────────────────────────

    /**
     * 把一次用户输入截到"还能放几个码位"。
     *
     * @param int $selectedStart 将被替换掉的选区的字节起止（无选区传相等值）
     * @param int $selectedEnd
     *
     * 按码位截：按字节截会切出半个汉字（与 snap() 同一条红线）。
     */
    private function clampInput(string $text, int $selectedStart = 0, int $selectedEnd = 0): string
    {
        if ($this->maxLength === null) {
            return $text;
        }

        $selected = $selectedEnd > $selectedStart
            ? Utf8::length(\substr($this->buffer, $selectedStart, $selectedEnd - $selectedStart))
            : 0;
        $available = $this->maxLength - (Utf8::length($this->buffer) - $selected);

        if ($available <= 0) {
            return '';
        }

        $codepoints = Utf8::decode($text);
        if (\count($codepoints) <= $available) {
            return $text;
        }

        // 取第 $available 个码位的起始字节：比逐码位重编码更忠实（非法字节原样保留）
        return \substr($text, 0, $codepoints[$available][1]);
    }

    /**
     * 把任意字节偏移夹进 [0, len] 并吸附到不大于它的最近**字素簇**边界。
     *
     * 这是**唯一漏斗**：鼠标落点、方向键、选区端点、外部推值全走这里，所以改吸附
     *   口径只改这一行，不必去 `Paragraph::indexAt()` 之类的上游补对齐。
     * 代价 O(簇长)，不是 O(1)：`Grapheme::before()` 要整簇回退（见其类注释）。
     *   `snap()` 在每次改文本 / 移光标时都调，是编辑热路径。
     */
    private function snap(int $offset): int
    {
        return Grapheme::before($this->buffer, $offset);
    }

    /**
     * 吸附到**不小于** `$offset` 的最近字素边界 —— 只给选区终点用（见 `selectRange()`）。
     *
     * 与 `snap()` 成对：起点向下、终点向上，选区才覆盖整个簇而不是其中的半截。
     */
    private function snapCeil(int $offset): int
    {
        $offset = \max(0, \min(\strlen($this->buffer), $offset));
        if ($this->snap($offset) === $offset) {
            return $offset;
        }

        return Grapheme::after($this->buffer, $offset);
    }

    /** 选区两端归位到插入符（"折叠"只有这一种写法，三处调用共用） */
    private function collapse(): void
    {
        $this->anchor = $this->caret;
        $this->extent = $this->caret;
    }

    // ── 撤销栈（applyText() 是唯一入栈点）────────────────────────────────

    /**
     * 入栈"这次动作之前"的状态；同类且连续的动作不重复入栈（合并成一步）。
     *
     * 合并条件只有"上一次也是同一类"；中间有过光标移动 / 选区变化 / 撤销 / 外部推值
     * 就重开一步。
     */
    private function snapshot(string $kind): void
    {
        if ($this->lastKind === $kind && $this->undo !== []) {
            return;   // 栈顶已经是这一串连续动作开始前的状态
        }

        $this->undo[] = $this->capture();
        if (\count($this->undo) > self::UNDO_LIMIT) {
            \array_shift($this->undo);
        }

        $this->lastKind = $kind;
    }

    /**
     * 非 IME 修改前收口组字：取消未提交预编辑串。
     * 返回 `true` = 确实取消了（显示已变，调用方需保底重画）。
     */
    private function endComposition(): bool
    {
        if ($this->composeBase === null) {
            return false;
        }

        $this->cancelComposing();

        return true;
    }

    /** 取消过组字但本次动作返回 `None` ⇒ 预编辑串已消失，仍需一次重画 */
    private function afterComposition(TextChange $change, bool $hadComposition): TextChange
    {
        return ($hadComposition && $change === TextChange::None) ? TextChange::Compose : $change;
    }

    /** @return array{0: string, 1: int, 2: int, 3: int} */
    private function capture(): array
    {
        return [$this->buffer, $this->caret, $this->anchor, $this->extent];
    }

    /** @param array{0: string, 1: int, 2: int, 3: int} $snapshot */
    private function restore(array $snapshot): TextChange
    {
        // 逐字段赋值，不用解构写法（全仓无先例，AOT 转译过不去）。
        $text = $snapshot[0];
        $this->caret = $snapshot[1];
        $this->anchor = $snapshot[2];
        $this->extent = $snapshot[3];

        $changed = $this->buffer !== $text;
        $this->buffer = $text;

        // 比较而非直接报 Text：快照不变量保证文本一定变，但"保证"≠"断言"；
        // 直接报会在不变量被破坏时撒谎、让调用方少通知一次（静默）。
        return $changed ? TextChange::Text : TextChange::Caret;
    }

    /** 丢弃全部历史 —— 外部推值后栈里快照与当前文本不再连续 */
    private function forgetHistory(): void
    {
        $this->undo = [];
        $this->redo = [];
        $this->lastKind = null;
    }

    /** 打断合并：发生非文本改动（光标 / 选区），下一次文本改动独立成一步 */
    private function breakMerge(): void
    {
        $this->lastKind = null;
    }

    /**
     * 用户输入的唯一落点：先格式化，再入撤销栈。
     *
     * `setText()`（外部受控值）与 `undo()` / `redo()` 都不走这里 ⇒ 应用是真相源，
     *   撤销也不会被格式化重排。格式化后的整次输入只占一步撤销。
     */
    private function commitInput(string $next, int $caret, string $kind): TextChange
    {
        if ($this->formatters !== []) {
            $edit = new TextEdit($next, $caret);
            foreach ($this->formatters as $formatter) {
                $edit = $formatter->format($edit);
            }
            $next = $edit->text;
            $caret = $edit->caret;
        }

        $caret = \max(0, \min($caret, \strlen($next)));
        if ($next === $this->buffer) {
            // 格式化把输入全删了（或替换成同一段）⇒ 文本没变，但选区必须收口
            $this->caret = $this->snap($caret);
            $this->collapse();
            $this->breakMerge();

            return TextChange::Caret;
        }

        return $this->applyText($next, $caret, $kind);
    }

    /**
     * 落一次文本改动：改缓冲、移插入符、折叠选区。
     *
     * 所有改文本的路径收口到此 ⇒ "文本一变就折叠选区"与撤销入栈点都只有一处。
     *
     * @param string $kind 动作类别（'type' / 'delete'）—— 不给默认值：加新动作时
     *        由编译器逼着表态该和谁合并
     */
    private function applyText(string $next, int $caret, string $kind): TextChange
    {
        $this->snapshot($kind);

        $this->buffer = $next;
        $this->caret = $this->snap($caret);
        $this->collapse();

        // 新编辑让重做失去意义（撤销树分叉只有从当前点重开一支这一种解）。
        $this->redo = [];

        return TextChange::Text;
    }
}
