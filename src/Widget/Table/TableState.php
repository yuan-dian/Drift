<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

use Drift\Errors;
use Drift\Geometry\Axis;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Input\ImeEvent;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Input\PointerEvent;
use Drift\Input\TextKeymap;
use Drift\Layout\ColumnWidths;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderTable;
use Drift\Layout\RenderTextField;
use Drift\Rendering\MetricToken;
use Drift\Text\TextAlign;
use Drift\Text\TextChange;
use Drift\Text\TextDraft;
use Drift\Text\TextMetricsProvider;
use Drift\Text\TextStyle;
use Drift\Widget\BuildContext;
use Drift\Widget\ConstraintObserver;
use Drift\Widget\Animation\Curve;
use Drift\Widget\EditableText;
use Drift\Widget\Element;
use Drift\Widget\InlineEditorBox;
use Drift\Widget\Interaction\PasteTarget;
use Drift\Widget\Scrollable;
use Drift\Widget\ScrollBarFade;
use Drift\Widget\ScrollController;
use Drift\Widget\ScrollLane;
use Drift\Widget\ScrollMetrics;
use Drift\Widget\State;
use Drift\Widget\Traits\ScrollControllerHost;
use Drift\Widget\Widget;

/**
 * `Table` 的 State：滚动偏移 + 本帧行/列窗口 + 列宽 + 输入路由 + 事件分发。
 *
 * 分层（A268）：声明（`Table` + `TableSpec` 快照）/ 渲染（`TableBuilder`，只看快照
 * 只经 `TableHost` 回发）/ 交互值对象（`TableCursor` / `TableRowDrag` /
 * `TableColumnDrag` / `TableEditSession`）/ 剪贴板纯函数（`TableClipboard`）。
 * 本类只剩编排：把输入分给交互值对象、算几何、把结果经回调交给应用。
 *
 * 视口宽取本帧布局约束（`RenderBox::constraints()`），首帧 null ⇒ 退回 ctx
 * 当上界，由 `ConstraintObserver` 同帧重造成真值。列宽须在造行前算出。
 * 编辑态住会话对象不住行（行会被回收）；本类实现 `EditableText` 而非塞 `TextField`
 * ⇒ 焦点只有一个节点，IME / 剪贴板认得出。
 *
 * @internal 应用只认 `Table`
 */
final class TableState extends State implements Scrollable, ScrollMetrics, EditableText, PasteTarget, ConstraintObserver, TableHost
{
    use ScrollControllerHost;

    /** 外部句柄（`ScrollControllerHost` 只读写、不声明）；只表达竖向 */
    private ?ScrollController $boundController = null;

    /** 纵向滚动状态机（偏移 + 动画 + 淡出）；横向是 `$laneX`。两者各一份偏移，但共用同一份淡出节律 */
    private ?ScrollLane $laneY = null;

    private ?ScrollLane $laneX = null;

    /** 焦点在本表吗。失焦不画描边（画了就是撒谎），但保留光标格（Tab 出去再回来停在原处） */
    private bool $hasFocus = false;

    /** 本帧 build 用的视口宽 / 高（`-1` = 还没 build 过）；约束反馈拿它们比。两轴分开记：宽度常漂、高度只在限高容器里漂 */
    private float $builtViewportW = -1.0;

    private float $builtViewportH = -1.0;

    /**
     * 上一帧的几何快照（`null` = 还没 build 过）。只由 `build()` 写，别处只读。
     *
     * 键盘 / 指针必须在 build 之外当场响应，而列宽只有 build 里算得出来 ⇒ 只能读这份。
     */
    private ?TableGeometry $geometry = null;

    /**
     * 当前声明的只读快照（按 `Table` 实例身份缓存，见 `spec()`）。
     *
     * ★ 缓存键是 Widget 实例：封存后不可变 ⇒ 同一实例的声明永远相同；
     *   应用重建页面会造新实例，自然失效（`didUpdateWidget()` 也会重绑）。
     */
    private ?TableSpec $specCache = null;

    private ?Table $specWidget = null;

    /**
     * 上一帧的文本度量与编辑样式。双击落插入符时编辑盒还没建出来，只能用量上一帧的。
     *
     * 样式须与 `InlineEditorBox::editorStyle()` 同源，否则插入符会落在相邻字符上。
     */
    private ?TextMetricsProvider $editorMetrics = null;

    private ?TextStyle $editorStyle = null;

    /**
     * 编辑会话上次校验用的快照（同一快照不重复校验；新会话 / 声明变化才重扫）。
     */
    private ?TableSpec $editingValidatedFor = null;

    /** 滚动条淡出节律（懒建；两根轴共用一份，见 `$laneY`） */
    private ?ScrollBarFade $barFade = null;

    /** 上一帧造了几行 —— 虚拟化唯一的可观测量（画面与快慢都看不出虚拟化是否生效），不参与逻辑 */
    private int $createdRows = 0;

    /** 上一帧造了几列（与 `$createdRows` 分开：行窗口与列窗口是两个独立判据） */
    private int $createdColumns = 0;

    /** 鼠标悬停的行 key（纯 UI 态：没人从外部读写它） */
    private string|int|null $hoverKey = null;

    /**
     * Shift 连选的锚点（纯 UI 态）：行 key + 列 key（整行行为下 `col` 恒 `null`）。
     *
     * 存 key 不存下标：排序 / 过滤后行号会漂。与拖动锚点（`TableRowDrag`，存下标）
     * 刻意分开：锚点是点击语义（跟数据走），拖动是手势（按下那一刻）。
     *
     * @var array{row: string|int, col: ?string}|null
     */
    private ?array $anchor = null;

    /**
     * 正在执行 `ensureVisible()` 自己的滚动（`true` = 不算"用户滚动了表格"）。
     *
     * 不区分的话"进入编辑 → 把格子滚进视口 → 立刻提交"，编辑根本进不去。
     */
    private bool $revealScrollInFlight = false;

    /** 光标（交互值对象）：行 / 列下标 + 表头列下标 */
    private TableCursor $cursor;

    /** 行区拖选（交互值对象）：拖动锚点 / 当前格 / 起判阈值 */
    private TableRowDrag $rowDrag;

    /** 列宽拖拽 + 分割线高亮（交互值对象） */
    private TableColumnDrag $columnDrag;

    /** 单元格编辑会话（交互值对象）：编辑格 / 草稿 / 原文本 / 文字拖选 */
    private TableEditSession $editSession;

    public function __construct()
    {
        $this->cursor = new TableCursor();
        $this->rowDrag = new TableRowDrag();
        $this->columnDrag = new TableColumnDrag();
        $this->editSession = new TableEditSession();
    }

    // ── 滚动（双轴；夹取全走 `ScrollLane::move()`）──────────────────────

    /** 当前偏移（逻辑像素，≥ 0，已按上一帧内容长度夹过上界） */
    public function offsetY(): float
    {
        return $this->laneY?->offset() ?? 0.0;
    }

    /** 当前横向偏移（逻辑像素，≥ 0；上界 = 内容宽 − 视口宽，布局期夹取） */
    public function offsetX(): float
    {
        return $this->laneX?->offset() ?? 0.0;
    }

    /** 上一帧实际造出的行数（虚拟化的验收判据，不参与逻辑） */
    public function createdRows(): int
    {
        return $this->createdRows;
    }

    /** 上一帧实际造出的列数（**每个**造出的行里都这么多格；与 `createdRows()` 同职责） */
    public function createdColumns(): int
    {
        return $this->createdColumns;
    }

    /**
     * 滚动 Δ（逻辑像素；正 = 行区内容上移，即"往下看"）。
     *
     * 两轴同一条策略：盖得住视口只推偏移，盖不住才标脏重建。
     */
    public function scrollBy(float $delta): void
    {
        $this->scrollByAxis(Axis::Vertical, $delta);
    }

    /** 该轴的"推给盒"回调：目标值 → 实际生效值。盒不在 ⇒ 原样返回（`build()` 会把字段递下去） */
    private function pusher(Axis $axis): \Closure
    {
        /** @var RenderTable|null $box */
        $box = $this->element()?->effectiveBoxOf(RenderTable::class);

        return static function (float $value) use ($box, $axis): float {
            return $box === null ? $value : $box->setScrollOffset($axis, $value);
        };
    }

    /**
     * 上一帧造的窗口是否**完整盖住**当前视口。
     *
     * 视口取盒的实测值（滚动期没有 `BuildContext`）；还没排过 ⇒ 判"盖不住"。
     * 两轴判据不同：竖向视口是行区（减表头），横向是全宽（表头与行区共享 x）。
     */
    private function windowCovers(Axis $axis): bool
    {
        /** @var RenderTable|null $box */
        $box = $this->element()?->effectiveBoxOf(RenderTable::class);
        if ($box === null) {
            return false;
        }

        $g = $this->geometry;
        if ($g === null) {
            return false;
        }

        if ($axis === Axis::Vertical) {
            $bodyH = $box->bodyHeight();
            if ($bodyH <= 0.0) {
                return false;
            }

            return $g->coversRows($this->offsetY(), $bodyH);
        }

        $w = $box->size()?->width ?? 0.0;
        if ($w <= 0.0) {
            return false;
        }

        return $g->coversColumns($this->offsetX(), $w);
    }

    /**
     * 按轴滚动（横条拖动 / 横向滚轮走 `Horizontal`；纵向仍走 `scrollBy()`）。
     *
     * 横向装得下直接早退：否则每格滚轮都改一次 `offsetX` 并标脏，build 里又被夹回 0。
     * 纵向是主轴（`ScrollMetrics` 句柄只表达竖向）⇒ 只有它同步句柄。
     */
    public function scrollByAxis(Axis $axis, float $delta): void
    {
        $this->commitIfUserScrolled();

        if ($axis === Axis::Horizontal && !$this->horizontalOverflows()) {
            return;
        }

        $moved = $this->lane($axis)->move($delta, $this->pusher($axis));

        // 唯一的写入口 ⇒ 句柄通知只挂这里（滑行动画帧也经此处落地）。
        // 不判"真动没动"：去重是 `ScrollController::sync()` 的事，这里判漏一处就是静默漏报。
        if ($axis === Axis::Vertical) {
            $this->syncController();
        }

        if (!$moved) {
            return;   // 已在边界：不推、不重排（省一帧）
        }

        // 窗口盖不住视口 ⇒ 必须重建（否则露出没建的空行 / 空列）
        if (!$this->windowCovers($axis)) {
            $this->markDirty();
        }
    }

