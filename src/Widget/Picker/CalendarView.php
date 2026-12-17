<?php
declare(strict_types=1);

namespace Drift\Widget\Picker;

use Drift\Errors;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Input\KeyResult;
use Drift\Geometry\FlexAlign;
use Drift\Text\LocalDate;
use Drift\Text\YearMonth;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\ButtonVariant;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\Expanded;
use Drift\Widget\IconButton;
use Drift\Widget\IconName;
use Drift\Widget\Row;
use Drift\Widget\SizedBox;
use Drift\Widget\Spacer;
use Drift\Widget\State;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 月历（日 / 月 / 年三档视图）。
 *
 * 受控：月与选中日由应用经 `month()` / `selected()` 持有，视图只上报变更。
 * ★ 标题可点 ⇔ 有 `onMonthChange`：没回调时切到月视图点格子是死寂，比"不能切"更差。
 * ★ 键盘用 roving tabindex：Tab 序只留 `‹` / `›` / 标题 / 活动日，其余格子
 *   `skipFocus()` 但方向键够得着（几何导航读可聚焦表，不读 Tab 序）。
 *   **占站 ⇔ 真按得动**：没回调的格子连入口都不占。
 *
 * @api
 */
final class CalendarView extends StatefulWidget
{
    public const int COLUMNS = 7;

    /** 格子宽：15px 的日期字 + 两侧 `gap` 内边距（`Button::compact()`）+ 呼吸 */
    public const float CELL_WIDTH = 40.0;

    /** 最少 5 行 —— 4 行的月份（28 天且 1 号是周一）在视觉上太扁 */
    public const int MIN_ROWS = 5;

    private YearMonth $month;

    private ?LocalDate $selected = null;

    private ?\Closure $onSelected = null;

    private ?\Closure $onMonthChange = null;

    private function __construct(YearMonth $month)
    {
        // 必须调 `parent::__construct()`：`$mods` 在基类构造器里初始化，不调的话 `syncBox()` 访问它时报 "must not be accessed before initialization"。
        parent::__construct();
        $this->month = $month;
    }

    public static function make(YearMonth $month): self
    {
        return new self($month);
    }

    /** 当前显示哪个月（受控 —— 翻月由 `onMonthChange()` 上报） */
    public function month(YearMonth $month): static
    {
        $this->mutate();
        $this->month = $month;

        return $this;
    }

    /** 当前选中的日期（受控）；不给 ⇒ 一格都不高亮 */
    public function selected(?LocalDate $date): static
    {
        $this->mutate();
        $this->selected = $date;

        return $this;
    }

    public function onSelected(\Closure $handler): static
    {
        $this->mutate();
        $this->onSelected = $handler;

        return $this;
    }

    /**
     * 点了上/下月箭头、月格或年格。**只上报，不自持** —— 受控值住应用那边。
     * 三档视图共用这一条通道：翻页 / 选月 / 选年都是"我想看别的月份"。
     */
    public function onMonthChange(\Closure $handler): static
    {
        $this->mutate();
        $this->onMonthChange = $handler;

        return $this;
    }

    public function monthValue(): YearMonth
    {
        return $this->month;
    }

    // ── State 侧读的口径（`@internal`：只给同文件的 `CalendarViewState` 调）──

    /** @internal */
    public function selectedValue(): ?LocalDate
    {
        return $this->selected;
    }

    /** @internal */
    public function onSelectedHandler(): ?\Closure
    {
        return $this->onSelected;
    }

    /** @internal */
    public function onMonthChangeHandler(): ?\Closure
    {
        return $this->onMonthChange;
    }

    /** 本月要画几行（5 或 6）——也是"这个月有多少格"的唯一来源 */
    public function rowCount(): int
    {
        $count = $this->month->firstWeekday() + $this->month->daysInMonth();

        return max(self::MIN_ROWS, intdiv($count + self::COLUMNS - 1, self::COLUMNS));
    }

    public function createState(): State
    {
        return new CalendarViewState();
    }
}

/**
 * `CalendarView` 的纯 UI 态：**现在看的是哪一档视图**（日 / 月 / 年）。
 * 三档共用同一个 `View` 的受控值（`month` / `selected`），`mode` 只决定"这份受控值渲染成什么形状" —— 切模式不动值，切值也不动模式。
 */
final class CalendarViewState extends State
{
    private const int MODE_DAY = 0;
    private const int MODE_MONTH = 1;
    private const int MODE_YEAR = 2;

    /** 面板内边距 */
    private const float PAD = 8.0;

    /** 周起始固定周一（中文习惯） */
    private const array WEEKDAYS = ['一', '二', '三', '四', '五', '六', '日'];

    /** 月 / 年视图 4 列 × 3 行 = 12 格 —— 与"12 个月"天然对齐 */
    private const int PICK_COLUMNS = 4;

