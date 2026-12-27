<?php
declare(strict_types=1);

namespace App\Showcase\Pages;
use Drift\Widget\Page;
use Drift\Routing\NavItem;
use Drift\Widget\IconName;
use App\Showcase\Pages\Base\ShowcasePage;
use App\Showcase\Models\UserDirectory;
use App\Showcase\Models\UserStatusText;
use Drift\Core\Computed;
use Drift\Geometry\EdgeInsets;
use Drift\State\Cell;
use Drift\Text\TextAlign;
use Drift\Input\KeyChord;
use Drift\Platform\Clipboard;
use Drift\Widget\Bind;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\Card;
use Drift\Widget\Column;
use Drift\Widget\Environment;
use Drift\Widget\Expanded;
use Drift\Widget\Menu\ContextMenu;
use Drift\Widget\Menu\MenuItem;
use Drift\Widget\Row;
use Drift\Widget\Table\Table;
use Drift\Widget\Table\TableColumn;
use Drift\Widget\Table\TableColumnWidth;
use Drift\Widget\Table\TableSelection;
use Drift\Widget\Table\TableSort;
use Drift\Widget\Table\TableSortDirection;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 表格（Table）—— P2 阶段 1 + 2 + 3 的**真实消费者**。
 *
 * ★ 它存在的理由同 `BigListPage`：让"表头固定 + 行虚拟化"在**生产形态**下被走通
 *   一次。10000 行 × 5 列只造视口覆盖的六行；换成 `Each` 全量，同数据单帧数秒。
 *
 * ★ 这一页同时演示**两条取值路径**：
 *   · `field()`：关联数组行按字段名取（ID / 姓名 / 邮箱 / 城市）；
 *   · `cell()`：派生值（状态由 id 算出来，不是行里的字段）。
 *   ★ 两者**不能同时**写在同一列上（挂载期 Fatal）—— 这是 `TableColumn` 的契约。
 *
 * ★ 列宽三层在这页都出现了：`fixed`（ID / 城市 / 状态）、`flex(2)` / `flex(3)`
 *   （姓名 / 邮箱按权重分剩余）、`minWidth`（姓名再挤也不小于 120）。
 *   对齐三种都有：`Start`（默认）/ `End`（数字右对齐）/ `Center`。
 *
 * ★ **选择与排序都是受控的**：选中集与排序状态住本页，`Table` 只回调
 *   "点完之后应该是什么"。所以"已选 N 项 / 清空 / 清除排序"都能工作 —— 如果它们
 *   住在控件的 `State` 里，应用**永远读不到**（`State` 外部无引用通道，本仓也没有
 *   `GlobalKey`）。
 *
 * ★ **选中集走的是通道形态，不是值形态**（本页是 `Table::selectionFrom()` 的
 *   真实消费者）：格子归页面，读点归 `TableState` ⇒ 点一行只重建表格子树，
 *   整页 `build()` 不跑。写回仍是本页的事（`onSelectionChange` 里写同一个格子）。
 *   "已选 N 项"那一行用 `Bind` 自己开读点 —— 否则它只能等下一次整页重建才刷新。
 *   排序不同：排序变了要换数据（`Computed` 重算），页面本来就得重建，所以
 *   `sort` 走值形态。
 *
 * ★ **排序规则住在 `UserDirectory`，不住页面**（见该类注释）：`Table` 不知道
 *   `$row` 里 `name` 是中文还是日期，比较规则只有应用知道；连"状态"这个
 *   **派生列**都能排，因为闭包与 `sortable()` 互不约束。这些是纯逻辑，
 *   挂树之后就只剩反射能测。
 *
 * ★ **诚实边界**（页面底部也写了一句）：无 Ctrl+方向键扩选、无拖动框选 ——
 *   都是阶段 7 后半及其前置。单元格编辑已在（阶段 7a 键盘 / 7b 指针：单击落格、
 *   双击进编辑、插入符落在指针处）。横向滚轮已在（阶段 5b：触控板横滑 / Shift+竖轮）。
 *   表头的键盘排序已在（首行 ↑ 进表头 / Enter 三态；Shift 多键追加次键）。
 *   排序后光标**留在原位置**（`focusedRow` 是下标，"眼睛在哪"不跟数据身份）。
 */