    /** 横向**装得下**吗（`null` = 还没排过 ⇒ 放行：别把"不知道"当"装得下"而把该滚的表卡住） */
    private function horizontalOverflows(): bool
    {
        $g = $this->geometry;

        return $g === null || $g->horizontalOverflows();
    }

    /** 按轴滚动，**带动画**（滚轮专用）。横向"装得下"必须在起飞前判，否则 motion 会朝到不了的目标白转一帧 */
    public function glideByAxis(Axis $axis, float $delta): void
    {
        if ($axis === Axis::Horizontal && !$this->horizontalOverflows()) {
            return;
        }

        $this->lane($axis)->glide($delta);
    }

    // ── 绝对位置（`ScrollMetrics`：读屏 / 外部句柄 / 翻页键兜底）──────────

    /**
     * 外部句柄。每次问 Widget：句柄是应用声明的，State 不缓存第二份。
     */
    protected function scrollController(): ?ScrollController
    {
        return $this->spec()->controller;
    }

    /** 双轴：竖向是主轴（表头钉住、行是主内容），横向是次轴 */
    public function scrollAxes(): array
    {
        return [Axis::Vertical, Axis::Horizontal];
    }

    /** 当前偏移（主轴 = 竖向） */
    public function offset(): float
    {
        return $this->offsetOn(Axis::Vertical) ?? 0.0;
    }

    /** 该轴的当前偏移（两根轴都有；`offsetY()` / `offsetX()` 是它们的别名） */
    public function offsetOn(Axis $axis): ?float
    {
        return $axis === Axis::Horizontal ? $this->offsetX() : $this->offsetY();
    }

    public function maxOffset(): float
    {
        return $this->maxOffsetOn(Axis::Vertical) ?? 0.0;
    }

    /** 该轴能滚到的上限（盒没挂 ⇒ 0，调用方据此当成"没有可滚"） */
    public function maxOffsetOn(Axis $axis): ?float
    {
        $box = $this->element()?->effectiveBoxOf(RenderTable::class);

        return $box instanceof RenderTable ? $box->maxScroll($axis) : 0.0;
    }

    public function scrollTo(float $offset): void
    {
        $this->scrollToOn(Axis::Vertical, $offset);
    }

    /** 滚到绝对偏移（用 Δ 表达 ⇒ 夹取仍只有 `ScrollLane::move()` 一条路径） */
    public function scrollToOn(Axis $axis, float $offset): void
    {
        if ($axis === Axis::Horizontal) {
            $this->scrollByAxis(Axis::Horizontal, $offset - $this->offsetX());

            return;
        }

        $this->scrollBy($offset - $this->offsetY());
    }

    public function animateTo(float $offset, float $durationMs, Curve $curve): void
    {
        $this->animateToOn(Axis::Vertical, $offset, $durationMs, $curve);
    }

    public function animateToOn(Axis $axis, float $offset, float $durationMs, Curve $curve): void
    {
        $this->lane($axis)->animateTo($offset, $durationMs, $curve);
    }

    public function scrollAxis(): Axis
    {
        return Axis::Vertical;
    }

    /**
     * 视口取**行区**（表头不跟着滚）—— 与 `RenderTable::pageStep()` 同口径：
     * 翻页键按整盒高翻会每页多走一个表头。
     */
    public function viewportExtent(): Size
    {
        $box = $this->element()?->effectiveBoxOf(RenderTable::class);
        if (!$box instanceof RenderTable) {
            return Size::zero();
        }

        $size = $box->size();
        if ($size === null) {
            return Size::zero();
        }

        return new Size($size->width, $box->bodyHeight());
    }

    /** 该轴的滚动状态机（懒建；两根轴注入同一份 `ScrollBarFade` ⇒ 横竖同时淡出） */
    private function lane(Axis $axis): ScrollLane
    {
        if ($axis === Axis::Vertical) {
            $lane = $this->laneY;
            if ($lane === null) {
                $lane = new ScrollLane(0.0, $this->bar(), $this);
                $this->laneY = $lane;
            }

            return $lane;
        }

        $lane = $this->laneX;
        if ($lane === null) {
            $lane = new ScrollLane(0.0, $this->bar(), $this);
            $this->laneX = $lane;
        }

        return $lane;
    }

    /** 推进一根轴的动画；返回"这一帧动了吗"。位移仍走 `scrollByAxis()`，动画不重写夹取与换批 */
    private function stepMotion(Axis $axis, float $timestampMs): bool
    {
        return $this->lane($axis)->tick($timestampMs, function (float $delta) use ($axis): void {
            $this->scrollByAxis($axis, $delta);
        });
    }

    /**
     * 把**内容坐标**里的矩形滚进可见区（键盘可达性要求）。
     *
     * 算术在 `RenderTable::revealDelta()`（那里知道表头占掉多少），本方法只找盒 + 转交。
     * 两轴视口定义不同，`revealDeltaX()` 是镜像而不是同一个函数的特例。
     */
    public function ensureVisible(Rect $target, float $margin = 8.0): void
    {
        /** @var RenderTable|null $box */
        $box = $this->element()?->effectiveBoxOf(RenderTable::class);
        if ($box === null) {
            return;
        }

        // 这是框架自己把格子带进视口，不是用户滚 ⇒ 不提交编辑。标记必须复位，
        // 否则"用户滚动提交编辑"永久失效且无声。
        $this->revealScrollInFlight = true;

        try {
            $dy = $box->revealDelta($target, $margin, $this->offsetY());
            if ($dy !== 0.0) {
                $this->scrollBy($dy);
            }

            $dx = $box->revealDeltaX($target, $margin, $this->offsetX());
            if ($dx !== 0.0) {
                $this->scrollByAxis(Axis::Horizontal, $dx);
            }
        } finally {
            $this->revealScrollInFlight = false;
        }
    }

    // ── 焦点与键盘（光标三元组只由 `placeCursor()` 写）────────────────────

    /**
     * 当前光标格（行 / 列下标；空格子表或在表头 ⇒ `null`）。
     * 表头另问 `headerFocusedColumn()`，不用 `row: -1` 让消费者猜哨兵。
     *
     * @return array{row: int, col: int}|null
     */
    public function focusedCell(): ?array
    {
        $spec = $this->spec();
        if ($spec->rowCount() === 0 || $spec->columns === [] || $this->cursor->headerCol() !== null) {
            return null;
        }

        return $this->cursor->position();
    }

    /** 光标停在表头时的列下标（`null` = 光标在数据行） */
    public function headerFocusedColumn(): ?int
    {
        return $this->cursor->headerCol();
    }

    /** @return array{row: int, col: int} 光标格下标（即使表空也返回夹取后的下标） */
    public function cursorPosition(): array
    {
        return $this->cursor->position();
    }

    /**
     * 焦点进出（`FocusManager` 驱动）。挂钩子而不是 Widget 字段：Widget 每次重建都是新实例。
     */
    #[\Override]
    public function didChangeFocus(bool $focused): void
    {
        if ($this->hasFocus === $focused) {
            return;
        }

        // 焦点走了 ⇒ 提交会话。顺序在改 `$hasFocus` 之前：回调里若应用重建了表，
        // 不会看到"半提交"的中间态。
        if (!$focused && $this->editSession->isEditing()) {
            $this->commitEditing();
        }

        // 失焦 ⇒ 拖动收不到 up，不清的话高亮一直挂到下一次点击。
        if (!$focused && ($this->rowDrag->active() || $this->editSession->textDragging())) {
            $this->rowDrag->cancel();
            $this->editSession->setTextDragging(false);
        }

        $this->hasFocus = $focused;

        if ($focused) {
            // 光标可能在视口外（上次滚走过 / 行了变化）⇒ 进来就把它带回来
            $this->revealFocus();
        }

        // 焦点只影响描边：直接改盒（不重建、不重排）；还没几何时才标脏等下帧。
        if (!$this->syncFocusRing()) {
            $this->markDirty();
        }
    }