    /** 年视图一屏 12 年 */
    private const int YEAR_SPAN = 12;

    /** 当前年落在屏内第 6 位（`year - 5`）—— 附近的年总在屏上，不必先翻页 */
    private const int YEAR_LEAD = 5;

    private int $mode = self::MODE_DAY;

    public function build(BuildContext $ctx): Widget
    {
        $children = [$this->header($ctx)];

        foreach ($this->body($ctx) as $row) {
            $children[] = $row;
        }

        return Column::make()
            ->spacing(2.0)
            ->paddingAll(self::PAD)
            ->children($children)
            // 只给宽、不给高：高度由内容（行数）决定，SizedBox 高度小于子内容会触发 C6 Fatal，"5 行还是 6 行"本来就是内容说了算。
            ->boxSize(width: CalendarView::CELL_WIDTH * CalendarView::COLUMNS + self::PAD * 2.0)
            ->keyboard(function (KeyEvent $event, Element $self): KeyResult {
                return $this->pageKey($event);
            });
    }

    /**
     * `PageUp` / `PageDown` = 翻一页（日视图一月、月视图一年、年视图 12 年）。
     *
     * ★ 其余键必须 `Declined`：方向键在格间走是几何导航的活，
     *   在这里吃掉就等于"焦点出不了日历"。
     */
    private function pageKey(KeyEvent $event): KeyResult
    {
        $on = $this->view()->onMonthChangeHandler();

        if ($on === null) {
            return KeyResult::Declined;
        }

        $chord = $event->chord;

        if (!$chord->is(KeyChord::pageDown()) && !$chord->is(KeyChord::pageUp())) {
            return KeyResult::Declined;
        }

        $target = $this->shift($chord->is(KeyChord::pageDown()) ? 1 : -1);

        if ($target !== null) {
            $on($target);
        }

        // 到头了也吃掉：让位给外面滚页就变成"同样是 PageUp，有时换月有时滚页"。
        return KeyResult::Handled;
    }

    // ── 标题行 ─────────────────────────────────────────────────────────

    /** 标题行：`‹ 年 月 ›`（中间那段有回调时可点，用来切视图） */
    private function header(BuildContext $ctx): Widget
    {
        $on = $this->view()->onMonthChangeHandler();

        // 占 Tab 站 ⇔ 真按得动：按不动的按钮进 Tab 序只会让用户卡在死站上。
        // 越界（到头了）也算按不动。
        $prev = $on === null ? null : $this->shift(-1);
        $next = $on === null ? null : $this->shift(1);

        $left = IconButton::of(IconName::ArrowLeft, $this->stepLabel($ctx, -1))
            ->variant(ButtonVariant::Flat);
        $right = IconButton::of(IconName::ArrowRight, $this->stepLabel($ctx, 1))
            ->variant(ButtonVariant::Flat);

        if ($prev === null) {
            $left->skipFocus();
        } else {
            $left->onPressed(static function () use ($on, $prev): void {
                $on($prev);
            });
        }

        if ($next === null) {
            $right->skipFocus();
        } else {
            $right->onPressed(static function () use ($on, $next): void {
                $on($next);
            });
        }

        return Row::make()->cross(FlexAlign::Center)->children([
            $left,
            Expanded::make($this->title($ctx)),
            $right,
        ]);
    }

    /**
     * 标题：可点时是 `Flat` 按钮（`Expanded` 撑满 ⇒ 点整行都能切；无回调分支靠两侧 `Spacer` 等分剩余宽）。
     */
    private function title(BuildContext $ctx): Widget
    {
        $text = $this->titleText($ctx);

        if ($this->view()->onMonthChangeHandler() === null) {
            return Row::make()->children([
                Spacer::make(),
                Text::make($text)->bold(),
                Spacer::make(),
            ]);
        }

        // 不 `skipFocus()`：它是键盘进月/年视图的唯一入口。
        return Button::make($text)
            ->variant(ButtonVariant::Flat)
            ->compact()
            ->onPressed(function (): void {
                $this->cycleMode();
            });
    }

    private function titleText(BuildContext $ctx): string
    {
        $m = $this->view()->monthValue();

        if ($this->mode === self::MODE_MONTH) {
            return $ctx->text('calendar.title.year', ':year 年', ['year' => $m->year]);
        }

        if ($this->mode === self::MODE_YEAR) {
            $start = $this->yearStart();

            return $ctx->text('calendar.title.span', ':from - :to', [
                'from' => $start,
                'to' => $start + self::YEAR_SPAN - 1,
            ]);
        }

        // ★ `:month` 给的是**已本地化的月名**（`calendar.month.N`），不是数字 ——
        //   英文标题是 `October 2026`，语序与中文相反，所以只能整句交给译文。
        return $ctx->text('calendar.title.day', ':year 年 :month', [
            'year' => $m->year,
            'month' => $this->monthLabel($ctx, $m->month),
        ]);
    }