final class TablePage extends ShowcasePage
{
    public static function route(): NavItem
    {
        return new NavItem(
            'table',
            '表格 Table',
            IconName::Grid,
            self::class,
            static fn(): Widget|Page => new self(),
        );
    }

    private const ROWS = 10000;

    /** 唯一可编辑列。列定义 / 剪切 / 粘贴三处共用，改名不再靠搜字面量 */
    private const COL_NAME = 'name';

    /** 行高 / 表头高（逻辑像素）—— 定高是虚拟化的窗口计算前提 */
    private const ROW_HEIGHT = 40.0;
    private const HEADER_HEIGHT = 40.0;

    /**
     * 选中集 —— **通道形态**：`Table` 在它自己的 `build()` 里读，所以点行只重建
     * 表格子树。值形态（`selection(值)`）要求每次点击都用 `setState` 重建整页。
     */
    private Cell $selection;

    /** 当前排序（受控）。值形态递给 `Table`：排序变了要换数据，页面重建不可避免 */
    private Cell $sort;

    /**
     * 数据版本 —— `onCellEdit` 改完行内容后 +1，让派生行重算。
     *
     * ★ 为什么不用"数据身份"当依赖：`UserDirectory` 是普通对象，不是通道；
     *   `Computed` 只认通道的版本。改完数据发一次信号，比"每次 build 都重新排序"
     *   便宜得多 —— 一万行的归并排序不该跟着滚动发生。
     */
    private Cell $dataVersion;

    /**
     * 数据 + 排序规则（**不挂树的纯逻辑**）。
     *
     * ★ 原先这些规则住在本页，于是"主键相等才轮到次键"只能用反射进页面私有方法
     *   来验。搬到 {@see UserDirectory} 之后测试直接 `new`，页面只管组装。
     * ★ 只造一次：以前 `rows()` 是在 `build()` 里调的，等于每次 build 都重新
     *   格式化 10000 行字符串（滚动一格、悬停换行都算一次 build）——虚拟化省下
     *   的正是这笔钱，不能在数据侧又花回去。
     */
    private UserDirectory $directory;

    /** 当前显示的行（排序后的派生值，`Computed` 缓存到下一次排序 / 改数据） */
    private Computed $rows;

    /**
     * 用户拖出来的列宽（**受控**第 ④ 层：列 key ⇒ 逻辑像素）。
     *
     * ★ 本页只做"拖动中实时更新"，没有存盘 —— 真实应用该在这里 `json_encode`
     *   落盘、下次开窗 `columnWidths()` 传回来。这正是它必须受控的理由：
     *   住在控件里就没有地方能存。
     */
    private array $widthOverrides = [];

    /**
     * 剪贴板门面（可选）—— 注入时把 C/X/V 三键接到剪贴板；不注入（golden / 无头）时
     * 表格一个剪贴板钩子都不声明，键交回应用，行为与接线前逐像素一致。
     */
    private readonly ?Environment $clipboard;

    public function __construct(?Environment $clipboard = null)
    {
        $this->clipboard = $clipboard;
    }

    public function initState(): void
    {
        $this->selection = Cell::of(TableSelection::none())->named('table.selection');
        $sort = Cell::of(TableSort::none())->named('table.sort');
        $version = Cell::of(0)->named('table.dataVersion');
        $this->sort = $sort;
        $this->dataVersion = $version;
        $this->directory = UserDirectory::seed(self::ROWS);

        // 只钉两个格子，不把整页钉进依赖图：sort 变或数据变才重排。
        $this->rows = Computed::of(function () use ($sort, $version): array {
            $version->get();
            $current = $sort->get();

            return $this->directory->sortedBy($current instanceof TableSort ? $current : TableSort::none());
        });
    }