    /**
     * 键盘：方向键移格、Home/End 到首末行。返回 `true` = 吃掉这个键。
     *
     * Enter / Space 与不可编辑列都不吃：吃了就把应用的"空格翻转选中"类语义堵死。
     * 已在边界时吃键但不重建。
     */
    public function handleFocusKey(KeyEvent $event): bool
    {
        // 焦点不一定在表上：`keyboard()` 沿父链找最近声明者，表内子控件（输入框 / 滑块）
        // 的按键会先飘到这儿来。焦点不在表上时方向键属于那个控件自己。
        if (!$this->hasFocus) {
            return false;
        }

        // 编辑中：键盘**整个**归草稿（方向键移插入符、Enter 提交、Esc 取消）。
        // 放在行列数检查之前 —— 有编辑格就一定有行列。
        if ($this->editSession->isEditing()) {
            return $this->editKey($event);
        }

        // 光标停在表头：键盘整个归表头。放在行列数检查之前 —— 空表也能排序
        // （应用可能借排序把"暂无数据"换成"按某列排的空表"），而表头是唯一入口。
        if ($this->cursor->headerCol() !== null) {
            return $this->headerKey($event);
        }

        $chord = $event->chord;

        // 全表快捷键先于方向键（与光标在哪一格无关）；空表也要吃掉，别漏给上层滚页面。
        // ★ 键名必须**大写**：壳对 `A`–`Z` 给的就是大写。写成小写则真机上
        //   Ctrl+A / Ctrl+C 一直不生效，而单测喂小写 chord 全绿。
        if ($chord->is(KeyChord::ctrl('A'))) {
            $this->selectAll();

            return true;
        }

        if ($chord->is(KeyChord::ctrl('C'))) {
            return $this->copySelection();
        }

        if ($chord->is(KeyChord::ctrl('X'))) {
            return $this->cutSelection();
        }

        [$rows, $cols] = $this->cellCounts();

        if ($rows === 0 || $cols === 0) {
            return false;   // 空格子表：方向键让给上层（页面滚动）
        }

        // 进入编辑：`Enter` / `F2`，**只在当前列可编辑时才吃**（否则堵死应用语义）。
        // 双击进编辑属手势族，前置是时钟（`PointerEvent` 没有时间戳）。
        if ($chord->is(KeyChord::enter()) || $chord->is(KeyChord::f(2))) {
            return $this->beginEdit($this->cursor->row(), $this->cursor->col());
        }

        $row = $this->cursor->row();
        $col = $this->cursor->col();

        // `KeyChord::is()` 是**全字段**比较 ⇒ 带修饰的方向键不命中 `KeyChord::right()`。
        // 归一成**无修饰**再比：今天没有 `Ctrl/Alt+方向` 的专属语义，退化成普通移动
        // 是对的。将来要加（`Ctrl+→` 跳到行尾之类）必须在这之前匹配 —— 归一之后就
        // 只剩"移动一格"，晚加等于永远进不来。
        $nav = $chord->shift ? KeyChord::make($chord->key) : $chord;

        // 首帧 geometry 未 settle ⇒ 步长退化成一行，别让按键静默失效。
        // 翻页步长只认行区可见高，不是渲染窗口行数（后者含 cache）。
        if ($nav->is(KeyChord::up())) {
            $row--;
        } elseif ($nav->is(KeyChord::down())) {
            $row++;
        } elseif ($nav->is(KeyChord::left())) {
            $col--;
        } elseif ($nav->is(KeyChord::right())) {
            $col++;
        } elseif ($nav->is(KeyChord::home())) {
            $row = 0;
        } elseif ($nav->is(KeyChord::end())) {
            $row = $rows - 1;
        } elseif ($nav->is(KeyChord::pageDown())) {
            $row += $this->geometry?->pageRows() ?? 1;
        } elseif ($nav->is(KeyChord::pageUp())) {
            $row -= $this->geometry?->pageRows() ?? 1;
        } else {
            return false;
        }

        $row = TableCursor::clamp($row, $rows);
        $col = TableCursor::clamp($col, $cols);

        // `↑` 在首行再按一次 ⇒ 进表头；判 `focusedRow === 0` 而非 `$row === 0`，
        // 从第 2 行按上去停在首行是"移动"不是"越过"。
        // `Shift+↑` 是扩选到边界，不进表头。没有可排序列 ⇒ 进不去（表头里按不动）。
        if ($nav->is(KeyChord::up()) && $this->cursor->row() === 0 && !$chord->shift) {
            $header = $this->headerEntryCol($col);
            if ($header !== null) {
                // 列一起带过去：`↓` 出表头要回**同一列**（`placeCursor()` 收口）
                $this->moveCursor($this->cursor->row(), $header, $header);

                return true;
            }
        }

        // Shift+方向键 = **扩选**。锚点须是"移动之前"那一格，否则第一次 Shift+Down 只选一行。
        // 无修饰的移动不动选区（选区受控，应用持有）。
        if ($chord->shift) {
            $this->extendSelectionByKeyboard($row, $col);
        }

        if ($row === $this->cursor->row() && $col === $this->cursor->col()) {
            return true;
        }

        $this->moveCursor($row, $col);

        $this->revealFocus();

        return true;
    }

    //
    // ↑ 从首行进表头、←→ 列间移动、Enter 三态循环、↓ 回行区。

    /**
     * 表头里的按键（光标在表头时整个键盘归这里）。
     *
     * `←→` / `Enter` 必须吃掉（返回 true）：让位给框架会滚容器 / 派发激活，
     * 光标却不动，用户看到"按了没反应、画面却动了"。`↑` / 翻页键吃掉但不动。
     */
    private function headerKey(KeyEvent $event): bool
    {
        $cols = $this->spec()->sortableColumns;

        // 列被删光 / 全部改成不可排 ⇒ 光标退回行区，别停在死区里
        if ($cols === []) {
            $this->moveCursor($this->cursor->row(), $this->cursor->col());

            return false;
        }

        $chord = $event->chord;
        // `KeyChord::is()` 是全字段比较（含 shift）⇒ 不剥掉就匹配不到 Shift+Enter。
        // 只剥 shift、保留 ctrl/alt：Ctrl+Enter 仍不该触发排序。
        $plain = $chord->shift ? KeyChord::make($chord->key, $chord->ctrl, $chord->alt) : $chord;
        $current = $this->cursor->headerCol();

        // 这一列不再可排（应用换了列定义）⇒ 夹到最近的可排列，下一次按键才不会算到虚空
        if (!\in_array($current, $cols, true)) {
            $current = $this->headerEntryCol($current) ?? $cols[0];
            $this->moveCursor($this->cursor->row(), $current, $current);
        }

        if ($plain->is(KeyChord::enter()) || $plain->is(KeyChord::make('Space'))) {
            $column = $this->spec()->columns[$current] ?? null;
            if ($column !== null) {
                $this->headerPointer($column, $current, $chord->shift);
            }

            return true;
        }

        $next = $current;

        if ($plain->is(KeyChord::left())) {
            foreach ($cols as $c) {
                if ($c < $current) {
                    $next = $c;   // 一直走到最右的那个可排 < current
                }
            }
        } elseif ($plain->is(KeyChord::right())) {
            foreach ($cols as $c) {
                if ($c > $current) {
                    $next = $c;   // 第一个可排 > current
                    break;
                }
            }
        } elseif ($plain->is(KeyChord::home())) {
            $next = $cols[0];
        } elseif ($plain->is(KeyChord::end())) {
            $next = $cols[\count($cols) - 1];
        } elseif ($plain->is(KeyChord::down())) {
            $this->moveCursor($this->cursor->row(), $this->cursor->col());

            return true;
        } elseif ($plain->is(KeyChord::up())
            || $plain->is(KeyChord::pageUp())
            || $plain->is(KeyChord::pageDown())) {
            return true;
        } else {
            return false;
        }

        // 边界（首/末可排列）：吃掉不动，与数据行同一条纪律
        if ($next === $current) {
            return true;
        }

        $this->moveCursor($this->cursor->row(), $next, $next);

        $this->revealHeaderFocus();

        return true;
    }

    /**
     * 进表头 / 列失效时落在哪一列：离 `$preferred` 最近的可排列（等距取靠前）。
     * `null` = 一列都不可排，光标进不去表头。
     */
    private function headerEntryCol(int $preferred): ?int
    {
        $cols = $this->spec()->sortableColumns;
        if ($cols === []) {
            return null;
        }

        $best = null;
        foreach ($cols as $c) {
            if ($best === null || \abs($c - $preferred) < \abs($best - $preferred)) {
                $best = $c;
            }
        }

        return $best;
    }

    /**
     * 光标三元组 `(row, col, headerCol)` 的唯一写者（夹取在 `TableCursor::place()`）。
     *
     * 不变式：`headerCol !== null ⇒ col === headerCol`；只在这里写，
     * 漏一处就"出表头跳回别的列"。三字段都夹到现存行列，否则列删光后
     * 焦点框消失而光标仍算在表头。不标脏：build 期也要用同一份夹取。
     */
    private function placeCursor(int $row, int $col, ?int $headerCol): void
    {
        [$rows, $cols] = $this->cellCounts();

        $this->cursor->place($row, $col, $headerCol, $rows, $cols);
    }

    /** @return array{0: int, 1: int} 行数 / 列数（每次现读：列定义可变） */
    private function cellCounts(): array
    {
        $spec = $this->spec();

        return [$spec->rowCount(), \count($spec->columns)];
    }

    /**
     * 光标落点 + 刷新焦点框。只改盒上的描边（不重建、不重排）；
     * 还没布局过（无几何/无盒）才标脏由下帧 build 补上。
     */
    private function moveCursor(int $row, int $col, ?int $headerCol = null): void
    {
        $this->placeCursor($row, $col, $headerCol);

        if (!$this->syncFocusRing()) {
            $this->markDirty();
        }
    }

    /** 把当前光标/焦点状态推到 `RenderTable` 的焦点框（返回 false = 还没有盒或几何） */
    private function syncFocusRing(): bool
    {
        $box = $this->element()?->effectiveBoxOf(RenderTable::class);
        $g = $this->geometry;
        if (!$box instanceof RenderTable || $g === null) {
            return false;
        }

        if (!$this->hasFocus) {
            $box->setFocusRects(null, null);

            return true;
        }

        $headerCol = $this->cursor->headerCol();
        if ($headerCol !== null) {
            $box->setFocusRects(null, $g->headerRect($headerCol));

            return true;
        }

        $pos = $this->cursor->position();
        $box->setFocusRects($g->cellRect($pos['row'], $pos['col']), null);

        return true;
    }

    /** 把光标格移到 `(row, col)`（夹取后）；不动选择，只动光标 */
    private function moveFocusTo(int $row, int $col): void
    {
        [$rows, $cols] = $this->cellCounts();

        if ($rows === 0 || $cols === 0) {
            return;
        }

        $row = TableCursor::clamp($row, $rows);
        $col = TableCursor::clamp($col, $cols);

        if ($row === $this->cursor->row() && $col === $this->cursor->col()) {
            return;
        }

        $this->moveCursor($row, $col);

        $this->revealFocus();
    }

    /** 列 key ⇒ 可见列下标（`null` = 这一列已经不存在了） */
    private function columnIndexOf(string $key): ?int
    {
        return $this->spec()->columnKeys[$key] ?? null;
    }

