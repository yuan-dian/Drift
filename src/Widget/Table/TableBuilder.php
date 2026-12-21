<?php
declare(strict_types=1);

namespace Drift\Widget\Table;

use Drift\Geometry\Alignment;
use Drift\Geometry\EdgeInsets;
use Drift\Geometry\FlexAlign;
use Drift\Geometry\Rect;
use Drift\Input\CursorShape;
use Drift\Input\PointerEvent;
use Drift\Input\SemanticsRole;
use Drift\Rendering\Color;
use Drift\Text\TextAlign;
use Drift\Widget\BuildContext;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\Icon;
use Drift\Widget\IconName;
use Drift\Widget\InlineEditorBox;
use Drift\Widget\Padding;
use Drift\Widget\Row;
use Drift\Widget\SizedBox;
use Drift\Widget\Spacer;
use Drift\Widget\Stack;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 表格渲染：只看快照（`TableSpec` + `TableGeometry`），只经 `TableHost` 回发事件。
 *
 * 一帧一个实例（`TableState::build()` 现造），不缓存、不反向读状态机字段：
 * - 本帧要画的交互态（悬停 / 拖动 / 编辑 / 焦点）经 `TableHost` 查询；
 * - 指针 / 悬停 / 排序 / 调宽经 `TableHost` 回发；
 * - 选中集经 `TableSpec::selectionSet()` 读（`get()` 登记读点 ⇒ 通道形态只重建表格子树）。
 *
 * @internal 应用只认 `Table`
 */
final class TableBuilder
{
    /**
     * 本帧的编辑草稿（`null` = 没在编辑）—— 一帧只取一次，逐格比对。
     *
     * @var array{row: string|int, col: string, text: string, caret: int, selectionStart: int, selectionEnd: int}|null
     */
    private ?array $draft;

    /** 本帧的选中集（`null` = 未启用选择）；一帧读一次，`get()` 登记读点 */
    private ?TableSelection $selection;

    /**
     * 本帧的交互态快照（拖动区间 / 悬停行 / 主题）——一帧只取一次。
     *
     * ★ 原先在 `rowBackground()` 每行、`cellTint()` 每格现问宿主：`dragCellRange()`
     *   每次还新建数组，可见区一帧就是几百次调用。交互态在 build 期内不会变。
     */
    private ?array $dragCellRange;

    private ?array $dragRowSpan;

    private string|int|null $hoverKey;

    /** 本帧表格配色（解析成 Rendering 的 `Color` 落字段；Widget 层不得 import Theme） */
    private Color $selectedFill;

    private Color $hoverFill;

    private Color $stripedFill;

    private Color $sortArrow;

    private Color $divider;

    private Color $activeDivider;

    public function __construct(
        private readonly TableSpec $spec,
        private readonly TableGeometry $g,
        private readonly TableHost $host,
    ) {
        $this->draft = $host->editingDraft();
        $this->selection = $spec->selectionSet();
        $this->dragCellRange = $host->dragCellRange();
        $this->dragRowSpan = $host->dragRowSpan();
        $this->hoverKey = $host->hoverKey();
    }

    /** 一帧的总装：表头 + 行区 → `TableBox`（含两个互斥的焦点框）。 */
    public function build(BuildContext $ctx, float $barOpacity): Widget
    {
        // 主题解析一帧一次：颜色落到字段，后续每行 / 每格不再回调主题。
        $theme = $ctx->theme();
        $palette = $theme->tableTheme();
        $this->selectedFill = $palette->selectedFill($theme);
        $this->hoverFill = $palette->hoverFill($theme);
        $this->stripedFill = $palette->stripedFill($theme);
        $this->sortArrow = $palette->sortArrow($theme);
        $this->divider = $palette->divider($theme);
        $this->activeDivider = $palette->activeDivider($theme);

        return TableBox::make(
            $this->g->offsetX,
            $this->g->offsetY,
            $this->g->contentW,
            $this->g->headerHeight,
            $this->g->contentH,
            // 窗的起点 = 行区内容坐标里"第 rowFirst 行"的 y —— 与 `RenderScrollView`
            // 的 `sliceOrigin` 同一含义（**行区**坐标，不含表头高；见 `TableGeometry::$bodyH`）。
            $this->g->rowFirst * $this->g->rowHeight,
            $this->headerRow(),
            $this->buildBody($ctx),
            $barOpacity,
            $this->focusRect(),
            $this->headerFocusRect(),
        );
    }

