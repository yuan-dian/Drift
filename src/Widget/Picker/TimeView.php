<?php
declare(strict_types=1);

namespace Drift\Widget\Picker;

use Drift\Geometry\EdgeInsets;
use Drift\Input\SemanticsRole;
use Drift\Layout\ScrollBarGeometry;
use Drift\Text\LocalTime;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\ButtonVariant;
use Drift\Widget\Center;
use Drift\Widget\Column;
use Drift\Widget\LazyColumn;
use Drift\Widget\Row;
use Drift\Widget\ScrollView;
use Drift\Widget\SizedBox;
use Drift\Widget\StatelessWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 时分秒列选择器（受控：值住应用的 State，点选只回调 `onChanged`）。
 *
 * `$value` 必填，它同时是"高亮哪格"和"打开滚到哪儿"的锚 —— 没锚就得猜起点，
 * 猜的起点和提交时读到的值会变成两份真相。`withSeconds()` 才出第三列（默认时 / 分）。
 *
 * ★ 三列各用一个 `LazyColumn`（144 格虚拟化，每帧只造可见的几行），不自己当渲染盒。
 * ★ Tab 序只留"当前值那格"（roving tabindex）：144 格全进 Tab 序是灾难，一格不留
 *   键盘又进不来；其余格子靠方向键。不解析输入（那是 `TextField` 的事）。
 *
 * @api
 */
final class TimeView extends StatelessWidget
{
    /** 每列**内容**宽：两位数字 + 两侧内边距（`Button::compact()`）+ 呼吸 */
    public const float COLUMN_WIDTH = 56.0;

    /** 每行高 —— 同时也是 `LazyColumn` 的 `itemExtent`（窗口计算的除数） */
    public const float ROW_HEIGHT = 34.0;

    /** 一屏看到几行：奇数不好看，6 行足够"上下都还能滚"的暗示 */
    public const int VISIBLE_ROWS = 6;

    /** 列与列之间的间隔 */
    public const float COLUMN_GAP = 4.0;

    /**
     * 视口右侧被滚动条占掉的宽。
     *
     * 条画在视口里（`thumbRect()` 按渲染盒宽定位），`padding()` 挪不动它 ⇒ 把条的宽度
     * 算进列盒，内容与条各占各的。用常量而非写死，条粗改了这里跟着走。
     */
    private const float BAR_GUTTER = ScrollBarGeometry::THICKNESS + 2.0 * ScrollBarGeometry::MARGIN;

    /** 列盒宽 = 内容 + 条留白（条落在内容右侧的空白里，两侧各留一份边距） */
    private const float COLUMN_EXTENT = self::COLUMN_WIDTH + self::BAR_GUTTER;

    /** 打开时在当前值上方留几行 —— 让人一眼看出"上面还有更早的" */
    private const int LEAD_ROWS = 2;

    private const int KIND_HOUR = 0;
    private const int KIND_MINUTE = 1;
    private const int KIND_SECOND = 2;

    private readonly LocalTime $value;

    private bool $seconds = false;

    private ?\Closure $onChanged = null;

    private function __construct(LocalTime $value)
    {
        // ★ 必须调：`$mods` 在基类构造器里初始化（同 `CalendarView`）
        parent::__construct();
        $this->value = $value;
    }

    public static function make(LocalTime $value): self
    {
        return new self($value);
    }

    /** 出第三列（秒）。默认只有时 / 分 */
    public function withSeconds(): static
    {
        $this->mutate();
        $this->seconds = true;

        return $this;
    }

    /**
     * 整块的宽（2 列或 3 列）—— 并排布局的调用方（`DateTimePicker`）要按它算面板宽。
     *
     * ★ 列盒宽里含滚动条留白（`COLUMN_EXTENT`），所以不能拿 `COLUMN_WIDTH × 列数`
     *   估：那样算出来的宽度会让面板刚好短一截，`RenderFlex` 直接报"放不下"。
     */
    public static function widthOf(bool $withSeconds): float
    {
        $columns = $withSeconds ? 3 : 2;

        return $columns * self::COLUMN_EXTENT + ($columns - 1) * self::COLUMN_GAP;
    }

    public function onChanged(\Closure $handler): static
    {
        $this->mutate();
        $this->onChanged = $handler;

        return $this;
    }

    // ── 读的口径（`StatelessWidget` 自己读字段，不需要 `@internal` 访问器）──

    public function valueOf(): LocalTime
    {
        return $this->value;
    }

    public function showsSeconds(): bool
    {
        return $this->seconds;
    }

    public function onChangedHandler(): ?\Closure
    {
        return $this->onChanged;
    }