    /** 把光标格滚进视口（用上一帧列宽算位置；还没布局过 ⇒ 什么也不做） */
    private function revealFocus(): void
    {
        if ($this->cursor->headerCol() !== null) {
            $this->revealHeaderFocus();

            return;
        }

        $rect = $this->currentFocusRect();
        if ($rect !== null) {
            $this->ensureVisible($rect);
        }
    }

    /**
     * 表头格的**横向**进视口（表头钉住 ⇒ 没有纵向可滚）。
     *
     * ★ 不能复用 `ensureVisible()`：那会把 `top = 0` 喂给 `revealDelta()`，
     *   纵向偏移被拉回 0 —— 用户滚到第 500 行，一进表头就跳回顶部。
     */
    private function revealHeaderFocus(): void
    {
        $rect = $this->currentFocusRect();

        /** @var RenderTable|null $box */
        $box = $this->element()?->effectiveBoxOf(RenderTable::class);
        if ($rect === null || $box === null) {
            return;
        }

        $this->revealScrollInFlight = true;

        try {
            $dx = $box->revealDeltaX($rect, 8.0, $this->offsetX());
            if ($dx !== 0.0) {
                $this->scrollByAxis(Axis::Horizontal, $dx);
            }
        } finally {
            $this->revealScrollInFlight = false;
        }
    }

    /**
     * 光标所在格的矩形（`null` = 还没布局过 / 空格子表）。
     * 表头与行区两套坐标系，两条分支各问各的，不硬凑同一个矩形。
     * 读上一帧 `$geometry`：键盘移动必须当场把格子滚进视口，等 build 会闪一帧空白。
     * 这里只取快照问它，算术全在 `TableGeometry`。
     */
    private function currentFocusRect(): ?Rect
    {
        $g = $this->geometry;
        if ($g === null) {
            return null;
        }

        if ($this->cursor->headerCol() !== null) {
            return $g->headerRect($this->cursor->headerCol());
        }

        return $g->cellRect($this->cursor->row(), $this->cursor->col());
    }

    /**
     * 客户区 x ⇒ 行区内容坐标 x（`null` = 还没布局过）。
     * 与 `caretRect()` 方向相反：盒→内容直接减原点与内边距（原点已含滚动）；
     * 指针→内容还要**加回** `offsetX`（指针是视口坐标，不随滚动）。
     * 抄错的现象是"滚过后点的格子与落下的插入符差一个滚动量"。
     */
    private function pointerContentX(float $clientX): ?float
    {
        $tableBox = $this->element()?->effectiveBoxOf(RenderTable::class);
        if ($tableBox === null) {
            return null;
        }

        [$tableX] = RenderBox::absoluteOrigin($tableBox);

        return $clientX - $tableX - $tableBox->contentOriginX() + $this->offsetX();
    }

    /**
     * 内容坐标 x ⇒ 列下标（`null` = 落在最后一列右侧的空白里 / 还没布局过）。
     *
     * ★ 语义（缝隙归左格）在 `TableGeometry::colAt()`；这里只是"取快照 + 问它"。
     */
    private function columnAtX(float $contentX): ?int
    {
        $g = $this->geometry;

        return $g === null ? null : $g->colAt($contentX);
    }

    /** 内容坐标 x ⇒ 列下标（拿不到几何 / 落在末列右侧空白 ⇒ `$fallback`） */
    private function columnAtContentX(?float $contentX, int $fallback): int
    {
        if ($contentX === null) {
            return $fallback;
        }

        return $this->columnAtX($contentX) ?? $fallback;
    }

    /**
     * 指针 x ⇒ 格内文本的插入点（字节偏移，恒字符边界）。
     * 减到格内 → 减掉文字起点（由对齐决定）→ 交 `RenderTextField::offsetAtX()`。
     * 漏了起点换算 ⇒ 右对齐列点哪儿都落末尾（数字列最常见）。
     * 没度量（还没 build）⇒ 落末尾，不猜可能差半个字的偏移。
     */
    private function pointerCaretOffset(TableColumn $column, string $seed, int $col, float $contentX): int
    {
        $metrics = $this->editorMetrics;
        $style = $this->editorStyle;
        if ($metrics === null || $style === null) {
            return \strlen($seed);
        }

        // 行号/行高只影响 y，这里只取 x 与宽
        $g = $this->geometry;
        if ($g === null) {
            return \strlen($seed);
        }

        $rect = $g->cellRect(0, $col);
        if ($rect === null) {
            return \strlen($seed);
        }

        $pad = $column->paddingX();
        $textW = $metrics->advance($seed, $style);

        $textX = match ($column->alignMode()) {
            TextAlign::End => $rect->width - $pad - $textW,
            TextAlign::Center => ($rect->width - $textW) * 0.5,
            default => $pad,
        };

        return RenderTextField::offsetAtX($seed, $style, $contentX - $rect->left - $textX, $metrics);
    }

    /** 滚动条的显隐节律（懒建：没滚过的表不建，滚动条恒亮） */
    private function bar(): ScrollBarFade
    {
        $bar = $this->barFade;
        if ($bar === null) {
            $bar = new ScrollBarFade();
            $this->barFade = $bar;
        }

        return $bar;
    }

    #[\Override]
    public function initState(): void
    {
        $this->pipeline()->addConstraintObserver($this);
        $this->bindScrollController();
    }

    #[\Override]
    public function dispose(): void
    {
        $this->unbindScrollController();
        $this->pipeline()->removeConstraintObserver($this);
    }

    /** @internal 声明变了就换绑（换句柄 / 摘句柄都走这里） */
    #[\Override]
    public function didUpdateWidget(Widget $widget): void
    {
        parent::didUpdateWidget($widget);
        $this->bindScrollController();
    }

    #[\Override]
    public function tickFrame(float $timestampMs): bool
    {
        $busy = false;

        // ★ 两轴各推一次：横竖互不干扰（各自的 `ScrollMotion`）。
        if ($this->stepMotion(Axis::Vertical, $timestampMs)) {
            $busy = true;
        }
        if ($this->stepMotion(Axis::Horizontal, $timestampMs)) {
            $busy = true;
        }

        $bar = $this->barFade;
        if ($bar !== null && $bar->tickFor($this, $timestampMs)) {
            $busy = true;
        }

        return $busy;
    }

    /**
     * 布局后自检：视口与 build 时用的不一样 ⇒ 本帧重算几何并重造。
     * `BuildContext::$width/$height` 是**窗口**尺寸，表格实际拿到的是父给的约束
     * （减侧栏 / padding / 兄弟节点 / 底栏），首帧只能按窗口当上界估：
     * - 宽度估偏 ⇒ flex 列按大宽分，右边列被裁（5 列只见 3 列）；
     * - 高度估偏 ⇒ **行窗口**按窗口高造，虚拟化静默打折（造 6 行只为看 2 行），
     *   而且宽度不漂时永远不会被顺手带正 —— 全宽 + 限高的主内容区就是这种形态。
     * 阈值 0.5：亚像素抖动不引来重建。
     */
    public function pollConstraintDrift(): ?string
    {
        $constraints = $this->element()?->effectiveBoxOf(RenderTable::class)?->constraints();
        if ($constraints === null) {
            return null;
        }

        $parts = [];
        $w = self::driftOf('宽', $constraints->maxWidth, $this->builtViewportW);
        if ($w !== null) {
            $parts[] = $w;
        }
        $h = self::driftOf('高', $constraints->maxHeight, $this->builtViewportH);
        if ($h !== null) {
            $parts[] = $h;
        }

        if ($parts === []) {
            return null;
        }

        $this->markDirty();

        return 'Table: 视口' . \implode('、', $parts);
    }

    /** 单轴对账：`null` = 没漂（无界 / 未定过 / 差在阈值内都算没漂） */
    private static function driftOf(string $axis, float $limit, float $built): ?string
    {
        // 与 `boundedExtent()` 同一个口径：无界 / 非正都算"拿不到可用上界"——
        // build 侧这时会退回窗口尺寸，poll 侧若把 0 当真值就是每帧报漂移
        // （现象：每帧重建、节点表一路上涨，而画面看起来没变）。
        if (!\is_finite($limit) || $limit <= 0.0) {
            return null;
        }

        $now = \max(0.0, $limit);
        if ($built >= 0.0 && \abs($now - $built) <= 0.5) {
            return null;
        }

        return \sprintf(
            '%s %s → %.1f',
            $axis,
            $built < 0.0 ? '未定' : \sprintf('%.1f', $built),
            $now,
        );
    }

    // ── 编辑会话（`EditableText` + `PasteTarget`）────────────────────────

    /**
     * 正在编辑的格（**下标**；没在编辑 / 那一格已不存在 ⇒ `null`）。对外报下标、内部存 key。
     *
     * @return array{row: int, col: int}|null
     */
    public function editingCell(): ?array
    {
        $ref = $this->editSession->ref();
        if ($ref === null) {
            return null;
        }

        $row = $this->keyIndex($ref['row']);
        $col = $this->columnIndexOf($ref['col']);
        if ($row === null || $col === null) {
            return null;
        }

        return ['row' => $row, 'col' => $col];
    }

    /** 在编辑中（`EditableText` 的门控；`Application` 的剪贴板环靠它） */
    public function isEditing(): bool
    {
        return $this->editSession->isEditing();
    }

    /** 渲染外置用：当前编辑草稿的只读视图（`null` = 没在编辑） */
    public function editingDraft(): ?array
    {
        $ref = $this->editSession->ref();
        $draft = $this->editSession->draft();
        if ($ref === null || $draft === null) {
            return null;
        }

        return [
            'row' => $ref['row'],
            'col' => $ref['col'],
            'text' => $draft->text(),
            'caret' => $draft->caretOffset(),
            'selectionStart' => $draft->selectionStart(),
            'selectionEnd' => $draft->selectionEnd(),
            'composingStart' => $draft->composingStart(),
            'composingEnd' => $draft->composingEnd(),
        ];
    }