    /**
     * 行区：只造窗口内的行，每行 = 格子 ＋ 行容器装饰。
     */
    private function buildBody(BuildContext $ctx): Widget
    {
        $spec = $this->spec;
        $g = $this->g;
        $model = $spec->model;
        $columns = $spec->columns;
        $spacing = $g->spacing;
        // 交互行 = 可选中 / 有 tap / 有可编辑列；都没有 ⇒ 纯展示表，不挂 hover、不算 key。
        // 可编辑列必须算进来：双击进编辑走行容器 pointer，行不交互 ⇒ `editable()`
        // 声明了却进不去（不报错，只有 Tab+Enter 能用）。
        $interactive = $spec->interactive();

        $lines = [];
        for ($i = $g->rowFirst; $i < $g->rowLast; $i++) {
            $row = $model->rowAt($i);
            $rowKey = null;

            // 行身份按需算：`rowKey()` 是应用模型的回调，纯展示表不该付这笔钱；
            // 编辑中的表也要算（定位靠 row key），即使 `$interactive` 为 false。
            if (($interactive || $this->draft !== null) && $spec->hasIdentity) {
                $rowKey = $model->rowKey($i);
            }

            $cells = [];
            for ($j = $g->colFirst; $j < $g->colLast; $j++) {
                $cells[] = $this->cellShell(
                    $this->cellContent($ctx, $row, $i, $columns[$j], $rowKey),
                    $g->widths[$j],
                    $columns[$j],
                    // ★ 格级选中的底色按格加在这一层：`cellBuilder` 完全不知道
                    //   自己被选中（加选择不用改每列 cell）。
                    $this->cellTint($i, $j, $rowKey, $columns[$j]->keyName()),
                );
            }

            // ★ key = **绝对序号**（不是窗内序号）：窗口滑动一格时第 k 行仍是第 k 行
            //   ⇒ diff 只增删两端各一个 Element，中间全部复用（同 LazyListState）。
            $rowWidget = Row::make()->children($cells)->spacing($spacing)->cross(FlexAlign::Center);

            // 被裁掉的前缀列用左内边距撑住（`colLeading`）：否则横向越滚越偏。
            // 用内边距而非 `SizedBox` 占位：`Row` 的 spacing 会在占位与首格间多添一个 gap。
            if ($g->colLeading > 0.0) {
                $rowWidget = $rowWidget->padding(EdgeInsets::only(left: $g->colLeading));
            }

            $line = SizedBox::make($rowWidget)
                ->width($g->contentW)
                ->height($g->rowHeight)
                ->key($i);

            $bg = $this->rowBackground($i, $rowKey);
            if ($bg !== null) {
                $line = $line->background($bg);
            }

            if ($interactive) {
                // 行级输入声明挂在行容器（不是每个 cell）：`hover()` / `pointer()` 沿父链
                // 找最深声明者 ⇒ cell 里的按钮自己声明时自然赢。
                //
                // 必须 `ownsPress: true`：行没有激活语义，不抢按下则回调收不到 down；
                // 捕获期派发固定给两参 `(PointerEvent, Element)`，少一个 AOT 下 Fatal
                // （被捕获期 try/catch 接住 ⇒ 现象是整页错误占位）。
                $line = $line->pointer(
                    function (PointerEvent $event, Element $self) use ($row, $i): ?CursorShape {
                        $this->host->rowPointer($row, $i, $event);

                        return null;
                    },
                    ownsPress: true,
                );

                if ($rowKey !== null) {
                    $line = $line->hover(function (bool $entered) use ($rowKey): void {
                        $this->host->rowHover($rowKey, $entered);
                    });
                }
            }

            // 语义声明放在链末尾只是阅读顺序 —— `background()` / `pointer()` / `hover()`
            // 都 `return $this`（实测三处同一实例），先声明也读得到。
            // 真正的约束是**只有"可选中 + 整行选择"才声明**：纯展示表挂
            // `SelectionItemPattern` 是假承诺；格级行为下整行报"已选"与画面只亮两格矛盾。
            if ($this->selection !== null && $rowKey !== null) {
                $line->semantics(
                    SemanticsRole::Row,
                    $ctx->text('table.row', '行 :number', ['number' => $i + 1]),
                );
                if ($spec->selectionBehavior === TableSelectionBehavior::Rows) {
                    $line->semanticsState(selected: $this->selection->has($rowKey));
                }
            }

            $lines[] = $line;
        }

        return Column::make()->children($lines);
    }

