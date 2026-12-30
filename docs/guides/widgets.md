# 用 Widget 组合界面

> 本篇解决：怎样用不可变的 Widget 描述搭出界面，并把"值归谁、状态住哪、线在哪里接"分清。

## 先记住三条底线

- `Widget` 是纯描述，链式调用设置字段，`Element::mount()` 时 `seal()` 封存；封存后再改会在 `mutate()` 里响亮失败。刷新不是改旧描述，而是整体换一份新描述。
- 造元素只走 `Widget::createElement()`，造渲染盒只走 `Element::syncBox()`。不要在自己的控件里另开一条路。
- 一个控件该不该有状态、该不该接命令，不是风格问题，是由"这个值要不要跨 build 活、谁才是值的权威"决定的。下面按这个顺序拆。

## 要做什么 → 用哪个

控件是齐的，难的是**先知道有它**。这张表按"你想干的事"查，第三列写的是**别用它**的场合 ——
手拼的界面几乎都源于选了语义相近但边界不同的那一个。

### 文字、图标、图片

| 要做什么 | 用 | 别用它 |
|---|---|---|
| 一段同一样式的文字 | `Text` | 一行里要多种样式 ⇒ `RichText` + `Span` |
| 一行里混排样式 / 链接 / 下划线 | `RichText` + `Span` | 整段同一样式 ⇒ `Text`（更省一层） |
| 图标 | `Icon` + `IconName` | 位图 ⇒ `Image` |
| 自定义图标（品牌 / 应用自有图形） | `Icon` 的 `path()` | 内置图形够用就别自绘：`Path` 数据不透明，`iconName()` 为 `null` 就断言不了方向 |
| 标准 SVG 图标数据（Lucide / Feather / Material 的 `d` 串） | `Icon` 的 `svg()` | `path()` 只收 0..1 方格；`svg()` 默认把 24 方格的 `d` 换算好，其他 viewBox 传第三个参数 |
| 本地或网络图片 | `Image` | 要裁剪策略时补 `fit(ImageFit::…)`，别自己算尺寸 |
| 会随时间变的文字 | `LiveText` | 普通 `Text` + `Bind` 就够时别用它 |

### 点一下

| 要做什么 | 用 | 别用它 |
|---|---|---|
| 主 / 次按钮 | `Button` + `ButtonVariant` | 只有图标 ⇒ `IconButton` |
| 只有图标 | `IconButton` | 有文字标签就该用 `Button` |
| 自绘图标的按钮 | `IconButton` 的 `path()` | 内置图标 ⇒ `of()`（`path()` 的路径是 0..1 归一化，见 `Icon`） |
| 开关（拨一下就生效） | `Toggle` | 表单里"提交后才生效" ⇒ `Checkbox` |
| 多选 | `Checkbox` | 立即生效的开关 ⇒ `Toggle` |
| 单选（选中态由"值 == 组值"推出） | `Radio` | 两三项平级切换 ⇒ `SegmentedControl` |
| 分段切换（iOS / WinUI 那种） | `SegmentedControl` + `Segment` | 超过五项 ⇒ `Select` |
| 导航项 | `NavButton` | 普通按钮 ⇒ `Button` |
| 可点的任意区域 | `->pointer(回调, true)` 修饰 | 有语义的控件优先，别把按钮做成 `Row` + `pointer` |

### 输入

| 要做什么 | 用 | 别用它 |
|---|---|---|
| 单行文本 | `TextField` | 多行 ⇒ `TextArea` |
| 多行文本 | `TextArea` | 单行 ⇒ `TextField`（多行会白占高） |
| 下拉选择 | `Select` | 要能打字过滤 ⇒ `ComboBox` |
| 可输入的下拉 | `ComboBox` | 候选少且不需过滤 ⇒ `Select` |
| 日期 / 日期时间 | `DatePicker` / `DateTimePicker` | 只要月视图 ⇒ `CalendarView` |
| 月历 | `CalendarView` + `YearMonth` | 选一天 ⇒ `DatePicker` |
| 数值滑杆 | `Slider` | 精确输入 ⇒ `TextField` |
| 表格内编辑 | `Table` 的 `editable()` | 别在格子里塞 `TextField`（滚动与焦点都会打架） |
| 字段标签 + 提示 / 错误 | `Field` 包住任意输入控件 | 纯文本输入 ⇒ `TextField` 自带的 `label()` 就够（同一份排版） |