    /**
     * 箭头的无障碍文案 —— 同一次点击在不同视图下搬的是不同的东西。
     *
     * ★ 不拼"上" + "个月"：那是中文语序，英文是 `Previous month`、法语是
     *   `Mois précédent`。每种组合一条完整 key，别让译者去猜拼接规则。
     * ★ 键写在 `text()` 的实参位置，不先塞进变量：`tools/i18n.php` 按这个形状
     *   对账键集合，绕一层就查不到（漏翻变成只在某个视图里露中文）。
     */
    private function stepLabel(BuildContext $ctx, int $dir): string
    {
        return match ($this->mode) {
            self::MODE_MONTH => $dir < 0
                ? $ctx->text('calendar.step.prevYear', '上一年')
                : $ctx->text('calendar.step.nextYear', '下一年'),
            self::MODE_YEAR => $dir < 0
                ? $ctx->text('calendar.step.prevPage', '上一页')
                : $ctx->text('calendar.step.nextPage', '下一页'),
            default => $dir < 0
                ? $ctx->text('calendar.step.prevMonth', '上个月')
                : $ctx->text('calendar.step.nextMonth', '下个月'),
        };
    }

    // ── 三档视图的主体 ─────────────────────────────────────────────────

    /** @return list<Widget> */
    private function body(BuildContext $ctx): array
    {
        return match ($this->mode) {
            self::MODE_MONTH => $this->monthBody($ctx),
            self::MODE_YEAR => $this->yearBody(),
            default => $this->dayBody($ctx),
        };
    }