    /**
     * 行的底色：选中 > 悬停 > 斑马，都不适用才 `null`（透出表格底）。
     * 三态合成在一处：行容器只收一个颜色，`cellBuilder` 不知道自己被选中。
     * 不叠加（选中色 + 悬停色）：叠出的颜色在两套主题下都不可控。
     */
    private function rowBackground(int $index, string|int|null $key): ?Color
    {
        // ★ 格级行为下，拖动与选中都按**格**染（见 `cellTint()`）—— 整行不再染，
        //   否则"选了 2 格"会表现成"整行都选中了"，那是另一套语义。
        if ($this->spec->selectionBehavior === TableSelectionBehavior::Rows) {
            // ★ 拖动中的区间**压过**受控选中集：选区是受控的（应用收到上报才会变），
            //   而拖动中刻意不逐帧上报 ⇒ 不叠这一层的话高亮不跟手。
            $span = $this->dragRowSpan;
            if ($span !== null && $index >= $span[0] && $index <= $span[1]) {
                return $this->selectedFill;
            }

            if ($key !== null && $this->selection !== null && $this->selection->has($key)) {
                return $this->selectedFill;
            }
        }

        if ($key !== null && $this->hoverKey === $key) {
            return $this->hoverFill;
        }

        return $this->spec->striped && $index % 2 === 1 ? $this->stripedFill : null;
    }

    /**
     * 一格的选中底色（只在格级行为下非 `null`）。
     * 拖动矩形自己算、受控选区走 `TableSelection::covers()`，拖动压过受控。
     * 列 key 由调用方递进来，不再查列序。
     */
    private function cellTint(
        int $index,
        int $col,
        string|int|null $rowKey,
        string $colKey,
    ): ?Color {
        if ($this->spec->selectionBehavior !== TableSelectionBehavior::Cells) {
            return null;
        }

        $range = $this->dragCellRange;
        if ($range !== null
            && $index >= $range['rowLow'] && $index <= $range['rowHigh']
            && $col >= $range['colLow'] && $col <= $range['colHigh']) {
            return $this->selectedFill;
        }

        if ($rowKey === null) {
            return null;
        }

        if ($this->selection !== null && $this->selection->covers($rowKey, $colKey)) {
            return $this->selectedFill;
        }

        return null;
    }

    /**
     * 表头一行：与数据行同宽同内边距（否则文字不齐）。
     * 不加斑马、不参与选择：它是 chrome，`RenderTable` 单独给底色与裁剪区。
     */
    private function headerRow(): Widget
    {
        $g = $this->g;
        $columns = $this->spec->columns;
        $sort = $this->spec->sort;

        $cells = [];
        for ($j = $g->colFirst; $j < $g->colLast; $j++) {
            $cells[] = $this->headerCell($columns[$j], $g->widths[$j], $sort, $j, $g->headerHeight);
        }

        $row = Row::make()->children($cells)->spacing($g->spacing)->cross(FlexAlign::Center);

        // ★ 与数据行用同一个 `colLeading`：表头与行区各算一次必然漂，这里刻意与
        //   `buildBody()` 写成同形。
        if ($g->colLeading > 0.0) {
            $row = $row->padding(EdgeInsets::only(left: $g->colLeading));
        }

        return $row
            ->width($g->contentW)
            ->height($g->headerHeight);
    }