    public function build(BuildContext $ctx): Widget
    {
        // 三列的语义名：表头与无障碍文案共用 —— 同一个 "05" 在时列和在分列是不同的东西
        $hour = $ctx->text('time.hour', '时');
        $minute = $ctx->text('time.minute', '分');
        $second = $ctx->text('time.second', '秒');

        $columns = [
            $this->column(self::KIND_HOUR, $hour),
            $this->column(self::KIND_MINUTE, $minute),
        ];

        if ($this->seconds) {
            $columns[] = $this->column(self::KIND_SECOND, $second);
        }

        $body = Column::make()->spacing(2.0)->children([
            $this->headerRow($hour, $minute, $second),
            Row::make()->spacing(self::COLUMN_GAP)->children($columns),
        ]);

        // ★ 横向响应式：TimeView 是定宽整体（时/分/秒列 + 滚动条留白），可用宽
        //   小于固有宽时**横向滚**而非溢出/裁字（成熟 GUI 的常规做法：Flutter 的
        //   time picker 等固定宽多列控件在窄容器里都让内容滚）。
        //
        // ★★ 外层 `SizedBox(widthOf())` **不可省**：横向 `ScrollView` 的宽 = 视口宽
        //   = 父给的上界 ⇒ 在 `Row` 里它会撑满剩余宽（实测 452），把 TimeView 从定宽
        //   212 变成"吃掉整行"，`DateTimePicker` 的面板随即溢出（756 > 452）。
        //   钉死到固有宽后：宽容器里取 212（不撑满），窄容器里被
        //   `Modifier::tighten()` 夹到父上界（208）⇒ 内层横滚 4px。两个需求同解。
        // ★ 必须是外层 `SizedBox`：`ScrollView` 不产渲染盒，`->width()` 挂不上去
        //   （lint `nonbox-decoration` 守这条）。
        return SizedBox::make(ScrollView::make($body, false))
            ->width(self::widthOf($this->seconds));
    }

    /** 表头：`时 分 秒` —— 三列纯数字没有表头分不清哪列是哪列 */
    private function headerRow(string $hour, string $minute, string $second): Widget
    {
        $cells = [
            $this->headerCell($hour),
            $this->headerCell($minute),
        ];

        if ($this->seconds) {
            $cells[] = $this->headerCell($second);
        }

        return Row::make()->spacing(self::COLUMN_GAP)->children($cells);
    }

    private function headerCell(string $label): Widget
    {
        // ★ 宽按**列盒**算（与数字列起点对齐），文字在**内容区**里居中（与数字对齐）
        return Center::make(Text::make($label)->caption())
            ->padding(EdgeInsets::only(0.0, 0.0, self::BAR_GUTTER, 0.0))
            ->width(self::COLUMN_EXTENT);
    }

    /**
     * 一列（`$kind` 决定这列是时 / 分 / 秒）。
     *
     * ★ 列内容与偏移都**按值**算好再交给 `LazyColumn`：`items()` 的 builder 会被
     *   留在渲染树上，捕获 `$this` 会让整个 Widget 跟着活到列表卸载之后
     *   （同 `TreeView` 的 `rowWidget()` 那条纪律）。
     */
    private function column(int $kind, string $title): Widget
    {
        $value = $this->value;
        $on = $this->onChanged;
        $max = match ($kind) {
            self::KIND_HOUR => 23,
            default => 59,
        };
        $current = $this->partOf($value, $kind);

        $cells = [];
        for ($i = 0; $i <= $max; $i++) {
            $cells[] = $i;
        }

        return SizedBox::make(
            LazyColumn::make(self::ROW_HEIGHT)
                ->items($cells, static function (int $n) use ($kind, $current, $value, $on, $title): Widget {
                    return self::cell($kind, $n, $current, $value, $on, $title);
                })
                ->keyOf(static fn(int $n): string => (string) $n)
                // ★ 打开就看得见当前值，上面还留两行 —— 从 0 开始要滚 9 格
                ->initialOffset(max(0, $current - self::LEAD_ROWS) * self::ROW_HEIGHT)
                // ★ 视口必须**自己声明**：外层 `SizedBox` 定的是布局尺寸，而窗口
                //   换算读的是 `BuildContext`（浮层里那根轴是无限大）⇒ 不声明就会把
                //   60 格全造出来。见 `LazyList::viewportExtent()`。
                ->viewportExtent(self::VISIBLE_ROWS * self::ROW_HEIGHT)
        )->width(self::COLUMN_EXTENT)->height(self::VISIBLE_ROWS * self::ROW_HEIGHT);
    }

    /** 这个格子点下去要改哪一段 —— 三列共用一套，只差 `$kind` */
    private static function cell(
        int $kind,
        int $n,
        int $current,
        LocalTime $value,
        ?\Closure $on,
        string $title,
    ): Widget {
        $cell = Button::make(\str_pad((string) $n, 2, '0', STR_PAD_LEFT))
            ->compact()
            ->width(TimeView::COLUMN_WIDTH)
            ->variant($n === $current ? ButtonVariant::Primary : ButtonVariant::Flat);

        // ★ **roving tabindex**（§57）：每列只有"当前值那一格"进 Tab 序。
        //   144 格全进是灾难（按 144 次 Tab 才出得去）；一格不进则整块时刻表
        //   对键盘是一块空白 —— 实测 `focusNext()` 直接落空，焦点压根进不来。
        if ($on === null || $n !== $current) {
            $cell->skipFocus();
        }

        // ★ 无障碍：同样的 "05"，在时列和在分列是完全不同的东西
        $cell->semantics(SemanticsRole::Button, $title . ' ' . $n);

        if ($on !== null) {
            $cell->onPressed(static function () use ($on, $kind, $n, $value): void {
                $on(match ($kind) {
                    TimeView::KIND_HOUR => new LocalTime($n, $value->minute, $value->second),
                    TimeView::KIND_MINUTE => new LocalTime($value->hour, $n, $value->second),
                    default => new LocalTime($value->hour, $value->minute, $n),
                });
            });
        }

        return $cell;
    }

    private function partOf(LocalTime $value, int $kind): int
    {
        return match ($kind) {
            self::KIND_HOUR => $value->hour,
            self::KIND_MINUTE => $value->minute,
            default => $value->second,
        };
    }
}