    /**
     * 进入编辑（键盘：`Enter` / `F2`；指针：双击）。返回 `false` = 这一格不能编辑 ⇒ **键不吃**。
     *
     * @param float|null $caretX 指针的内容坐标 x（`null` = 键盘进入 ⇒ 插入符落末尾）。
     *                           指针进编辑必须"点在哪字之间就落哪儿"。
     */
    private function beginEdit(int $row, int $col, ?float $caretX = null): bool
    {
        // 已有会话 ⇒ 先收口：同一行的另一格被双击时，旧草稿不能悄悄丢掉。
        if ($this->editSession->isEditing()) {
            $this->commitEditing();
        }

        $spec = $this->spec();
        $model = $spec->model;
        $columns = $spec->columns;

        if ($row < 0 || $row >= $model->rowCount() || !isset($columns[$col])) {
            return false;
        }

        $column = $columns[$col];
        if (!$column->isEditable()) {
            return false;
        }

        if (!$spec->hasIdentity) {
            // `build()` 已经为"没配行身份"响亮失败过，这里只是不崩
            return false;
        }

        // 起始文本与静态渲染同源（同一个 `textOf()`）⇒ 进入编辑的瞬间文字不跳。
        $rowData = $model->rowAt($row);
        $seed = $column->editableText($rowData, $row);
        $rowKey = $model->rowKey($row);
        $columnKey = $column->keyName();
        $caret = $caretX === null ? null : $this->pointerCaretOffset($column, $seed, $col, $caretX);

        $this->setState(function () use ($seed, $rowKey, $columnKey, $caret): void {
            $this->editSession->start(['row' => $rowKey, 'col' => $columnKey], $seed, $caret);
        });

        $this->editingValidatedFor = $this->spec();

        // 编辑格可能在视口外（键盘把光标移到这里之后又滚走了）
        $this->revealFocus();

        return true;
    }

    /**
     * 提交：**值真的变了才回调**，然后无条件结束会话。
     *
     * 先清会话再回调（应用在回调里重建表看到的是干净状态）；不夹取不校验（应用侧知识）。
     */
    private function commitEditing(): void
    {
        $this->commitIme();
        $pending = $this->editSession->pending();
        if ($pending === null) {
            return;
        }

        [$ref, $value, $changed] = $pending;

        $this->editSession->clear();

        $this->markDirty();

        if (!$changed) {
            return;   // 没改 ⇒ 不回调（G2：宁可少报，不可错报）
        }

        $handler = $this->handlers()->onCellEdit;
        if ($handler !== null) {
            $handler($ref['row'], $ref['col'], $value);
        }
    }

    /** 取消：丢弃草稿，不回调（`Esc`） */
    private function cancelEditing(): void
    {
        if (!$this->editSession->isEditing()) {
            return;
        }

        $this->editSession->clear();

        $this->markDirty();
    }

    /** 草稿在组字中有别的动作 / 提交会话 ⇒ 先把预编辑串原样提交 */
    private function commitIme(): void
    {
        $draft = $this->editSession->draft();
        if ($draft !== null && $draft->isComposing()) {
            $this->settleDraft($draft->commitComposing());
        }
    }

    /** 草稿变了 ⇒ 只重画（草稿不是应用数据，提交时才通知） */
    private function settleDraft(TextChange $change): void
    {
        if ($change === TextChange::None) {
            return;
        }

        $this->markDirty();
    }

    /**
     * 对当前草稿做一次操作并标脏（没在编辑 ⇒ 什么都不做）。
     *
     * @param \Closure(TextDraft): TextChange $op
     */
    private function draftOp(\Closure $op): void
    {
        $draft = $this->editSession->draft();
        if ($draft !== null) {
            $this->commitIme();
            $this->settleDraft($op($draft));
        }
    }

    /** 用户滚动 ⇒ 提交编辑（框架自己的 `ensureVisible()` 不算，见字段注释） */
    private function commitIfUserScrolled(): void
    {
        if ($this->revealScrollInFlight || !$this->editSession->isEditing()) {
            return;
        }

        $this->commitEditing();
    }

    /**
     * 编辑中的键位（**只在这一格可编辑时才有机会跑到**）。
     *
     * 字符 / 退格 / 方向 / Home / End / Shift+方向 / Ctrl+A 走 `TextKeymap`（与 `TextField`
     * 同一张表）；表格特有的收口只剩：Enter / ↑ / ↓ / F2 **提交**，Esc **取消**。
     */
    private function editKey(KeyEvent $event): bool
    {
        $draft = $this->editSession->draft();
        if ($draft === null) {
            return false;
        }

        $chord = $event->chord;
        if ($draft->isComposing() && $chord->is(KeyChord::escape())) {
            $this->settleDraft($draft->cancelComposing());

            return true;
        }

        $this->commitIme();

        if ($chord->is(KeyChord::escape())) {
            $this->cancelEditing();

            return true;
        }

        // ★ 提交 + 下移（Excel 的"回车往下走"）：连打几十行时手不用回键盘上半区。
        //   `F2` 只提交不移动 —— 它本来就是"进出编辑"的开关键。
        if ($chord->is(KeyChord::enter())) {
            $this->commitEditing();
            $this->moveFocusTo($this->cursor->row() + 1, $this->cursor->col());

            return true;
        }

        if ($chord->is(KeyChord::f(2))) {
            $this->commitEditing();

            return true;
        }

        if ($chord->is(KeyChord::up())) {
            $this->commitEditing();
            $this->moveFocusTo($this->cursor->row() - 1, $this->cursor->col());

            return true;
        }

        if ($chord->is(KeyChord::down())) {
            $this->commitEditing();
            $this->moveFocusTo($this->cursor->row() + 1, $this->cursor->col());

            return true;
        }

        $change = TextKeymap::apply($draft, $event);

        if ($change !== null) {
            $this->settleDraft($change);

            return true;
        }

        return false;   // 其余（含加速键）放行 —— 编辑中也要能按 Ctrl+S
    }

    /**
     * 插入符矩形（**窗口逻辑坐标**；`null` = 不在编辑 / 还没出盒）。
     * 编辑盒在表内（含滚动偏移），`RenderBox::absoluteOrigin()` 一次换算到窗口。
     */
    public function caretRect(): ?Rect
    {
        if ($this->editSession->draft() === null) {
            return null;
        }

        $element = $this->element();
        if ($element === null) {
            return null;
        }

        // ★ 按**编辑盒的 Widget** 找，不按"第一个 `RenderTextField`"：应用完全可以
        //   在别的列用 `cell()` 放一个输入框，那时"第一个"是别人的盒 ⇒ IME 候选窗
        //   贴到另一格（画面错位、不报错、只有真机能看出来）。
        $editor = $element->findElement(
            static fn(Element $candidate): bool => $candidate->widget() instanceof InlineEditorBox,
        );
        /** @var RenderTextField|null $editorBox */
        $editorBox = $editor?->effectiveBoxOf(RenderTextField::class);
        if ($editorBox === null) {
            return null;   // 编辑行被滚出窗口 / 还没 build 出盒
        }

        $local = $editorBox->caretRect();
        [$editorX, $editorY] = RenderBox::absoluteOrigin($editorBox);

        return new Rect(
            $editorX + $local->left,
            $editorY + $local->top,
            $local->width,
            $local->height,
        );
    }

    /**
     * `EditableText` 的按键入口。
     * 常规路径走不到：`Table` 声明了 `keyboard()`，`dispatchKey()` 先问它；
     * `handleFocusKey()` 已转给 `editKey()`。实现它是接口要求，也是不声明
     * `keyboard()` 时的兜底。
     */
    public function handleKey(KeyEvent $event): bool
    {
        return $this->editKey($event);
    }

    /** 编辑格内的 IME 组字（`TextEditingBridge::dispatchIme()` 投递） */
    public function applyIme(ImeEvent $event): void
    {
        $draft = $this->editSession->draft();
        if ($draft !== null) {
            $this->settleDraft(TextKeymap::applyIme($draft, $event));
        }
    }

    public function moveCaret(int $offset): void
    {
        $this->draftOp(static fn(TextDraft $draft): TextChange => $draft->moveCaret($offset));
    }

    public function extendSelectionTo(int $offset): void
    {
        $this->draftOp(static fn(TextDraft $draft): TextChange => $draft->extendSelectionTo($offset));
    }

    /**
     * 选中 `$offset` 所在的词（指针多击与 IME 共用这一份实现）。
     * 留在公开面供 IME 等按偏移选单位的调用方使用，不必再学格子几何。
     */
    public function selectWordAt(int $offset): void
    {
        $this->draftOp(static fn(TextDraft $draft): TextChange => $draft->selectWordAt($offset));
    }

    /** 选中 `$offset` 所在的段（单元格文本按 `\n` 切段） */
    public function selectParagraphAt(int $offset): void
    {
        $this->draftOp(static fn(TextDraft $draft): TextChange => $draft->selectParagraphAt($offset));
    }

    public function hasSelection(): bool
    {
        return $this->editSession->draft()?->hasSelection() ?? false;
    }

    public function selectedText(): string
    {
        return $this->editSession->draft()?->selectedText() ?? '';
    }

    public function replaceSelection(string $text): void
    {
        $this->draftOp(static fn(TextDraft $draft): TextChange => $draft->replaceSelection($text));
    }

    public function deleteSelection(): void
    {
        $this->draftOp(static fn(TextDraft $draft): TextChange => $draft->deleteSelection());
    }

    // ── 选区 / 剪贴板（TSV 纯函数在 `TableClipboard`）────────────────────

    /**
     * 一次选择点法：pick → 写回锚点 → 上报新选区。
     *
     * @param ?array{row: string|int, col: ?string} $anchor
     */
    private function pickSelection(
        TableSpec $view,
        TableSelection $selection,
        int $row,
        int $col,
        ?array $anchor,
        bool $ctrl,
        bool $shift,
    ): void {
        $picked = TableGridPicker::pick(
            $selection,
            $view->model,
            $view->columnKeyList,
            $row,
            $col,
            $view->selectionMode,
            $view->selectionBehavior,
            $anchor,
            $ctrl,
            $shift,
        );

        // Shift 不挪锚点（picker 返回旧锚点）；写回是为首次 Shift / 拖动把锚点落下来。
        $this->anchor = $picked[1];

        $this->handlers()->onSelectionChange?->__invoke($picked[0]);
    }