    public function build(BuildContext $ctx): Widget
    {
        return Card::make(
            Column::make()->spacing(12.0)->padding(EdgeInsets::all(20.0))->children([
                Text::make('表格（Table）')->title(),
                Text::make(
                    '10000 行 × 5 列 —— 表头固定不滚，行虚拟化（只造视口覆盖的那几行）。'
                    . '列宽三层：fixed / flex / min-max 夹；奇数行斑马。'
                    . '选择受控：点行选中、Ctrl 加选、Shift 连选。'
                    . '排序受控：点表头三态循环（升 → 降 → 取消），Shift+点追加次键，重排由本页做。'
                    . '列宽可拖：拖表头右缘（光标变左右箭头），重置按钮回到声明值。'
                    . '横向可滚：把列拖宽到超出表格宽 ⇒ 底部出现横条，拖它看右边（与竖条同时在右下角交叠，角上归竖条）；'
                    . '不抓条也行 —— 触控板横滑，或按住 Shift 滚竖轮。'
                    . '键盘：Tab 进来出现光标框，方向键移格、Home/End 到首末行（移出视口会自动滚过去）；'
                    . '在首行再按 ↑ 光标进表头（只停在**可排**的列上），Enter 或空格三态排序、'
                    . 'Shift+Enter 追加次键、←→ 换列、Home/End 到首末可排列、↓ 回行区同列。'
                    . '指针：单击落在哪一格光标框就跳到哪一格；**双击**「姓名」列直接进编辑，'
                    . '插入符落在你点的那个字之间。'
                    . '单元格编辑：也可以让光标停在「姓名」列按 Enter 或 F2 进入，直接打字；'
                    . 'Enter 提交并下移、Esc 取消、点到别的行/失焦/滚动都会提交。'
                    . '边界：无 Ctrl+方向键扩选、无拖动框选。'
                )->caption(),

                $this->selectionBar(),
                $this->sortBar(),

                // ★ 必须放进**有界高度**：`Table` 自己就是滚动容器（同 `LazyColumn`），
                //   塞进无界主轴会按内容高铺开 ⇒ 虚拟化失效（窗口变成全部行）。
                Expanded::make($this->table()),
            ])
        )->paddingAll(0.0);
    }

    /**
     * 表格本体 —— 从 `build()` 抽出，只为在链式末尾条件挂剪贴板三钩子。
     *
     * ★ C/X 由控件键表算 TSV、应用写剪贴板；V 反过来由桥读剪贴板、控件交回矩形。
     *   无头 / golden 不注入门面 ⇒ 三个钩子都不声明 ⇒ 键照旧交回应用。
     * ★ 控件不碰数据：X 清格 / V 写回都落在本页的 `UserDirectory`，一次信号重算。
     */
    private function table(): Table
    {
        $table = Table::make(self::columns(), $this->rowsNow())
            ->keyField('id')
            ->rowHeight(self::ROW_HEIGHT)
            ->headerHeight(self::HEADER_HEIGHT)
            ->selectionFrom($this->selection)
            ->onSelectionChange(function (TableSelection $next): void {
                $this->selection->set($next);
            })
            ->columnWidths($this->widthOverrides)
            ->contextMenu(ContextMenu::make()->items([
                MenuItem::make('刷新数据')->chord(KeyChord::ctrl('R'))->command('showcase.refresh')
                    ->semanticsMeta(acceleratorKey: 'Ctrl+R'),
                MenuItem::separator(),
                MenuItem::make('清空选择')->onPressed($this->selection->setTo(TableSelection::none())),
            ]))
            ->onColumnResize(fn(string $key, float $width, bool $done) => $this->setState(
                function () use ($key, $width): void {
                    $this->widthOverrides[$key] = $width;
                }
            ))
            ->sort($this->sortNow())
            ->onSortChange(function (TableSort $next, int $columnIndex): void {
                $this->sort->set($next);
            })
            ->onCellEdit(fn(int $rowKey, string $column, string $value) => $this->editCell(
                $rowKey,
                $column,
                $value,
            ));

        if ($this->clipboard !== null) {
            $clipboard = $this->clipboard;
            $table->onCopy(static function (string $tsv) use ($clipboard): void {
                $clipboard->setClipboard([
                    Clipboard::TEXT => $tsv,
                    Clipboard::HTML => Table::tsvToHtml($tsv),
                ]);
            });
            $table->onCut(function (string $tsv, array $cells) use ($clipboard): void {
                $clipboard->setClipboard([
                    Clipboard::TEXT => $tsv,
                    Clipboard::HTML => Table::tsvToHtml($tsv),
                ]);

                $changed = false;
                foreach ($cells as $rowKey => $colKeys) {
                    if (!\is_int($rowKey) || !\in_array(self::COL_NAME, $colKeys, true)) {
                        continue; // 只有 name 可编辑；ID 一清就丢了行身份
                    }
                    $changed = $this->directory->update($rowKey, self::COL_NAME, '') || $changed;
                }
                if ($changed) {
                    $this->bumpDataVersion();
                }
            });
            $table->onPaste(function (array $block, string|int $rowKey, ?string $colKey): void {
                // 块左上角落在**光标列**，按列序偏移映射：只有落到 name 的那一格才写。
                // 越界 / 少列是应用侧知识，控件原样交出来，这里不补也不裁。
                if (\is_int($rowKey)) {
                    $this->pasteName($block, $rowKey, $colKey);
                }
            });
        }

        return $table;
    }