### 列表与表格

| 要做什么 | 用 | 别用它 |
|---|---|---|
| 少量项、全部构建 | `Each`（或 `Column::children`） | 上百项 ⇒ 下面两个 |
| 大量行、只建可见 | `LazyColumn` / `LazyRow` | 塞进 `ScrollView` ⇒ 拿不到视口，窗口算不出来 |
| 等分列网格 | `Grid` | 大量格 ⇒ `LazyGrid` |
| 大量格 | `LazyGrid` | 少量 ⇒ `Grid` |
| 树 | `TreeView` + `TreeNode` | 两层且不需要折叠 ⇒ `LazyColumn` |
| 数据表格 | `Table` + `TableColumn` + `TableColumnWidth` | 纯排版表格 ⇒ `Grid` |
| 数字列（千分位 / 小数符按语言，默认右对齐） | `TableColumn::numeric()` | 在 `cell()` 里自己 `sprintf`：那会把显示格式抄进每个应用，还拿不到 locale。`numeric()` 只对 `field()` 列生效 —— 声明在 `cell()` 列上会挂载期失败（分组要读原始数值） |
| 排序 / 选择 / 列宽拖动 | `TableSort` / `TableSelection` / `TableColumnWidth` | 别自己在表头拼按钮做排序 |

### 布局

| 要做什么 | 用 | 别用它 |
|---|---|---|
| 纵向 / 横向排列 | `Column` / `Row` | 要换行 ⇒ `Wrap` |
| 占满剩余空间 | `Expanded` | 固定比例留白 ⇒ `Spacer` |
| 主轴剩余空间放哪里（居中 / 贴尾 / 两端 / 均分） | `Column` / `Row` 的 `main()` + `MainAlign` | 要**占满**剩余 ⇒ `Expanded`：那是分配，`MainAlign` 只管分配之后的落位 |
| 宽 / 高落在区间内 | `Modifier` 的 `widthIn()` / `heightIn()`（任意控件可用） | 定死一轴 ⇒ `width()` / `height()`；要撑满 ⇒ `Expanded` |
| 层叠 / 任意定位 | `Stack` + `positioned()` | 全是定位子节点时 `Stack` 自身没有尺寸来源，要给它一个 `SizedBox` |
| 流式换行 | `Wrap` | 定行定列 ⇒ `Grid` |
| 定尺寸 | `SizedBox` | 只要留白 ⇒ `Padding` |
| 居中 / 对齐 | `Center` / `Align` | 容器内对齐用 `Column::cross()` 这类参数 |
| 宽高比 | `AspectRatio` | 已有确定尺寸 ⇒ `SizedBox` |
| 滚动 | `ScrollView` | 大量行 ⇒ `LazyColumn`（它自己就是滚动容器） |
| 按约束分支布局 | `LayoutBuilder` | 按窗口档位 ⇒ `WindowSize` |
| 响应式档位 | `WindowSize` | 连续宽度判断会每像素重建整树 |
| 不占位地藏起来 | `Offstage` | 只想透明 ⇒ `Opacity` |
| 可拖动分隔的两栏（侧栏 \| 内容） | `SplitView` | 固定分栏 ⇒ `Dock`；三栏以上 ⇒ 嵌套 `SplitView`（它只做两栏） |

### 容器、装饰、浮层