    /** @return list<Widget> */
    private function dayBody(BuildContext $ctx): array
    {
        $rows = [$this->weekdayRow($ctx)];

        foreach ($this->weekRows() as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return list<Widget> */
    private function monthBody(BuildContext $ctx): array
    {
        $current = $this->view()->monthValue()->month;
        $cells = [];

        for ($m = 1; $m <= 12; $m++) {
            $cells[] = $this->pickCell($this->monthLabel($ctx, $m), $m === $current, $m);
        }

        return $this->pickRows($cells);
    }

    /** 月格文案：`calendar.month.<1-12>`，缺了回退 `n 月`。 */
    private function monthLabel(BuildContext $ctx, int $month): string
    {
        return $ctx->text('calendar.month.' . $month, $month . ' 月');
    }

    /** @return list<Widget> */
    private function yearBody(): array
    {
        $start = $this->yearStart();
        $current = $this->view()->monthValue()->year;
        $cells = [];

        for ($y = $start; $y < $start + self::YEAR_SPAN; $y++) {
            $cells[] = $this->pickCell((string) $y, $y === $current, $y);
        }

        return $this->pickRows($cells);
    }

    /** 12 格切 4 列 × 3 行 */
    private function pickRows(array $cells): array
    {
        $rows = [];
        $count = \count($cells);

        for ($i = 0; $i < $count; $i += self::PICK_COLUMNS) {
            $row = [];
            for ($c = 0; $c < self::PICK_COLUMNS; $c++) {
                $row[] = $cells[$i + $c];
            }
            $rows[] = Row::make()->children($row);
        }

        return $rows;
    }

    /**
     * 月 / 年视图的一个格子（`$value` 是月号或年份）。
     *
     * ★ roving tabindex：只有"当前值那一格"进 Tab 序。12 格全进是灾难，
     *   一格不进则键盘用户进不来；按不动的格子连入口都不该占。
     */
    private function pickCell(string $label, bool $active, int $value): Widget
    {
        $on = $this->view()->onMonthChangeHandler();

        $cell = Button::make($label)
            ->compact()
            ->variant($active ? ButtonVariant::Primary : ButtonVariant::Flat);

        if ($on !== null) {
            $cell->onPressed(function () use ($value): void {
                $this->pick($value);
            });
        }

        // ★ 同日期格：只挑 Tab 站，不改能不能按。
        if ($on === null || !$active) {
            $cell->skipFocus();
        }

        return Expanded::make($cell);
    }

    /**
     * 选中一格之后：上报 + **下沉一级**（年 ⇒ 月 ⇒ 日）。下沉是纯 UI 态，不用等应用同意，视图照样退回。
     */
    private function pick(int $value): void
    {
        $on = $this->view()->onMonthChangeHandler();
        if ($on === null) {
            return;
        }

        $m = $this->view()->monthValue();

        if ($this->mode === self::MODE_MONTH) {
            $on(YearMonth::make($m->year, $value));
            $this->swapMode(self::MODE_DAY);

            return;
        }

        $on(YearMonth::make($value, $m->month));
        $this->swapMode(self::MODE_MONTH);
    }

    private function cycleMode(): void
    {
        $this->swapMode(match ($this->mode) {
            self::MODE_DAY => self::MODE_MONTH,
            self::MODE_MONTH => self::MODE_YEAR,
            default => self::MODE_DAY,
        });
    }

    private function swapMode(int $mode): void
    {
        $this->setState(function () use ($mode): void {
            $this->mode = $mode;
        });
    }

    // ── 翻页 ───────────────────────────────────────────────────────────

    /** 年视图的屏起点（`year - 5`，钳在 1..9988 之间） */
    private function yearStart(): int
    {
        $year = $this->view()->monthValue()->year;

        return max(1, min($year - self::YEAR_LEAD, 10000 - self::YEAR_SPAN));
    }

    /**
     * 翻一页的目标月（保留月号）。**越界返回 `null`** —— 到头了不是错误。
     */
    private function shift(int $dir): ?YearMonth
    {
        $m = $this->view()->monthValue();

        $months = match ($this->mode) {
            self::MODE_MONTH => $dir * 12,
            self::MODE_YEAR => $dir * 12 * self::YEAR_SPAN,
            default => $dir,
        };

        return $m->tryPlusMonths($months);
    }

    // ── 日视图的网格 ───────────────────────────────────────────────────

    private function weekdayRow(BuildContext $ctx): Widget
    {
        $cells = [];

        foreach (self::WEEKDAYS as $index => $fallback) {
            // 键是 1..7 = 周一..周日（ISO 8601 序，不是 JS 的周日=0）
            $label = $ctx->text('calendar.weekday.' . ($index + 1), $fallback);

            $cells[] = Expanded::make(Row::make()->children([
                Spacer::make(),
                Text::make($label)->caption(),
                Spacer::make(),
            ]));
        }

        return Row::make()->children($cells);
    }

    /** @return list<Widget> */
    private function weekRows(): array
    {
        $month = $this->view()->monthValue();
        $lead = $month->firstWeekday();
        $days = $month->daysInMonth();
        $rows = $this->view()->rowCount();

        $cells = [];
        for ($i = 0; $i < $rows * CalendarView::COLUMNS; $i++) {
            $day = $i - $lead + 1;

            $cells[] = ($day < 1 || $day > $days)
                ? Expanded::make(SizedBox::make())
                : $this->dayCell(LocalDate::make($month->year, $month->month, $day));
        }

        $out = [];
        for ($r = 0; $r < $rows; $r++) {
            $row = [];
            for ($c = 0; $c < CalendarView::COLUMNS; $c++) {
                $row[] = $cells[$r * CalendarView::COLUMNS + $c];
            }
            $out[] = Row::make()->children($row);
        }

        return $out;
    }

    /**
     * 一个日期格。
     *
     * ★ roving tabindex：31 格不挤 Tab 序，但必须留一个入口（活动日 =
     *   选中日或 1 号），否则整张日历对键盘是"按 Tab 直接跳过"的空白。
     * ★ 其余格子 Tab 不到但方向键够得着：`focusDirectional()` 读可聚焦表，
     *   `skipFocus()` 只动 Tab 序。
     */
    private function dayCell(LocalDate $date): Widget
    {
        $view = $this->view();
        $selected = $view->selectedValue();
        $isSelected = $selected !== null && $selected->equals($date);

        $cell = Button::make((string) $date->day)
            ->compact()
            ->variant($isSelected ? ButtonVariant::Primary : ButtonVariant::Flat);

        $on = $view->onSelectedHandler();
        if ($on !== null) {
            $cell->onPressed(static function () use ($on, $date): void {
                $on($date);
            });
        }

        // 只挑 Tab 站，不动 onPressed：Tab 序是"怎么进来"，不是"能不能按"。
        if ($on === null || $date->day !== $this->activeDay()) {
            $cell->skipFocus();
        }

        return Expanded::make($cell);
    }

    /**
     * 活动日 —— 键盘进日历的落脚点。选中日在本月就用它，否则 1 号。
     * 不猜"今天"：视图受控，值只来自应用，塞时间依赖会让判据每天不同。
     */
    private function activeDay(): int
    {
        $m = $this->view()->monthValue();
        $sel = $this->view()->selectedValue();

        if ($sel !== null && $sel->year === $m->year && $sel->month === $m->month) {
            return $sel->day;
        }

        return 1;
    }

    private function view(): CalendarView
    {
        $widget = $this->widget();
        if (!$widget instanceof CalendarView) {
            // 框架不变量：StatefulElement 按 get_class 配对，配错不可能发生
            Errors::report('CalendarViewState 只能配 CalendarView（框架内部不变量被破坏）');
        }

        return $widget;
    }
}