    /** 写回一行并让派生行重算（`onCellEdit` 的落点，事件期、不在 build 里） */
    private function editCell(int $rowKey, string $column, string $value): void
    {
        if (!$this->directory->update($rowKey, $column, $value)) {
            return; // 没这一行 ⇒ 数据没变，别白推一版
        }

        $this->bumpDataVersion();
    }

    /**
     * 粘贴块按列序偏移落到 `name`（唯一可编辑列）。
     *
     * ★ 块的第 j 列落在光标列右侧第 j 列 ⇒ 落到 name 的是 `nameIndex - startIndex`。
     *   光标在 name 右侧（email / city / status）时块整段在不写列 ⇒ 一个字节都不写。
     * ★ 行号直接 `+ $i`：本页 10000 行按 id 连续编号，行身份就是 `id`。
     *
     * @param list<list<string>> $block
     */
    private function pasteName(array $block, int $rowKey, ?string $colKey): void
    {
        $order = [];
        foreach (self::columns() as $i => $column) {
            $order[$column->keyName()] = $i;
        }

        $start = $colKey === null ? null : ($order[$colKey] ?? null);
        $target = $order[self::COL_NAME] ?? null;
        if ($start === null || $target === null || $target < $start) {
            return;
        }

        $offset = $target - $start;
        $changed = false;
        foreach ($block as $i => $cells) {
            if (!isset($cells[$offset])) {
                continue; // 块窄于落点 ⇒ 这一行没有该列
            }
            $changed = $this->directory->update($rowKey + $i, self::COL_NAME, (string) $cells[$offset]) || $changed;
        }

        if ($changed) {
            $this->bumpDataVersion();
        }
    }

    /** 一次变更发一次信号：粘贴/剪切可能一次写多格，别按格重排一万行 */
    private function bumpDataVersion(): void
    {
        $this->dataVersion->update(static fn(int $n): int => $n + 1);
    }

    /**
     * "已选 N 项" + 清空。
     *
     * ★ 包一层 `Bind`：这一行是本页唯一跟着选中变的地方，让读点落在它自己身上
     *   （不包 ⇒ 页面订阅 `$selection`，点一次行整页重建，通道形态白做）。
     */
    private function selectionBar(): Widget
    {
        return Bind::make(fn (BuildContext $ctx): Widget => $this->selectionReadout());
    }

    /**
     * 当前选中集（类型收窄 + 本页**唯一**的 `get()` 读点）。
     *
     * ★ `Cell::get()` 返回 `mixed`：AOT 下 `mixed->count()` 走 `php::Var` 的慢路径，
     *   漏写方法还会在真机上静默崩。收窄一次，后面全是静态类型。
     * ★ **只在 `Bind` 的 builder 里调用** —— 在页面 `build()` 里调就等于页面订阅，
     *   点一次行整页重建，通道形态白做。
     */
    private function selectionNow(): TableSelection
    {
        $selection = $this->selection->get();

        return $selection instanceof TableSelection ? $selection : TableSelection::none();
    }

    /** 派生行（`Computed::get()` 也是 `mixed`，同样要收窄一次） */
    private function rowsNow(): array
    {
        $rows = $this->rows->get();

        return \is_array($rows) ? $rows : [];
    }

    /** 当前排序（同上：类型收窄；页面级读订阅整页，这是预期的 —— 排序要换数据） */
    private function sortNow(): TableSort
    {
        $sort = $this->sort->get();

        return $sort instanceof TableSort ? $sort : TableSort::none();
    }

