<?php
declare(strict_types=1);

namespace App\Showcase\Pages;
use Drift\Widget\Page;
use Drift\Routing\NavItem;
use Drift\Widget\IconName;
use App\Showcase\Pages\Base\ShowcasePage;


use Drift\Geometry\Alignment;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsets;
use Drift\Rendering\BoxShadow;
use Drift\Rendering\Color;
use Drift\Widget\BuildContext;
use Drift\State\Cell;
use Drift\Widget\Bind;
use Drift\Widget\Button;
use Drift\Widget\ButtonVariant;
use Drift\Widget\Card;
use Drift\Widget\Center;
use Drift\Widget\Column;
use Drift\Widget\Dock;
use Drift\Geometry\FlexAlign;
use Drift\Geometry\MainAlign;
use Drift\Layout\StackFit;
use Drift\Widget\Icon;
use Drift\Widget\LayoutBuilder;
use Drift\Widget\Padding;
use Drift\Widget\Row;
use Drift\Widget\ScrollView;
use Drift\Widget\SizedBox;
use Drift\Widget\Spacer;
use Drift\Widget\SplitView;
use Drift\Widget\Stack;
use Drift\Widget\Text;
use Drift\Widget\Widget;
use Drift\Widget\Wrap;

/**
 * 布局 Layout—— 两种定位原语 + flex 排布。
 *
 * 演示面（全部能力）：
 *   · `Dock` 五槽（顶/底横跨、左右占中段、center 余下）
 *   · `Column/Row` 的 `spacing` / `cross` 交叉轴对齐
 *   · `Expanded` 占剩余（flex 分母已修）
 *   · `Center` 居中、`Spacer` 吃掉剩余、`Padding` 内边距
 *   · 盒样式修饰符（所有 Widget 通用的 `->background()` / `->border()` / `->radius()`）
 *
 * ★ **每个 demo 一个 `Card`**：页面背景是浅灰、内容块是白卡片 ——
 *   "分组"是质感的第一来源。此前所有内容直接铺在纯白页面上，块与块之间只有
 *   间距没有边界，观感就是用户说的"生硬、没有质感"。
 *
 * 对照 LayUI：文档页没有专门的"布局"页（布局由 CSS 网格承担）；本页演示的是
 * Drift 用**声明式控件**表达同一件事的形态。
 */
final class LayoutPage extends ShowcasePage
{
    public static function route(): NavItem
    {
        return new NavItem(
            'layout',
            '布局 Layout',
            IconName::Grid,
            self::class,
            static fn(): Widget|Page => new self(),
        );
    }

    /** 分栏比例（`Cell`：拖动每帧写它，只重建 `SplitView` 那一块） */
    private ?Cell $splitFraction = null;