    /** `Shift+方向键`：从锚点扩到目标格并上报。首次进来先把锚点落成**移动之前**的光标格 */
    private function extendSelectionByKeyboard(int $row, int $col): void
    {
        $view = $this->spec();
        $selection = $view->selectionSet();
        if ($selection === null || !$view->hasIdentity) {
            return;
        }

        if ($this->anchor === null) {
            $this->anchor = TableClipboard::anchorAt($view, $this->cursor->row(), $this->cursor->col());
            if ($this->anchor === null) {
                return;
            }
        }

        $this->pickSelection($view, $selection, $row, $col, $this->anchor, false, true);
    }

    /** `Ctrl+A`：整表全选。结果与当前都是空 ⇒ 不通知（空表连按十次不该产生十次 `setState`） */
    private function selectAll(): void
    {
        $view = $this->spec();
        $selection = $view->selectionSet();
        if ($selection === null || !$view->hasIdentity) {
            return;
        }

        $next = TableGridPicker::selectAll($view->model, $view->columnKeyList, $view->selectionBehavior);

        if ($next->isEmpty() && $selection->isEmpty()) {
            return;
        }

        // 全选之后没有"起点"：下一次 Shift+点 应该重新落锚，而不是从某个角落扩
        $this->anchor = null;

        $this->handlers()->onSelectionChange?->__invoke($next);
    }

    /**
     * `Ctrl+C`：把选区拼成 TSV 交给应用。返回 `true` = 吃掉了这个键。
     *
     * 没声明 `onCopy()` 或选区为空 ⇒ `false`（键放行给应用；"没反应"正是用户预期）。
     */
    private function copySelection(): bool
    {
        $view = $this->spec();
        $copy = $this->handlers()->onCopy;
        if ($copy === null) {
            return false;
        }

        $selection = $view->selectionSet();
        if ($selection === null || $selection->isEmpty()) {
            return false;
        }

        $copy(TableClipboard::selectionAsTsv($view, $selection));

        return true;
    }

    /**
     * `Ctrl+X`：与 C 同源（同一份选区 → TSV），但另交一份待清格身份。
     * 控件不写剪贴板也不写数据，应用拿 TSV + `rowKey => list<colKey>` 自己清。
     * 没声明 `onCut()` 或选区为空 ⇒ `false`（键放行）。
     */
    private function cutSelection(): bool
    {
        $view = $this->spec();
        $cut = $this->handlers()->onCut;
        if ($cut === null) {
            return false;
        }

        $selection = $view->selectionSet();
        if ($selection === null || $selection->isEmpty()) {
            return false;
        }

        $cut(
            TableClipboard::selectionAsTsv($view, $selection),
            TableClipboard::selectedCellKeys($view, $selection),
        );

        return true;
    }

    /**
     * `Ctrl+V`：剪贴板 TSV 拆成矩形，从**光标格**起交给应用（A102）。
     *
     * 没声明 `onPaste()` / 剪贴板是空串 / 光标在表头 / 行没有身份 ⇒ `false`（键放行）。
     * 不裁剪也不校验块的大小 —— 越界与列映射是应用侧知识。
     */
    public function pasteText(string $text): bool
    {
        $view = $this->spec();
        $handler = $this->handlers()->onPaste;
        if ($handler === null || $text === '') {
            return false;
        }

        $anchor = TableClipboard::pasteAnchor(
            $view,
            $this->cursor->row(),
            $this->cursor->col(),
            $this->cursor->headerCol(),
        );
        if ($anchor === null) {
            return false;
        }

        $handler(TableClipboard::parseTsv($text), $anchor['row'], $anchor['col']);

        return true;
    }

    // ── 指针（悬停 / 拖选 / 多击；拖选刻意不逐帧上报）──────────────────────

    /** 悬停进入/离开——只在**目标真的变了**时推给盒重绘（不重建、不重排） */
    public function rowHover(string|int $key, int $index, bool $entered): void
    {
        if ($entered) {
            if ($this->hoverKey === $key) {
                return;
            }

            $this->hoverKey = $key;
            $this->pushHoverRow($index);

            return;
        }

        // 别的行的"离开"消息不该清掉当前悬停行（快速划过时顺序不保证）
        if ($this->hoverKey !== $key) {
            return;
        }

        $this->hoverKey = null;
        $this->pushHoverRow(null);
    }

    /** 把悬停行推到盒（`null` = 无悬停）；盒不在 ⇒ 下帧 build 会按 `hoverKey` 重新算 */
    private function pushHoverRow(?int $row): void
    {
        $box = $this->element()?->effectiveBoxOf(RenderTable::class);
        if ($box instanceof RenderTable) {
            $box->setHoverRow($row);
        }
    }

    public function hoverKey(): string|int|null
    {
        return $this->hoverKey;
    }

    /**
     * 行容器的指针入口：点击交 `noteRowTap()`，拖动框选在这里收。
     * 不另挂节点：`ownsPress: true` 已建立捕获，move / up 经 `dispatchToCapture()`
     * 直达同一回调；`$event->x/$y` 是根坐标 ⇒ "拖到第几行"自己反算，
     * 不必要求指针底下正是目标行（拖动时它是按下那一行）。
     */
    public function rowPointer(mixed $row, int $index, PointerEvent $event): void
    {
        if ($event->isMove()) {
            if ($this->editSession->textDragging()) {
                $this->extendTextDrag($event);

                return;
            }

            $this->extendDrag($event);

            return;
        }

        if ($event->isUp()) {
            if ($this->editSession->textDragging()) {
                $this->editSession->setTextDragging(false);

                return;
            }

            $this->endDrag();

            return;
        }

        if (!$event->isDown() || !$event->isPrimary()) {
            return;
        }

        $contentX = $this->pointerContentX($event->x);
        $col = $this->columnAtContentX($contentX, $this->cursor->col());

        // ★ 编辑格是"整格都是编辑面"：按在格内归文本（落插入符 / 拖选文字），
        //   不选行、不框选格子、更不提交。判据是格（行 + 列），不是文本盒的宽度 ——
        //   否则点在文字右侧的空白里会掉回行手势，插入符不动。
        if ($contentX !== null && $this->isEditingCell($index, $col)
            && $this->noteEditingTextPress($col, $contentX, $event)) {
            return;
        }

        $this->rowDrag->begin($index, $col, $event->x, $event->y);

        $this->noteRowTap($row, $index, $col, $contentX, $event);
    }

    /**
     * 编辑格内的按下：插入符落到指针处（`shift` 扩选），并起一次文字拖选。
     * 返回 `false` = 没接住（草稿没了 / 列不对），交回行手势。
     *
     * ★ 走的是自己的换算而不是 `TextEditingBridge::beginTextSelection()`：行容器
     *   `ownsPress: true` 已抢走按下，那条泛化路径根本到不了这里；而表格的编辑面
     *   是**整格**（含文字右侧的空白），不是文本盒那点宽度。
     */
    private function noteEditingTextPress(int $col, float $contentX, PointerEvent $event): bool
    {
        $draft = $this->editSession->draft();
        $columns = $this->spec()->columns;
        if ($draft === null || !isset($columns[$col])) {
            return false;
        }

        // 二击 / 三击是选词 / 选段（与双击进编辑同一份偏移换算），不落插入符
        if ($event->clickCount >= 2) {
            $this->selectInEditingDraft($col, $contentX, $event->clickCount);
            $this->editSession->setTextDragging(false);

            return true;
        }

        $offset = $this->pointerCaretOffset($columns[$col], $draft->text(), $col, $contentX);

        // 不带 Shift ⇒ 折叠到按下处；带 Shift ⇒ 活动端过去、锚点不动
        $this->settleDraft($event->shift ? $draft->extendSelectionTo($offset) : $draft->moveCaret($offset));

        // 锚点已定在草稿里（`moveCaret` 折叠 / `extendSelectionTo` 保留）⇒ 拖选只记开关
        $this->editSession->setTextDragging(true);

        return true;
    }

    /**
     * 拖选推进：活动端跟着指针走，锚点固定在按下处（列钉在编辑格上 ——
     * 拖出格子只让选区延伸到文本首/尾，不会串到别列）。
     */
    private function extendTextDrag(PointerEvent $event): void
    {
        $draft = $this->editSession->draft();
        $cell = $this->editingCell();
        $contentX = $this->pointerContentX($event->x);
        $columns = $this->spec()->columns;

        if ($draft === null || $cell === null || $contentX === null || !isset($columns[$cell['col']])) {
            $this->editSession->setTextDragging(false);

            return;
        }

        $offset = $this->pointerCaretOffset($columns[$cell['col']], $draft->text(), $cell['col'], $contentX);
        $this->settleDraft($draft->extendSelectionTo($offset));
    }

    /**
     * 拖动中：过了阈值才算拖，按根坐标反算行。
     * 拖出上下边界时滚半行，move 驱动而非定时器：拖动时指针本就在动，
     * 定时器要多一条常驻每帧路径。
     */
    private function extendDrag(PointerEvent $event): void
    {
        $drag = $this->rowDrag;
        if (!$drag->active()) {
            return;
        }

        $row = $this->pointerRowAt($event->y);
        if ($row === null) {
            return;
        }

        // ★ 列同样要反算（格级矩形靠它）：拖出表格右缘 / 落在空白里 ⇒ 停在当前列，
        //   而不是"整个矩形消失"。
        $anchor = $drag->anchor();
        $col = $this->columnAtContentX($this->pointerContentX($event->x), $anchor['col']);

        $wasDragging = $drag->dragging();
        $changed = $drag->extend($row, $col, $event->x, $event->y);
        if ($changed) {
            $this->markDirty();

            if (!$wasDragging) {
                return;   // 首帧置 `$to`：不滚（与旧实现同形）
            }
        }

        if ($drag->dragging()) {
            $this->dragScrollAt($event->y);
        }
    }