    /**
     * 一格表头：标题 +（参与排序时）方向箭头 +（可排时）点击。
     * 箭头只画在正在排序的列："有箭头"即"在排序"，画面只有一个焦点；
     * 可排未排的列靠手形光标提示。箭头在标题右侧，出现/消失时文字不动。
     */
    private function headerCell(
        TableColumn $column,
        float $width,
        TableSort $sort,
        int $columnIndex,
        float $headerHeight,
    ): Widget {
        $title = Text::make($column->titleText())->bold();
        $dir = $sort->directionOf($column->keyName());

        $content = $title;
        if ($dir !== null) {
            $icon = $dir === TableSortDirection::Ascending ? IconName::ArrowUp : IconName::ArrowDown;
            $content = Row::make()
                ->children([$title, Icon::make($icon, 12.0)->color($this->sortArrow)])
                ->spacing(4.0)
                ->cross(FlexAlign::Center);
        }

        $cell = $this->cellShell($content, $width, $column);

        // 叠层顺序 = 内容 → 右缘分割线 → 手柄。每列都叠：线是列边界、手柄只可调列有。
        // 分割线必须是浮层：当 `Row` 兄弟节点会被列宽分配算进去 ⇒ 表头与数据行错位。
        // 手柄包在 `Stack` 里：`pointerOwner()` 遇第一个 ownsPress 节点就返回 ⇒
        // 命中手柄手柄赢、命中格内整格赢，不需改路由。
        $overlay = [$cell, $this->headerDivider($column, $headerHeight)];

        if ($column->isResizable()) {
            $overlay[] = $this->resizeHandle($column, $width, $headerHeight);
        }

        $cell = Stack::make()->alignment(Alignment::topRight())->children($overlay);

        if (!$column->isSortable()) {
            return $cell;
        }

        // ★ `ownsPress: true` 与行级点击同一条理由：表头既不可聚焦也不是
        //   `Activatable` ⇒ 默认路径走 `focusHit + activateFocusedWidget()`，
        //   回调根本收不到 down（`PITFALLS.md`「pointer 回调的三种静默不生效」）。
        return $cell
            ->cursor(CursorShape::PointingHand)
            ->pointer(
                function (PointerEvent $event, Element $self) use ($column, $columnIndex): ?CursorShape {
                    if ($event->isDown() && $event->isPrimary()) {
                        $this->host->headerPointer($column, $columnIndex, $event->shift);
                    }

                    return null;
                },
                ownsPress: true,
            );
    }

    /**
     * 表头列右缘的分割线（1px 发丝线，全表头高）。
     * 每列都画，含最后一列（它就是表格右边框，也是"表格到此为止"的界）。
     * 平时 `Border`，悬停右缘或拖动时变 `Accent`：这是"哪里能拖"的事前提示，
     * 光标变 `SizeWE` 要命中后才出现，来不及定位。
     * 高度取表头高而非 `Stack` 整体高：后者取 max(子)，内容矮时线会留缺口。
     */
    private function headerDivider(TableColumn $column, float $headerHeight): Widget
    {
        return SizedBox::make()
            ->width(self::DIVIDER_W)
            ->height($headerHeight)
            ->background($this->dividerColor($column));
    }

    /**
     * 分割线取色：悬停 / 拖动该列 ⇒ `Accent`，否则 `Border`。
     *
     * ★ 用列 key 比对而不是列序号：拖动中被重建的是整个表头，序号会随 `columns`
     *   顺序稳定，但 key 是本仓一贯的"列身份"（`TableSort` / `columnWidths` 也用它）。
     */
    private function dividerColor(TableColumn $column): Color
    {
        return $this->host->dividerHighlighted($column->keyName())
            ? $this->activeDivider
            : $this->divider;
    }

    /**
     * 列宽手柄：表头右缘一条 5px 的透明命中区。
     * 自己不画：可见的线是 `headerDivider()`（每列都有），手柄只管命中区 / 光标 /
     * 上报 hover 与拖动。线每列都有，命中区只可调列有（不给不可拖的列假暗示）。
     * 用 `Stack(TopRight)` 浮在格上，不做格内子节点：后者会被列宽分配算进去
     * （内容宽被吃掉 5px，越拖越窄）。高度取表头高覆盖整条表头。
     */
    private function resizeHandle(TableColumn $column, float $width, float $headerHeight): Widget
    {
        return SizedBox::make()
            ->width(self::RESIZE_HANDLE_W)
            ->height($headerHeight)
            ->cursor(CursorShape::SizeWE)
            ->hover(function (bool $entered) use ($column): void {
                $this->host->dividerHover($column->keyName(), $entered);
            })
            ->pointer(
                function (PointerEvent $event, Element $self) use ($column, $width): ?CursorShape {
                    $this->host->resizePointer($column, $width, $event);

                    return null;
                },
                ownsPress: true,
            );
    }