    private function selectionReadout(): Widget
    {
        $count = $this->selectionNow()->count();

        return Row::make()->spacing(12.0)->children([
            Expanded::make(Text::make($count === 0 ? '未选中任何行' : '已选 ' . $count . ' 项（首尾可见）')->caption()),
            Expanded::make(Text::make($count === 0 ? '' : $this->readoutOfSelection())->caption()),
            Button::make('清空选择')->onPressed($this->selection->setTo(TableSelection::none())),
        ]);
    }

    /** 当前排序 + 清除（受控排序才可能做出这个按钮） */
    private function sortBar(): Widget
    {
        $keys = $this->sortNow()->keys();

        if ($keys === []) {
            $label = '未排序（原始顺序）—— 点表头开始排序';
        } else {
            $parts = [];
            foreach ($keys as [$key, $dir]) {
                $parts[] = self::columnTitleOf($key) . ' ' . ($dir === TableSortDirection::Ascending ? '↑' : '↓');
            }

            // 箭头只说"这一列在排序"，优先级得靠这里的先后读出来（ag-Grid 显示序号，
            // 本页用文字链，不改控件的通用表头外观）。
            $label = '排序：' . \implode(' → ', $parts)
                . '（再点切方向、第三次取消；Shift+点表头或 Shift+Enter 追加次键）';
        }

        return Row::make()->spacing(12.0)->children([
            Expanded::make(Text::make($label)->caption()),
            // 排序是格子变、行是 `Computed` 跟着重算 —— 不用在这里重排、也不用复位派生值。
            Button::make('清除排序')->onPressed($this->sort->setTo(TableSort::none())),
            Button::make('重置列宽')->onPressed(fn() => $this->setState(
                function (): void {
                    $this->widthOverrides = [];
                }
            )),
        ]);
    }

    /** 列 key ⇒ 表头标题（按 key 找，插列不漂） */
    private static function columnTitleOf(string $key): string
    {
        foreach (self::columns() as $column) {
            if ($column->keyName() === $key) {
                return $column->titleText();
            }
        }

        return $key;
    }

    /** 只印前 3 个 key —— 选中一万行时不该把文本撑爆。**只在 `Bind` 内调用** */
    private function readoutOfSelection(): string
    {
        $keys = $this->selectionNow()->keys();
        $head = \array_slice($keys, 0, 3);
        $more = \count($keys) > 3 ? ' …' : '';
        $labels = [];
        foreach ($head as $key) {
            $labels[] = (string) $key;
        }

        return 'key = ' . \implode(', ', $labels) . $more;
    }

    /** @return list<TableColumn> */
    private static function columns(): array
    {
        return [
            TableColumn::make('id', 'ID')
                ->field('id')
                ->width(TableColumnWidth::fixed(72.0))
                ->minWidth(48.0)
                ->align(TextAlign::End)
                ->sortable()
                ->resizable(),

            TableColumn::make(self::COL_NAME, '姓名')
                ->field(self::COL_NAME)
                ->width(TableColumnWidth::flex(2.0))
                ->minWidth(120.0)
                ->sortable()
                ->resizable()
                // ★ 唯一可编辑的列（阶段 7a）：`field()` 列才有"起始文本 + 提交字段"
                ->editable(),

            TableColumn::make('email', '邮箱')
                ->field('email')
                ->width(TableColumnWidth::flex(3.0))
                ->minWidth(160.0)
                ->sortable()
                ->resizable(),

            TableColumn::make('city', '城市')
                ->field('city')
                ->width(TableColumnWidth::fixed(96.0))
                ->minWidth(64.0)
                ->align(TextAlign::Center)
                ->sortable()
                ->resizable(),

            // ★ 派生值走 `cell()`：状态不是行里的字段，而是由 id 算出来的。
            //   ★★ 它**照样能排** —— `sortable()` 与 `cell()` 互不约束；判据与排序
            //   共用 `UserDirectory::isDisabled()`，两处各写一遍迟早漂移。
            TableColumn::make('status', '状态')
                // 具名方法而不是内联闭包：可单测、IDE 能跳到判据出处。
                // first-class callable（`::of(...)`）仍然交给 `cell(callable)`，不改 API。
                ->cell(UserStatusText::of(...))
                ->width(TableColumnWidth::fixed(88.0))
                ->minWidth(64.0)
                ->align(TextAlign::Center)
                ->sortable()
                ->resizable(),
        ];
    }
}