| 要做什么 | 用 | 别用它 |
|---|---|---|
| 卡片 | `Card` | 无边框卡片显式 `border(transparent, 0)` |
| 发丝线 | `Divider` | 用 `SizedBox` 画线拿不到主题色 |
| 半透明 | `Opacity` | 逐帧改透明度 ⇒ `AnimatedOpacity` |
| 毛玻璃 | `BackdropFilter` | 后端能力位不足时会响亮失败 |
| 自绘 | `CustomPaint` + `CustomPainter` | 能用现成控件就别自绘（命中测试要自己写） |
| 加载指示 | `Spinner` / `Progress` | 异步四态 ⇒ `AsyncView` |
| 错误兜底 | `ErrorBoundary` + `ErrorPlaceholder` | 局部失败不要整页白屏 |
| 模态对话框 | `Modal` | 非模态浮层 ⇒ `PopupPanel` |
| 菜单 | `Menu` / `MenuBar` / `ContextMenu` + `MenuItem` | 下拉选择 ⇒ `Select` |
| 悬停提示 | `TooltipPanel` | 长文案 ⇒ 直接显示 |
| 通知条 | `Snackbar` | 需要用户决策 ⇒ `Modal` |
| 页面外壳 | `PageShell` + `AppBar` + `Dock` / `TabView` | 自己拼顶栏会漏掉滚动与安全区 |

> 错误占位：`ErrorPlaceholder` 次行显示 `位置：文件:行` 与 `上下文：页面 id / overlay#编号`；位置来自 `Errors::location()`，AOT release 默认无源码跟踪（`--debug` 构建 / dev 壳 / 解释器有）时只显示消息与上下文。

### 状态、数据、异步