    public function build(BuildContext $ctx): Widget
    {
        $split = $this->splitFraction();

        return ScrollView::make(
            // ★ `cross(Stretch)`：卡片是**块级**的（LayUI 的 `.layui-card` 就是
            //   撑满容器宽），不拉伸的话每张卡只有内容那么宽，右边一大片空白 ——
            //   那是"列表"不是"页面"。
            Column::make()->cross(FlexAlign::Stretch)->spacing(12.0)->padding(EdgeInsets::all(16.0))->children([
                Text::make('布局 Layout')->title(),
                Text::make('两种定位原语（CenterBox / Dock 的语义）+ flex 排布。以下每块都是可运行的声明。')->caption(),

                // ── flex 排布 + 交叉轴对齐（窄屏自动换行）──
                $this->demo('flex 排布 + 三种交叉轴对齐（窄屏自动换行）', Column::make()->spacing(10.0)->children([
                    Wrap::make()->runSpacing(8.0)->spacing(8.0)->children([
                        Button::make('cross:Start')->variant(ButtonVariant::Default),
                        Button::make('cross:Center')->variant(ButtonVariant::Default),
                        Button::make('cross:End')->variant(ButtonVariant::Default),
                    ])->alignment(FlexAlign::Center),
                    Wrap::make()->runSpacing(8.0)->spacing(8.0)->children([
                        Text::make('Start（默认）')->caption(),
                        Button::make('中')->variant(ButtonVariant::Primary),
                        Text::make('End')->caption(),
                    ])->alignment(FlexAlign::End),
                ])),

                // ── 基线对齐：混排里唯一"看起来齐"的那条线 ──
                // ★ 图标没有基线 ⇒ 按底边参与；不同字号的文字按各自首行基线对齐。
                //   对照：上面那段的 `cross:Center` 在英文字母上就"差几像素"。
                // ★ 两行分开演示而不是挤成一行：窄窗（外壳 Compact 档内容区约 280）里
                //   三段并排会被裁到看不见右边，而这里要看的恰恰是那几个像素的差别。
                $this->demo('基线对齐 Baseline：图标 + 大小字号混排（按中心对齐会被下行字母带偏）', Column::make()->spacing(10.0)->children([
                    Row::make()->spacing(6.0)->cross(FlexAlign::Baseline)->children([
                        Icon::make(IconName::Check, 16.0),
                        Text::make('图标与 14px 文字的基线齐'),
                    ]),
                    Row::make()->spacing(6.0)->cross(FlexAlign::Baseline)->children([
                        Text::make('标题字号')->title(),
                        Text::make('与小字号共用一条基线')->caption(),
                    ]),
                ])),

                // ── LayoutBuilder：按**本盒**真实约束换子树（零帧）──
                // 判据不是 `ctx->width`（那是窗口宽、整树共用），而是这一层实际拿到多大。
                $this->demo('LayoutBuilder：按本盒真实约束换版式（拖窄窗口看它换）', LayoutBuilder::make(
                    static function (BuildContext $ctx, BoxConstraints $c): Widget {
                        $narrow = $c->hasBoundedWidth() && $c->maxWidth < 520.0;

                        $width = 160.0;
                        $label = '宽：本盒可用 520 以上 ⇒ 大色块';
                        $color = Color::fromRgb(0x00, 0x96, 0x88);

                        if ($narrow) {
                            $width = 60.0;
                            $label = '窄：本盒可用不足 520 ⇒ 小色块';
                            $color = Color::fromRgb(0xFF, 0x57, 0x22);
                        }

                        return Row::make()->spacing(8.0)->children([
                            SizedBox::make()->size($width, 24.0)->background($color)->radius(4.0),
                            Text::make($label)->caption(),
                        ]);
                    }
                )),

                // ── Spacer + Expanded：把剩余空间吃掉 / 占住 ──
                $this->demo('Spacer / Expanded：剩余空间的两种用法', Column::make()->spacing(10.0)->children([
                    Wrap::make()->runSpacing(8.0)->spacing(8.0)->children([
                        Button::make('左')->variant(ButtonVariant::Default),
                        Spacer::make(),
                        Text::make('中间被推开')->caption(),
                        Spacer::make(),
                        Button::make('右')->variant(ButtonVariant::Default),
                    ]),
                    Padding::make(
                        Text::make('Spacer 已在上方演示"推开两边"；Expanded（占剩余高）归 M2LayoutPage 演示 —— 本页不再重复。')->caption()
                    )->all(8.0),
                ])),

                // ── 主轴对齐：上一段的 Spacer 换成一句声明 ──
                // ★ 内层 `cross(Stretch)` 是这一段的**前提**：不拉满，Row 会缩到内容宽，
                //   剩余空间为 0 ⇒ 六种落位看起来一模一样（"没生效"的假象）。
                $this->demo('主轴对齐 MainAlign：剩余空间放哪里（等价于上一段的 Spacer）', Column::make()->cross(FlexAlign::Stretch)->spacing(8.0)->children([
                    $this->alignRow('Start（默认）', MainAlign::Start),
                    $this->alignRow('SpaceBetween', MainAlign::SpaceBetween),
                    $this->alignRow('SpaceAround', MainAlign::SpaceAround),
                    $this->alignRow('SpaceEvenly', MainAlign::SpaceEvenly),
                    Padding::make(
                        Text::make('`grow` 是"占剩余"，`main()` 是"剩余没人要时放哪里" —— 有 Expanded 子时剩余已被分光，main() 自然什么都不做。尺寸要区间而不是定值用 `widthIn()` / `heightIn()`。')->caption()
                    )->all(8.0),
                ])),

                // ── SplitView：可拖动的两栏 ──
                // ★ 比例住一个 `Cell` 而不是页面字段 + `setState`：拖动每帧都写值，
                //   走 `setState` 会把整页 30 多个 demo 重建一遍（拖起来像卡住）。
                $this->demo('SplitView：拖中间那条改两侧比例（比例住一格，只重建这一块）', SizedBox::make(
                    Bind::of($split, static function (float $f) use ($split): Widget {
                        return SplitView::make(
                            Center::make(Text::make('侧栏'))->background(Color::fromRgb(0xE8, 0xEE, 0xEC)),
                            Center::make(Text::make('内容区'))->background(Color::fromRgb(0xF7, 0xF9, 0xFC)),
                        )
                            ->minFirst(90.0)
                            ->minSecond(120.0)
                            ->fraction($f)
                            ->onChanged(static function (float $v) use ($split): void {
                                $split->set($v);
                            });
                    })
                )->height(160.0)),

                // ── Dock：五槽骨架 ──
                // ★ 本块是"示例台逼出核心缺陷、修复回填示例"的注脚：页根是 ScrollView
                //   （无界主轴）时 Dock 必须取内容自然高，不能把 INF 当自己的高往下传
                //   （否则 bottom 槽 offsetY=INF）。
                $this->demo('Dock：五槽骨架（无界滚动页里也正确）', Dock::make()
                    ->top($this->slot('top（横跨整宽）'))
                    ->left($this->slot('left'))
                    ->center($this->slot('center'))
                    ->right($this->slot('right'))
                    ->bottom($this->slot('bottom（横跨整宽）'))),

                // ── 盒样式：背景 / 边框 / 圆角（修正后真的画出来）──
                $this->demo('盒样式修饰符：background / border / radius', Wrap::make()->runSpacing(8.0)->spacing(8.0)->children([
                    Button::make('主色按钮')
                        ->background(Color::fromRgb(0x00, 0x96, 0x88))
                        ->border(Color::fromRgb(0x00, 0x6D, 0x62), 1.5)
                        ->radius(8.0),
                    Button::make('危险')
                        ->variant(ButtonVariant::Danger),
                    Button::make('幽灵')
                        ->background(Color::fromRgb(0xFF, 0xFF, 0xFF))
                        ->border(Color::fromRgb(0xE6, 0xE6, 0xE6), 1.0)
                        ->radius(6.0),
                ])),

                // ── Stack：层叠 + 3×3 方位对齐（W6 L4-4）──
                // ★ 三个形态各守一个口径，且都是**真消费**：AOT 只编译可达代码，
                //   没有这一段 `RenderStack` 在真机上等于没验。
                //   · 左：`Loose` + `TopRight` ⇒ 角标压在右上
                //   · 中：`Expand` ⇒ 底层拉满**父给的**空间（不是 max(子)）
                //   · 右：`BottomRight` ⇒ 另一个角，验证对齐不是只实现了 TopLeft
                // ★ 标题用"3×3 方位"而不是"九宫格"：内置点阵字模缺"九""宫"两个字
                //   （`CjkGlyphData.php` 落后仓库 164 个字符，本机装不上 PIL 无法重生成），
                //   而缺字是**静默无墨** —— 只有看图才发现。
                $this->demo('Stack：层叠 + 3×3 方位对齐（后加的子压在上面）', Wrap::make()->runSpacing(12.0)->spacing(12.0)->children([
                    Stack::make()->alignment(Alignment::topRight())->children([
                        SizedBox::make()->size(160.0, 64.0)
                            ->background(Color::fromRgb(0xF2, 0xF2, 0xF2))
                            ->border(Color::fromRgb(0xE6, 0xE6, 0xE6), 1.0)
                            ->radius(6.0),
                        SizedBox::make()->size(20.0, 20.0)
                            ->background(Color::fromRgb(0xFF, 0x57, 0x22))
                            ->radius(10.0),
                    ]),
                    Stack::make()->fit(StackFit::Expand)->children([
                        SizedBox::make()->height(64.0)
                            ->background(Color::fromRgb(0xE8, 0xEE, 0xEC))
                            ->radius(6.0),
                        Center::make(Text::make('Expand 铺满')->caption()),
                    ])->boxSize(160.0, 64.0),
                    Stack::make()->alignment(Alignment::bottomRight())->children([
                        SizedBox::make()->size(160.0, 64.0)
                            ->background(Color::fromRgb(0xF2, 0xF2, 0xF2))
                            ->border(Color::fromRgb(0xE6, 0xE6, 0xE6), 1.0)
                            ->radius(6.0),
                        SizedBox::make()->size(24.0, 12.0)
                            ->background(Color::fromRgb(0x00, 0x96, 0x88))
                            ->radius(3.0),
                    ]),
                ])),
            ])
        );
    }