    /**
     * 一格的内容：编辑中的那格换成原地编辑器，其余照列定义造。
     * 只换内容不换容器：宽度 / 内边距 / 对齐仍由 `cellShell()` 给，进编辑文字不动。
     * 判格用 row key + 列 key 而非下标：排序换行序后编辑器跟着数据走。
     */
    private function cellContent(BuildContext $ctx, mixed $row, int $index, TableColumn $column, string|int|null $rowKey): Widget
    {
        $draft = $this->draft;

        if ($draft !== null && $rowKey !== null
            && $draft['row'] === $rowKey
            && $draft['col'] === $column->keyName()) {
            return InlineEditorBox::make(
                $draft['text'],
                $draft['caret'],
                $draft['selectionStart'],
                $draft['selectionEnd'],
                $draft['composingStart'] ?? null,
                $draft['composingEnd'] ?? null,
            );
        }

        return $column->buildCell($row, $index, $ctx);
    }

    /**
     * 一格的容器：**定宽 + 左右内边距 + 可选对齐**。
     *
     * ★ 对齐用 `Spacer` 推开而不是改文本样式：`cell()` 给的是任意 Widget，
     *   改不到它内部的 `Text`。★ `Start`（绝大多数列）**零额外包装**。
     */
    private function cellShell(Widget $content, float $width, TableColumn $column, ?Color $tint = null): Widget
    {
        $align = $column->alignMode();

        if ($align === TextAlign::End) {
            return $this->paddedCell(
                Row::make()->children([Spacer::make(), $content])->cross(FlexAlign::Center),
                $width,
                $column,
                $tint
            );
        }

        if ($align === TextAlign::Center) {
            return $this->paddedCell(
                Row::make()->children([Spacer::make(), $content, Spacer::make()])->cross(FlexAlign::Center),
                $width,
                $column,
                $tint,
            );
        }

        return $this->paddedCell($content, $width, $column, $tint);
    }

    /** 内边距 + 定宽（`0` 内边距时省掉一层 `Padding`）+ 可选选中底色 */
    private function paddedCell(Widget $inner, float $width, TableColumn $column, ?Color $tint = null): Widget
    {
        $pad = $column->paddingX();
        if ($pad <= 0.0) {
            $box = SizedBox::make($inner)->width($width);
        } else {
            $box = SizedBox::make(Padding::make($inner)->symmetric($pad, 0.0))->width($width);
        }

        // ★ 底色加在**格子这一层**（不是内层内容）：内边距与对齐都在它里面，
        //   选中色因此正好铺满"这一格"，不会溢到列间缝隙。
        return $tint === null ? $box : $box->background($tint);
    }

    /**
     * 数据行焦点框（行区坐标；失焦 / 光标在表头 / 还没布局 ⇒ `null`）。
     * 只在**有焦点**时给框：失焦却画焦点框就是撒谎。
     */
    private function focusRect(): ?Rect
    {
        if (!$this->host->hasFocus() || $this->host->headerFocusedColumn() !== null) {
            return null;
        }

        $pos = $this->host->cursorPosition();

        return $this->g->cellRect($pos['row'], $pos['col']);
    }

    /**
     * 表头焦点框（表头区坐标，y 从 0）：它在 `RenderTable` 另一个裁剪区里画，
     * 拿行区坐标会差一个表头高。与数据行框**互斥**：光标只会在一处。
     */
    private function headerFocusRect(): ?Rect
    {
        if (!$this->host->hasFocus()) {
            return null;
        }

        $col = $this->host->headerFocusedColumn();

        return $col === null ? null : $this->g->headerRect($col);
    }

    /** 列宽手柄的命中区宽（逻辑像素）—— 与 Excel 同量级 */
    private const float RESIZE_HANDLE_W = 5.0;

    /** 表头列分割线宽（逻辑像素）—— 发丝线，1px 是 DPI 下的最小可辨宽度 */
    private const float DIVIDER_W = 1.0;
}