| 要做什么 | 用 | 别用它 |
|---|---|---|
| 一个可变值 | `Cell` | 派生值 ⇒ `Computed` |
| 派生值（带缓存） | `Computed` | 每次读都重算 ⇒ 会拖慢 build |
| 视图读一个源 | `Bind::of`（`Readable`）/ `Bind::on`（读方法） | 需要 `BuildContext` 才用 `Bind::make` |
| 视图读一个列表 | `Each::of` / `Each::on` | 大量行 ⇒ `LazyColumn` |
| 异步动作（四态 / 去重 / 取消） | `AsyncCommand` | 手写 `bool + error` 三个字段就是第二套簿记 |
| 协程式异步 | `AsyncScope` + `Future`；造命令用 `AsyncCommand::scoped()` / `scopedArg()` | 别用 `Future` 级 timeout（没有这个方法）；两个入口按 body 的 arity 分，见[异步开发](./async.md#asyncscope把多步流水线写成顺序代码) |
| 异步四态视图 | `AsyncView` | 只要一个 loading 态 ⇒ `Spinner`；它不产盒，套 `padding()` 会报错 |
| 跨进程后台任务 | `NamedJob` + `JobProgress` | 会阻塞 UI 的重活不要留在帧内 |
| 动画值 | `AnimationController` + `Curve` | 隐式动画 ⇒ `AnimatedBox` / `AnimatedOpacity` |

## 无状态与有状态

输出只由入参决定的组合用 `StatelessWidget`，它只有 `build(BuildContext)` 一个方法，必须纯：同样的入参与 `$ctx` 必须给出同样的子树。业务数据从构造器注入，不从 `$ctx` 取。

```php
final class BrandCaption extends StatelessWidget
{
    public function build(BuildContext $ctx): Widget
    {
        return Row::make()->children([
            Text::make('Drift')->body(),
            Text::make('声明式界面')->caption(),
        ]);
    }
}
```

要"记住"一点东西（悬停项、展开状态、编辑中的草稿、卡片的视图粒度）才用 `StatefulWidget`：它实现 `createState()`，值放进 `State` 的字段。判据是这条——这个值必须跨 build 活，而且只影响这一棵子树；业务数据、跨页共享、需要恢复的导航与滚动位置都不归它。

`createState()` 只在挂载时调一次，更新时 `Element` 复用同一个 `State`。想让 State 读到新描述，在 `State::didUpdateWidget()` 里处理，而不是换一个 State 实例。`StatefulWidget` 还可以覆写 `createRenderObjectFromState()` 直接从 State 产盒，适合"有态、有盒、没有子"的叶子控件；一旦有子就别走这条路，否则子层会被静默丢掉。

这类叶子的盒生命周期也统一走 `Element::syncBox()`（绑定、旧盒失效、损伤与方向化修饰都只有这一条路）：`createRenderObjectFromState()` 只负责造盒，不要在回调里自己绑管线 / 落修饰。配置与 State 都没变时想避免换盒，覆写 `updateRenderObjectFromState()` 做全同判定（`LiveText` / `Image` 已实现；`Spinner` 的步进是纯绘制量，就地在盒上推进而不再每帧换盒重排）。

## setState 只标脏

`State::setState(callable $change)` 不是"立刻改画面"：它在回调里改字段，然后 `markDirty()` 打脏位，真正的 `build()` 在帧末由 `StatefulElement` 统一做。同一个字段写回原值也应该早退——

```php
if ($this->hovered === $index) {
    return;
}
$this->setState(function () use ($index): void {
    $this->hovered = $index;
});
```

这里 `state()->needsBuild()` 才是重建的判据，所以"值没变就不写"既省一次重建也省一次全树几何。动画另走 `State::tickFrame()` / `tickFrameStamped()`：它们由帧时钟驱动，改的是盒上的合成槽或动画相位，不该每帧 `setState` 重建子树。

订阅与清理也挂在 State 上：界面读状态的主路是 `Cell` + `Bind` / `Text::of`，`State::watch()` 保留给已有的 `Subject`（多为控件内部信号）；它应在 `initState()` 里建立，`State::onDispose()` 登记退订，卸载时统一清掉。订阅必须先到位，否则首帧读不到值。

## Key 与身份

不给 Key 时，一个节点的身份由它在 `children([...])` 里的位置决定；给了 Key，重排后仍能认回自己。`Widget::key()` 设置身份，`Key::same()` 参与调和。

调和在 `Element::updateChildren()` 里逐槽进行：候选旧子和新子同类且 `Key::same()` 为真才复用、调 `update()`；否则卸载旧的、造并挂载新的。列表、分页、任何会重排的集合都要 Key——`Each::make($keyFn)` 把 Key 函数作为构造参数，就是为了不在最需要它的时候丢身份。

身份的另一半是"整体换新"：`Element::update()` 把新 Widget 交给 State，不存在字段级半同步。不要试图在刷新时复用旧 Widget 对象去改一个字段。

## 受控控件

受控的意思是：控件显示什么由应用给的值决定，点击只回调**新值**，控件自己不持有第二份真相。`Checkbox` / `Radio` / `Toggle` 共用 `ToggleBase`，值由 `checked()`（单选还有 `value()` / `group()`）给，变化由 `onChanged()` 回调：

```php
Checkbox::make('记住我')->checked($this->remember)->onChanged(fn(bool $v) => $this->remember = $v);
Radio::make('中')->value('m')->group($this->size)->onChanged(fn(string $v) => $this->size = $v);
Toggle::make('启用通知')->checked($this->notify)->onChanged(fn(bool $v) => $this->notify = $v);
```

应用拿到新值后自己在 `setState()` 里改字段，下一次 build 把新值传回控件。激活路径只有一条：`InputRouter::activateFocusedWidget()`，键盘 Enter/Space 与指针按下都汇到这里，控件不装自己的点击监听器。`TextField` 同理：`value()` 给值，`onChanged()` 回调新文本，语义快照与输入事件也跟着这份值走。

受控纪律换来的是"表单提交时读到的值"与"屏幕上显示的值"永远是同一份。把值让控件自己存，这两份就会分叉，而且分叉不会报错。

## 零接线的声明式缝

有些交互不需要你注册命令、也不需要你写回调，控件上声明一句，框架在命中链或焦点链上替你消费：

- `tooltip(string)`：沿父链找最近的提示声明者，悬停由 `OverlayManager` 延时弹出，超时与显隐都在框架里。
- `overlayPanel(\Closure $factory, ?float $maxWidth = null)`：声明"激活我时开这块面板"。`InputRouter::activateFocusedWidget()` 先按能力读 `interaction()->overlayPanelFactory`，有就直接开/关面板并 return，不走 `onPressed`、也不走命令。`overlaySignature()` 让面板在锚点数据变化时换内容。
- `contextMenu(ContextMenu)`、`hover(\Closure)`、`cursor(CursorShape)`、`draggable()` / `dragTarget()`：都是字段声明，命中链取最深者解析；右键与 `Shift+F10` 在 `InputRouter::openContextMenu()` 合流。
- `focusOrder(int)` / `skipFocus()` / `autoFocus()` / `markFocusable()`：焦点链每帧重建，复合控件用这些声明控制哪些格子占 Tab 站。

这类缝的特征是"只有声明，没有应用侧动作"。能用它解决，就别再包一层命令或回调。

## 何时在组合根接线

有些能力控件层够不到——浮层、剪贴板、对话框、定时器、后台任务都归 `Application` 或端口，而依赖方向禁止 `Widget → App`。这类线只能在组合根接：`Application::buildRoot()` 是唯一持有 `$this` 的地方。

页面依赖走**构造参数 + 页面工厂表**，不用一束同型闭包：

```php
// 组合根：键是页面类，值只负责 new（NavItem::route() 提供零依赖页默认工厂）
private function pageFactories(): array
{
    $env = $this->environment();
    $fetchRows = $httpMode
        ? $this->fetchRowsOverHttp(...)                              // UI 侧 AsyncHttp（帧内 curl_multi）
        : fn(int $page): Future => $this->submit(new FetchRowsJob($page, 20));

    return [
        // 环境能力：从门面取具名方法（一等可调用）
        ComboBoxPage::class => static fn() => new ComboBoxPage($env->delay(...)),
        FeedbackPage::class => static fn() => new FeedbackPage($env->showModal(...)),
        // 领域依赖：具体类型
        ButtonsPage::class => static fn() => new ButtonsPage($this->buttons),
        AsyncTablePage::class => static fn() => new AsyncTablePage($fetchRows),
        // 表格 Ctrl+C → 剪贴板：页面从门面取写能力，控件仍不碰平台。
        // 不注入（golden / 无头）时页面不声明 onCopy ⇒ 键放行、像素不变。
        TablePage::class => static fn() => new TablePage($env),
    ];
}
```

带依赖的页在 `route(): NavItem` 里把工厂写成 `null`，由 `ShowcaseRoutes::table($pageFactories)` 按页面类提供；零依赖页才自带默认工厂 `static fn(): Widget|Page => new self()` 且不必进表。页面构造器就是依赖声明：`__construct(private readonly ButtonsStore $buttons)`；漏注册工厂在 `RouteTable::navItems()` 即报 FATAL。

导航身份（id / 标题 / 图标 / 页面类）全归页面的 `route(): NavItem`，`tools/gen-route-manifest.php` 只生成编译期可见的 `[XPage::route(), ...]` 静态清单：改标题、图标或工厂都不必重跑生成器，只有增删页面才需要；AOT 不能运行期扫目录，因此这份清单不可省。参数路由、导航栈与守卫见[路由与导航](routing.md)。

**为什么不用"一束能力"**：一束同型闭包靠位置区分语义，`notify` 与 `delay` 写反解释器不报错、真机才 Fatal，只能再写一个反射测试去钉签名。改成构造参数后依赖各有类型，错位当场 `TypeError` 并指出期望的类型。

判据有两条：加一个领域依赖只改组合根一行，不穿透 Root / State / Nav；某页要参数却漏注册工厂，切到那页立刻 Fatal（`tests/Unit/App/ShowcaseWiringContractTest` 把它提前成静态红）。

需要给动作起一个能跨树复用、能被菜单和加速键引用的名字时，才升级成命令：在应用侧 `commands()` 里返回 `命令名 => CommandHandler` 映射，键表放在 `accelerators()`。单纯"这个按钮点了改本页一个字段"用 `onPressed()` / `onChanged()` 就够了，不值得占一个命令名。

## 相关

- [状态与数据](./state-and-data.md)
- [交互与输入](./interaction.md)
- [命令与动作](./commands.md)
- [应用装配](../start/app-anatomy.md)