    /**
     * 松手：把"锚点到终点"变成一次选择上报。
     * 复用 `TableGridPicker` 的 Shift 语义（拖动 = 连续的 Shift 点击），不另写区间算法。
     * 拖动中不上报（受控，逐帧上报等于让应用每帧 setState），高亮靠拖动对象自画。
     */
    private function endDrag(): void
    {
        [$anchor, $to] = $this->rowDrag->end();

        if ($to === null) {
            return;   // 只是点击：down 时已办完，没有要擦的、也没有要报的
        }

        $this->markDirty();   // 擦掉拖动高亮

        if ($anchor === null || $to === $anchor) {
            return;
        }

        $view = $this->spec();
        $selection = $view->selectionSet();
        if ($selection === null) {
            return;
        }

        // ★ 锚点由**下标**换回 key：拖动起点是手势（下标），而选区是身份（key）
        $anchorCell = TableClipboard::anchorAt($view, $anchor['row'], $anchor['col']);
        if ($anchorCell === null) {
            return;
        }

        $this->pickSelection($view, $selection, $to['row'], $to['col'], $anchorCell, false, true);
    }

    /** 拖到行区上下边缘**之外**时滚半行（见 `extendDrag()` 的"move 驱动"） */
    private function dragScrollAt(float $clientY): void
    {
        $box = $this->element()?->effectiveBoxOf(RenderTable::class);
        $size = $box?->size();
        if ($box === null || $size === null) {
            return;
        }

        [, $tableY] = RenderBox::absoluteOrigin($box);
        $originY = $tableY + $box->contentOriginY();

        // 行区上边界是表头**下沿**（表头不参与滚动，拖进去不该滚）
        $top = $originY + $box->headerHeight();
        $bottom = $originY + $size->height;

        // ★ 读上一帧解析好的行高（`$geometry`）：Widget 侧现在可能是 `null`（跟随主题），
        //   而指针回调在 build 之外、没有 ctx 可回落。
        $rowHeight = $this->geometry?->rowHeight ?? 0.0;
        if ($rowHeight <= 0.0) {
            return;
        }

        $step = $rowHeight * 0.5;
        if ($clientY < $top) {
            $this->scrollBy(-$step);
        } elseif ($clientY > $bottom) {
            $this->scrollBy($step);
        }
    }

    /**
     * 根坐标 y ⇒ 行区**内容坐标**（`null` = 盒还不可用）。
     *
     * ★ 与 `pointerContentX()` 的差别只有"减表头高"这一处：行区内容坐标的 `y = 0`
     *   是第 0 行顶部，而表头是钉住的 chrome（`$offsetY` 也在这套坐标里）。
     */
    private function pointerContentY(float $clientY): ?float
    {
        $tableBox = $this->element()?->effectiveBoxOf(RenderTable::class);
        if ($tableBox === null) {
            return null;
        }

        [, $tableY] = RenderBox::absoluteOrigin($tableBox);

        return $clientY
            - $tableY
            - $tableBox->contentOriginY()
            - $tableBox->headerHeight()
            + $this->offsetY();
    }

    /**
     * 根坐标 y ⇒ 行下标（拖出上下边界夹到首/末行）。
     * 用 `RenderTable::headerHeight()` 而非声明值：表头可能被压过，量出的才是真布局。
     * 夹取语义在 `TableGeometry::rowAt()`。
     */
    private function pointerRowAt(float $clientY): ?int
    {
        $contentY = $this->pointerContentY($clientY);
        if ($contentY === null) {
            return null;
        }

        $g = $this->geometry;
        if ($g === null) {
            return null;
        }

        return $g->rowAt($contentY);
    }

    /**
     * 行被按下：先交 `onRowTap()`，再按模式算选择变化交出去。
     * 两者互不替代：启用选择的表也需要"点行打开详情"。
     * 用 Down 而非 Up：列表/表格的既有手感是按下即选。
     */
    private function noteRowTap(mixed $row, int $index, int $col, ?float $contentX, PointerEvent $event): void
    {
        // 走到这里 = 按下不在编辑格里（格内已在上游被文本手势接走）⇒ 一律提交。
        // 与 Excel / Qt 同口径：点到编辑格之外就收口。留会话会画两个"当前格"
        // ——焦点框在新格、编辑盒在旧格，接着打字改的是旧格。
        if ($this->editSession->isEditing()) {
            $this->commitEditing();
        }

        // 指针落在数据行 ⇒ 光标回到行区（表头框必须随之消失，不然两个焦点同时亮）
        if ($this->cursor->row() !== $index || $this->cursor->col() !== $col
            || $this->cursor->headerCol() !== null) {
            $this->moveCursor($index, $col);
        }

        // 双击 / 三击放在选择之前：本方法尾部有早退，双击不该被吃掉。
        // `clickCount >= 2` 让第 3、4 下也进来；已编辑时不重开由 `handleMultiClick()` 挡。
        // 不可编辑的列 ⇒ `beginEdit()` 返回 false，单击只落光标格。
        if ($contentX !== null && $event->clickCount >= 2) {
            $this->handleMultiClick($index, $col, $contentX, $event->clickCount);
        }

        $view = $this->spec();

        $tap = $this->handlers()->onRowTap;
        if ($tap !== null) {
            $tap($row, $index);
        }

        $selection = $view->selectionSet();
        if ($selection === null || !$view->hasIdentity
            || $index < 0 || $index >= $view->model->rowCount()) {
            return;
        }

        $this->pickSelection($view, $selection, $index, $col, $this->anchor, $event->ctrl, $event->shift);
    }

    /**
     * 双击 / 三击的分流（选词 / 选段）。
     * 连击计数不封顶，第 2、3、4 下都到这里；要分的是"在不在这格编辑"，不是第几下。
     * 已在编辑时不重开：重开会先提交草稿，应用没写回就丢字；同一格直接走选区。
     * 不可编辑的列 / 拿不到指针内容坐标 ⇒ 什么都不做。
     */
    private function handleMultiClick(int $row, int $col, float $contentX, int $count): void
    {
        if ($this->isEditingCell($row, $col)) {
            $this->selectInEditingDraft($col, $contentX, $count);

            return;
        }

        if ($count === 2) {
            $this->beginEdit($row, $col, $contentX);

            return;
        }

        // 三击及以上、还没在编辑 ⇒ 进编辑后立刻整段选中（"三击选中单元格"）
        if ($this->beginEdit($row, $col, $contentX)) {
            $this->selectInEditingDraft($col, $contentX, $count);
        }
    }

    /**
     * 当前编辑会话是不是**正好这一格**。
     *
     * ★ 不能拿行下标比：编辑会话存的是 **key**（排序后行下标会变），
     *   所以两边都按 key 解析一次再交 `TableEditSession::matches()`。
     */
    private function isEditingCell(int $row, int $col): bool
    {
        $spec = $this->spec();
        $columns = $spec->columns;
        if (!$spec->hasIdentity || !isset($columns[$col])
            || $row < 0 || $row >= $spec->model->rowCount()) {
            return false;
        }

        return $this->editSession->matches($spec->model->rowKey($row), $columns[$col]->keyName());
    }

    /**
     * 按指针位置选中词（双击）或段（三击）。
     * 偏移必须从指针重算：双击发生在词中间，插入符还停在上次点击处 ⇒ 会选到别的词。
     * 换算走 `pointerCaretOffset()`（与进编辑同一个函数），两份换算会差一个字符。
     * "几击 ⇒ 哪个单位"的映射只在这里，落点交 `selectWordAt()` / `selectParagraphAt()`。
     */
    private function selectInEditingDraft(int $col, float $contentX, int $count): void
    {
        $draft = $this->editSession->draft();
        $columns = $this->spec()->columns;
        if ($draft === null || !isset($columns[$col])) {
            return;
        }

        $offset = $this->pointerCaretOffset($columns[$col], $draft->text(), $col, $contentX);

        if ($count >= 3) {
            $this->selectParagraphAt($offset);

            return;
        }

        $this->selectWordAt($offset);
    }

    /**
     * 某个 key 在**当前行序**里的下标（排序/过滤后行序会变 ⇒ 不能缓存行号）。
     *
     * ★ 选择那一路已改走 `TableGridPicker`（它按模型现取行 key）；这里只剩编辑会话的
     *   "这个 key 还在不在"用途。
     */
    private function keyIndex(string|int $key): ?int
    {
        $spec = $this->spec();
        if (!$spec->hasIdentity) {
            return null;
        }

        $count = $spec->model->rowCount();
        for ($index = 0; $index < $count; $index++) {
            if ($spec->model->rowKey($index) === $key) {
                return $index;
            }
        }

        return null;
    }

    // ── 列宽拖拽 / 表头点击 ──────────────────────────────────────────────

    /** 表头被按下：排序点击（指针与键盘共用此处；`$multi` 来自 Pointer/Key 的 shift） */
    public function headerPointer(TableColumn $column, int $columnIndex, bool $shift): void
    {
        // 点表头 = 点到编辑格之外：先收口（排序会把正在编辑的行挪走，会话跟着数据飘）
        if ($this->editSession->isEditing()) {
            $this->commitEditing();
        }

        $notify = $this->handlers()->onSortChange;
        if ($notify === null) {
            return;
        }

        $current = $this->spec()->sort;
        $key = $column->keyName();
        $notify($shift ? $current->cycleMulti($key) : $current->cycle($key), $columnIndex);
    }

    /** 鼠标停到 / 离开某列的分割线（状态没变就不标脏） */
    public function dividerHover(string $key, bool $entered): void
    {
        if (!$this->columnDrag->noteHover($key, $entered)) {
            return;
        }

        $this->markDirty();
    }

    /** 列宽手柄的指针事件：按下记起点 / 拖动上报 / 抬起收口 */
    public function resizePointer(TableColumn $column, float $width, PointerEvent $event): void
    {
        if ($event->isDown() && $event->isPrimary()) {
            $this->columnDrag->beginResize($column->keyName(), $event->x, $width);

            return;
        }

        if ($event->isMove()) {
            $this->dragResize($column, $event->x);

            return;
        }

        if ($event->isUp() || $event->isLeave()) {
            $this->endResize($column);
        }
    }