    /**
     * 一个 demo 块 = **白卡片 + 标题 + 内容**。
     *
     * ★ 收 `Widget` 而不是 `list<Widget>`：`array_merge` 在 tpc 下的行为没验过，
     *   而"多一层 Column"零风险（本仓纪律：不为省打字引入未验机制）。
     */
    private function demo(string $title, Widget $content): Widget
    {
        return Card::make(
            Column::make()->spacing(10.0)->children([
                Text::make($title)->heading(),
                $content,
            ])
        )
            // LayUI 的 `.layui-card` 是 `0 1px 2px rgba(0,0,0,.05)` —— 一点点贴地阴影
            // 让卡片从灰底上"浮"起来半毫米。再重就是 Material 的卡片，不是 LayUI。
            ->shadow(BoxShadow::elevation(0.06));
    }

    /** 分栏比例那一格（惰性建；页面实例由 PageHost 持有 ⇒ 跨帧保留） */
    private function splitFraction(): Cell
    {
        $cell = $this->splitFraction;
        if ($cell === null) {
            $cell = Cell::of(0.35);
            $this->splitFraction = $cell;
        }

        return $cell;
    }

    /** Dock 槽位的小盒子（固定内容，宽度由内容撑开） */
    private function slot(string $label): Widget
    {
        return Padding::make(
            Text::make($label)->caption()
        )->symmetric(12.0, 6.0);
    }

    /** 三个定宽子排一行，靠 `main()` 决定剩余空间放哪里 */
    private function alignRow(string $label, MainAlign $align): Widget
    {
        return Row::make()->main($align)->spacing(6.0)->paddingAll(6.0)
            ->background(Color::fromHex('#F1F3F8'))->radius(4.0)
            ->children([
                Text::make($label)->caption()->width(120.0),
                Text::make('B')->caption()->width(40.0),
                Text::make('C')->caption()->width(40.0),
            ]);
    }
}