    /**
     * 拖动中：`起始宽 + 增量`，再过一遍 `clampWidth()`。
     * 增量用事件坐标直接相减（不减 `absoluteOrigin`）：只有差值有意义，平移不影响。
     * 在这里夹：min/max 是列的硬约束，交给应用再夹等于同一件事做两遍。
     */
    private function dragResize(TableColumn $column, float $pointerX): void
    {
        $drag = $this->columnDrag;
        $startX = $drag->startX();
        if ($startX === null) {
            return;
        }

        $notify = $this->handlers()->onColumnResize;
        if ($notify === null) {
            return;
        }

        $width = $column->clampWidth($drag->startWidth() + ($pointerX - $startX));
        if ($width === $drag->lastWidth()) {
            return;   // 夹住之后没变（拖到 min 还在继续拖）⇒ 不刷帧
        }

        $drag->noteWidth($width);
        $notify($column->keyName(), $width, false);
    }

    /**
     * 抬起 / 拖出窗口：上报 `$finished = true`，清掉临时量。
     * 报最后那个值而非按抬起位置重算：`leave` 时指针已在窗外，且应用已采纳拖动值，
     * 回退会让列跳回去。纯点一下手柄（没 move）不上报：那不是改了列宽。
     */
    private function endResize(TableColumn $column): void
    {
        $width = $this->columnDrag->endResize();
        if ($width === null) {
            return;
        }

        $notify = $this->handlers()->onColumnResize;
        if ($notify !== null) {
            $notify($column->keyName(), $width, true);
        }
    }

    // ── 构建（校验 → 编辑前置 → 几何 → 渲染外置）──────────────────────────

    /** 一帧的总装：编辑前置 → 几何 → 交 `TableBuilder` 渲染（只看快照 + 经 `TableHost` 回发） */
    public function build(BuildContext $ctx): Widget
    {
        $spec = $this->spec();
        $columns = $spec->columns;

        $this->prepareEditor($ctx, $spec);

        [$viewportW, $viewportH] = $this->viewportEstimate($ctx);
        $this->builtViewportW = $viewportW;
        $this->builtViewportH = $viewportH;
        $g = $this->settleGeometry($ctx, $spec, $columns, $viewportW, $viewportH);

        return (new TableBuilder($spec, $g, $this))->build($ctx, $this->barOpacity());
    }

    /**
     * 建盒前的编辑前置：量宽（指针落插入符要用）＋ 会话存活检查。
     * 行/列被删或换数据源后编辑引用会指向不存在的 key ⇒ 当场结束编辑，
     * 否则继续打字是对着空气改。build 期直接改字段，不标脏。
     */
    private function prepareEditor(BuildContext $ctx, TableSpec $spec): void
    {
        // 指针落插入符要"建盒之前"量宽（见 `$editorMetrics` 的注释）
        $this->editorMetrics = $ctx->metrics();
        $this->editorStyle = InlineEditorBox::editorStyle($ctx);

        $ref = $this->editSession->ref();
        if ($ref === null) {
            $this->editingValidatedFor = null;

            return;
        }

        // 会话存活只在声明变化或新开会话时校验一次：打字只标脏重建、声明没变，
        // 不必每键都扫全表。
        if ($this->editingValidatedFor === $spec) {
            return;
        }

        $this->editingValidatedFor = $spec;

        if ($this->keyIndex($ref['row']) !== null && $this->columnIndexOf($ref['col']) !== null) {
            return;
        }

        $this->editSession->clear();
    }

    /**
     * 一帧的几何快照（`TableGeometry`），并把夹取结果写回活字段。
     * 列宽 / 内容宽高 / 两轴夹取 / 行列窗口全在这里算一次，别处只读快照；
     * 坐标有两族（内容 / 视口），见 `PITFALLS.md`「坐标两族」。
     * 写回活字段但不标脏：内容会变短，旧值大于新上限时增量会消耗死区 ⇒
     * "拖着条画面不动"。写回走 `set()` 而非 `move()`，避免二次夹取。
     *
     * @param list<TableColumn> $columns
     */
    private function settleGeometry(
        BuildContext $ctx,
        TableSpec $spec,
        array $columns,
        float $viewportW,
        float $viewportH,
    ): TableGeometry {
        // ★ 行高 / 表头高只在这里解析：显式值 > 主题 > 表里的 baseline。
        //   放在 build 期是因为只有这里才有 ctx —— `Table` 是 Widget，不该拿自己
        //   所在子树的环境（否则同一份 Widget 不能被两处复用）。
        $g = TableGeometry::compute(
            $this->resolveWidths($columns, $viewportW),
            $spec->rowHeightPx ?? $ctx->metric(MetricToken::RowHeight),
            $spec->rowCount(),
            $spec->headerHeightPx ?? $ctx->metric(MetricToken::HeaderHeight),
            $spec->columnSpacingPx,
            $viewportW,
            $viewportH,
            $this->offsetX(),
            $this->offsetY(),
            $spec->cacheExtentPx,
        );
        $this->geometry = $g;

        $this->lane(Axis::Vertical)->set($g->offsetY);
        $this->lane(Axis::Horizontal)->set($g->offsetX);

        $this->createdRows = $g->createdRows();
        $this->createdColumns = $g->createdColumns();

        // 光标格跟着行列数夹（行/列被删后不能停在不存在的位置），build 期直接写字段。
        // 走 `placeCursor()`：表头光标同样要夹，否则焦点框静默消失而光标仍算在表头。
        $this->placeCursor($this->cursor->row(), $this->cursor->col(), $this->cursor->headerCol());

        return $g;
    }

    /** 滚动条的淡出透明度（`barFade` 懒建 ⇒ 没有就是 1.0）。 */
    private function barOpacity(): float
    {
        return $this->barFade?->opacity() ?? 1.0;
    }

    /**
     * 把列声明摊平成 `Layout\ColumnWidths` 的入参（列宽 ①②③，④ override 最优先）。
     * 只搬字段，分配规则全在纯函数里（可单测）。
     *
     * @param list<TableColumn> $columns
     * @return array<int, float>
     */
    private function resolveWidths(array $columns, float $viewportW): array
    {
        $specs = [];
        foreach ($columns as $column) {
            $spec = $column->widthSpec();
            $specs[] = [
                'key'    => $column->keyName(),
                'flex'   => $spec->isFlex(),
                'weight' => $spec->isFlex() ? $spec->weight() : 0.0,
                'px'     => $spec->isFlex() ? 0.0 : $spec->px(),
                'min'    => $column->minWidthPx(),
                'max'    => $column->maxWidthPx(),
            ];
        }

        return ColumnWidths::resolve(
            $specs,
            $this->spec()->columnWidths,
            $viewportW,
            $this->spec()->columnSpacingPx,
        );
    }

    /**
     * 视口两轴长度：取本帧布局约束（`RenderBox::constraints()`），与 `RenderTable`
     * 自己算视口用的是同一份数。无界 / 还没排过 ⇒ 退回 `ctx`（浮层里主轴无界）。
     *
     * ★ 一次查盒拿两轴：宽度与高度**都要**对账，分两次调用就是两次沿父链找盒。
     *
     * @return array{0: float, 1: float} [宽, 高]
     */
    private function viewportEstimate(BuildContext $ctx): array
    {
        $constraints = $this->element()?->effectiveBoxOf(RenderTable::class)?->constraints();

        return [
            self::boundedExtent($constraints?->maxWidth, $ctx->width),
            self::boundedExtent($constraints?->maxHeight, $ctx->height),
        ];
    }

    /** 有界取约束，否则取窗口尺寸（无界 / 未排 / 非正都算"没有可用上界"） */
    private static function boundedExtent(?float $limit, float $fallback): float
    {
        if ($limit !== null && !\is_infinite($limit) && $limit > 0.0) {
            return $limit;
        }

        return \max(0.0, $fallback);
    }

    // ── `TableHost` 渲染查询 ─────────────────────────────────────────────

    public function hasFocus(): bool
    {
        return $this->hasFocus;
    }

    /** @return array{0: int, 1: int}|null 拖动中的行区间（闭区间；`null` = 没在拖） */
    public function dragRowSpan(): ?array
    {
        return $this->rowDrag->rowSpan();
    }

    /** @return array{rowLow: int, rowHigh: int, colLow: int, colHigh: int}|null */
    public function dragCellRange(): ?array
    {
        return $this->rowDrag->cellRange();
    }

    public function dividerHighlighted(string $columnKey): bool
    {
        return $this->columnDrag->highlighted($columnKey);
    }

    // ── 声明 / 回调读取 ──────────────────────────────────────────────────

    /** 当前 `Table` 声明对象（事件回调住在它上面，快照不复制闭包） */
    private function view(): Table
    {
        $widget = $this->widget();
        if (!$widget instanceof Table) {
            // 框架不变量：StatefulElement 按 get_class 配对，配错不可能发生
            Errors::report('TableState 只能配 Table（框架内部不变量被破坏）');
        }

        return $widget;
    }

    /** 事件回调包（每次现取：它只是 8 个字段的只读视图，不参与每帧构建） */
    private function handlers(): TableHandlers
    {
        return $this->view()->handlers();
    }

    /**
     * 当前 `Table` 声明的快照（校验只在此处做一次，见 `TableSpec::of()`）。
     *
     * ★ 按 Widget 实例缓存：滚动 / 悬停 / 移光标引起的重建复用同一份快照，
     *   契约校验与能力位扫描不再落在热路径上。
     */
    private function spec(): TableSpec
    {
        $widget = $this->view();

        if ($this->specWidget !== $widget) {
            $this->specCache = TableSpec::of($widget);
            $this->specWidget = $widget;
        }

        /** @var TableSpec $spec */
        $spec = $this->specCache;

        return $spec;
    }
}
