# 语义与无障碍

> 本篇解决：怎样把界面暴露成一棵可查询的语义树，并说明三端平台桥（Win32 UIA / macOS NSAccessibility / X11 AT-SPI）如何应答读屏与自动化客户端、事件如何回灌、怎样验证。

语义树回答"按角色找哪个控件、它现在是什么状态、怎么激活它"。它不是给布局用的，也不是每帧都建的东西——没有消费者时整棵树是空的，成本只是一串空判断。

## 速览

- 一份扁平 IR：三端桥共用同一份节点数组与稳定 id；节点字段全是标量，可跨 AOT 边界。
- 四档推送：结构 / 内容 / 布局 / 焦点都没变就不建树；动作按 id 命中，不按下标或坐标猜。
- 三端边界：Win32 UIA 最完整；macOS / X11 桥已接但真机读屏未验，X11 还缺 `Application` 接口。

## 语义树怎么建

`SemanticsBuilder::build($roots, $focused, $focusable)` 是唯一构建入口。它每帧只被问一句"要不要重建"——结构 / 内容 / 布局 / 焦点四者都没变就直接返回，**没有变化就不建树**（详见下方推送三档）。没人接 sink 时连这一句都不问。它有四个关键点：

- **走 Element 树，不走渲染树**：一个控件可能产出多个盒（装饰 / 手势包装），走渲染树会重复命中同一个控件；走 Element 树则"声明了角色的控件恰好贡献一个节点"。
- **收的是森林，不是一棵树**：浮层（菜单 / 下拉 / 模态 / 通知）是第二棵渲染树，Element 树上够不着主树。`$roots` 是"主树在前、浮层按栈序在后"，各根 `parent = -1`、`depth` 从 0 起算——它们本来就并排挂在窗口下，伪造一个虚拟根只会让 UIA 多一个没有控件对应的节点。出场中的浮层**不收**：`closing` 是逻辑关闭，收进去会让读屏念出一份点不动的菜单。
- **几何向渲染树要**：用 `Element::effectiveBox()`（自己的盒，没有就往下找第一个有盒的子孙），再用 `RenderBox::absoluteOrigin()` 取绝对原点。`renderObject()` 对 `TextField` / `ScrollView` 这类组合控件是 `null`，几何会恒为 0、UIA 侧 `BoundingRectangle` 变 `Rect.Empty`（读屏无法高亮）。浮层根盒的 `base` 就是它的落点，`absoluteOrigin()` 遇 `hasBase()` 即停，不用另减浮层偏移。
- **加性**：控件不声明角色就不建节点；`$roots` 为空时返回空树。可聚焦表由框架（`FocusManager`）喂入，不由控件自己声明，否则会和 `skipFocus()` / `disabled()` 打架。

树是**扁平节点数组 + int 索引**：

- `-1` 表示没找到；节点全是标量字段，父子关系用 `parent` 索引表达，索引可安全放进数组、可作 Key、可跨 AOT 边界传递。
- 节点按**前序**排列（父在子前），下标就是绘制顺序。命中测试取"**最后一个**包含该点的节点"，不是深度最深的那个——多根之后深度不再是可靠的序（浮层根从 0 重新起算，菜单项会输给主树里嵌得更深的按钮）。
- 查询都是线性扫；树的规模是"有角色的控件数"，不是 Element 数。

`enabled` 取"控件声明"与"运行期 `disabled()` 子树状态"的与：任一为假都报 `IsEnabled=false`，否则客户端会在 Invoke 前放行、然后 provider 收不到焦点。`focused` 回答"现在在不在里面"，`focusable` 回答"能不能 Tab 进去"，两者正交；禁用的控件 report 成不可聚焦。

`descend()` 用 `childCount()` / `childAt()` 索引递归，不递闭包（AOT 下少一层不可见调用）；`disabled()` 是子树级的，禁用容器里的按钮语义上也不可用，读屏必须念出来。`key` 取控件的字符串身份，没有 Key 就是空串——但选中事件、属性变更事件都靠 `key` 在同一节点上认人，靠滚动列表稳定身份的控件记得给 Key。

## 角色与状态

`SemanticsRole` 是 string backed，`value` 就是序列化形状（直接进 devtools 快照），不含平台编号，改 `value` 不改 ABI。加角色的判据是：人能指着说"这是一个 X"，且它承载内容、交互、集合、状态或壳之一。

- 有声明者的角色：`button`（`Button` / `NavButton`）、`textfield`、`combobox`、`scroll`、`table`、`tree`、`treeitem`、`row`、`dialog`、`checkbox`、`radio`、`switch`、`progress`、`slider`、`menubar`、`menu`、`menuitem`、`separator`。
- 菜单族（`MenuBar` / `Menu` / `MenuItem`）从前一律借 `button`：读屏念"文件，按钮"，用户以为点一下直接执行，而它其实只是展开；一列菜单项被念成"一堆按钮"，层级与位置全丢。分隔线（`MenuItem::separator()`）单独给 `separator`——它不该是个"没有名字的按钮"。
- 组合框（`Select` / `ComboBox`）的触发框直接报 `combobox`，不为内部框另建节点——与 `TreeView` 把行按钮改成 `treeitem` 同形。开合由 State 在 `build()` 期用 `semanticsState(expanded:)` 现算，开合各标脏一次；不需要回写 Widget，也不需要新的 Element 钩子（只有"每帧在变、不触发重建"的滚动偏移才走 `Element::semanticsScrollMetrics()`）。换角色同时掉出 `InvokePattern` 与 `ValuePattern` 的 ControlType 条件，三处必须一起改。
- 每个角色都必须在 `cpp-src/win32/uia.cc` 的 `uiaControlTypeFor()` 里有一行：漏了不报错、不写日志，只是静默掉到 `Custom`，客户端认不出控件类型。`cppbridge` 判据双向对账（角色缺映射 / 映射缺角色都红）。
- `Text` / `Icon` / `Image` **不给角色**：Drift 没有 Flutter 式语义合并，叶子嵌在交互控件内部，给了会让"按名字点按钮"变成选中里面的文字。要文本可被找到，用按钮的 `semName`。
- `Padding` / `Row` / `Stack` / `Card` 等纯布局、装饰、动画包装一律不给角色——它们是结构不是语义。

一个控件只声明**一个**角色。例如 `Table` 声明 `table` 而不是 `scroll`（滚动能力走 `Scrollable` 接口，与语义无关）；内部 `LazyColumn` 是子节点，自己贡献 `scroll` 节点，两者不抢。`TreeView` 同理：树本身声明 `tree`，滚动由内部的 `LazyColumn` 承担。

行节点有两条不对称的规矩，别照抄：`TreeItem` 从 `Button` 借点击与焦点，但语义上不是按钮——换成行角色会连带掐掉 `InvokePattern`（按 ControlType 分派），改角色时两处条件必须同时改；`DataItem` / `Row` 不一样，`SelectionItemPattern` 按 `selectState != 0` 分派且与 ControlType 无关，`Select()` 复用 Invoke 消息合成点击，所以换角色不要求额外 Pattern。行角色只在"可选中且整行选择"的表里声明，纯展示表 / 格级选择不声明。菜单项（`MenuItem`）走的是前者：`menuitem` 的 Invoke 条件已和 `button` / `treeitem` 并列写进同一处判据。

`SemanticsNode` 的状态字段用**三态**表达"有没有这个概念"，不是合成一个 bool：

- `selectState` / `expandState`：`0` = 无此概念 / `1` = 未选或折叠 / `2` = 已选或展开。若把 `0` 与 `1` 混成一个 `false`，每个按钮都会对客户端声称"未选中"，UIA 侧就得给所有节点挂 `IsSelected`。声明了 `expandState` 就会挂 `ExpandCollapsePattern`：没有 `SemanticsExpandable`（树行那种自己的展开模型）的控件，"展开"翻译成"激活"——组合框 / 菜单的面板只有这一个入口；已是目标态则幂等返回，别把开着的面板点关。
- `scrollAxes`：**位掩码**，`0` = 非滚动容器（不给 `IScrollProvider`）/ `1` 水平 / `2` 垂直 / `3` 两根都有（`Table`）。与 `selectState` 同构的三态：`0` 与"滚动容器但内容装得下"必须分开——后者有概念但该轴 `Scrollable=false`。配套 `scrollOffsetH/Hmax` / `scrollOffsetV/MaxV` / `scrollViewportW/H` 从容器 State 的 `ScrollMetrics` 现读（`offsetOn($axis)` / `maxOffsetOn($axis)`；`null` = 该容器没有这根轴，不是 `0`）。为什么是位掩码而不是单值：位置是**每根轴**的属性，UIA 的 `HorizontallyScrollable` / `VerticallyScrollable` 本来就各答各的。
- `rangeMin` / `rangeMax`：只对 `slider` / `progress` 有意义，供 UIA `IRangeValueProvider`、AT-SPI `Value`、macOS `minValue` / `maxValue` 用。
- `hint` / `automationId` / `acceleratorKey`：静态描述，空串表示"不答"，不是状态。
- `level`：1-based 业务深度，`0` = 未声明，不给 UIA 的 `Level` 属性（AT-SPI / NSAccessibility 暂不消费）。

角色必须**赋值**给字段，不要提供同名虚方法让子类覆写：tpc 的去虚化会静默忽略覆写，症状是角色全为空且不报错。

### 最小例子

控件自己声明角色，应用只补读屏要看的字与稳定身份（`examples/showcase` 的真实写法）：

```php
Button::make('保存')
    ->semanticsMeta(automationId: 'form.save');

TextField::make()
    ->label('搜索')
    ->placeholder('输入关键词后按 Enter')
    ->value($this->query)
    ->onChanged(function (string $v): void {
        $this->setState(function () use ($v): void { $this->query = $v; });
    })
    ->semanticsMeta(
        hint: '输入关键词后按 Enter 提交',
        automationId: 'form.search',
    );
```

`onChanged` 是值回写的唯一入口：键盘输入与读屏的 `SetValue` 都走它；不 `setState` 的话受控值、语义树与 `TextChanged` 事件都不会更新。`automationId` 给探针与读屏一个不随文案变化的身份。

## 平台桥：Win32 UIA / macOS NSAccessibility / X11 AT-SPI

组合根把 `Application::setSemanticsSink()` 接到 `WindowHost::pushSemantics()`；节点扁平数组经 `drift_win_uia_push()` 推进窗口的 `WindowSlot::uiaNodes`，C++ 侧的 `CProvider`（`IRawElementProviderFragmentRoot`）与 `FragmentAdapter` 据此应答。

**树导航**：`uiaFirstChild` / `uiaLastChild` / `uiaNextSibling` / `uiaPrevSibling` 等 helper 直接从扁平前序数组 + `parent` 索引算父子兄弟，`GetParent` 只走一步不绕圈。SDK 的接口是扁平化的：主类只继承 `FragmentRoot`，`Simple` / `Fragment` 走内嵌对象，避免多接口继承的 `IUnknown` 歧义。

**Pattern** 按角色 / 状态分派（tear-off）：`InvokeAdapter`、`SelectionItemAdapter`、`ExpandCollapseAdapter`、`ValueAdapter`、`RangeAdapter`、`ScrollAdapter`。属性变更要看 Pattern 而不仅是属性——例如只读 `CurrentIsSelected` 而不给 `SelectionItemPattern`，真机读到的全是 `false`。换角色也可能连带掐掉 Pattern（`TreeItem` 换了控制类型仍要走 Invoke），两处条件必须同时核对。

`ScrollAdapter`（`IScrollProvider`）按 `scrollAxes` 位掩码逐轴应答：某根轴"有声明 **且** 该轴 `max > 0`"才报可滚，没声明的那根统一报"不可滚"（百分比 `-1` / ViewSize `100`）。百分比 / ViewSize 的公式集中在 `uiaScrollPercent` / `uiaScrollViewSize` 一处，属性回答与事件 diff 共用——两处各写一份会漂移。`Scroll()` 两轴各算各的（`uiaScrollStep()` 对 `NoAmount` 返回 `-1`），一根都滚不动才回 `UIA_E_NOTSUPPORTED`，与 `SetScrollPercent` 共用一条写回路径。

**事件**：`driftUiaApply()` 在覆盖节点数组前先抓旧快照，再 diff 出：节点数变了发 `ChildrenInvalidated`；焦点变了发 `AutomationFocusChanged`；选中态从非 `2` 变 `2` 发 `ElementSelected`；`name` / `value` / `enabled` / `focusable` 变了发对应属性变更事件，文本控件还要补 `TextChanged`；滚动容器的偏移变了发 `Scroll{Horizontal,Vertical}ScrollPercent`（UIA 没有独立的"滚动位置事件"，就是这两个属性变更事件）。按 `key` 认同一节点，结构变化交给 `ChildrenInvalidated`，不重复比较。读屏客户端订阅的是事件，不是快照。

**macOS（NSAccessibility）**：`php_drift_macos_a11y_push()` 把扁平节点建成 `DriftA11yElement`（`NSAccessibilityElement` 子类）树，挂在 `DriftView` 的 `accessibilityChildren` 上。

- **映射**：角色走 `a11yRoleFor()`（双向对账在 `cpp-bridge-check`）；frame 从客户区逻辑点转屏幕坐标（左下原点）。
- **动作**：`accessibilityPerformPress` / `setAccessibilityValue:` 只入队事件，不在 AX 回调里跑 PHP。
- **通知**：push 时按节点 id diff 发 `LayoutChanged` / `FocusedUIElementChanged` / `ValueChanged` / `TitleChanged` / `SelectedChildrenChanged`；启用态并入 `ValueChanged`，行角色的展开态发 `RowExpanded` / `RowCollapsed`，其余可展开元素并入 `ValueChanged`（AppKit 没有通用的 `EnabledChanged` / `ExpandedChanged` 常量）。

**X11（AT-SPI）**：`cpp-src/x11/a11y.cc` 用 `dlopen("libdbus-1.so.3")`（缺库 / 无会话总线时静默关闭，不新增链接依赖）。

- **接线**：`org.a11y.Bus.GetAddress` 得总线地址 → `org.a11y.atspi.Socket.Embed` 注册应用根（`/org/drift/a11y`）→ 每窗口 `/org/drift/a11y/w/<hwnd>`、每节点 `/org/drift/a11y/n/<id>` 注册对象路径。
- **应答**：`Accessible` / `Component` / `Action` / `Value` 与 `org.freedesktop.DBus.Properties`；角色走 `atspiRole()`，动作在对象回调里入队、不在回调里跑 PHP。
- **事件**：diff 发 `StateChanged` / `PropertyChange` / `BoundsChanged` / `ChildrenChanged`；`drift_x11_wait()` 把 D-Bus fd 并入 `select()` 并在循环顶 dispatch。
- **边界**：`GrabFocus`、Text / Selection / EditableText 接口、surrounding / 选区替换、AT-SPI 应用根的 `org.a11y.atspi.Application` 接口未接；macOS 的 `switch` 与 `checkbox` 共用 `NSAccessibilityCheckBoxRole`（无独立 SwitchRole）。两端真机读屏（VoiceOver / Orca）未验，CI 只有编译门与协议单测——D-Bus 签名错误只能靠真客户端暴露。

## 客户端可见性与动作回灌

读屏 / 自动化（`InvokePattern`、`Select()`、`SetScrollPercent`、语音控制）触发动作时，**provider 只入队**——Win32 投一条窗口消息（`kMsgUiaInvoke` / `kMsgUiaExpand` / `kMsgUiaSetValue` / `kMsgUiaScroll`），macOS 压 `MacEvent`，X11 压内部事件队列——不进 PHP：COM 的 RPC 线程重入 PHP 会让进程静默消失；即便移到窗口线程派发里跑，也可能出现"命令执行了、界面不动"。消息进 `EventLoop` 后，紧接着就是 `FrameClock::advance()`，激活引起的重建同一轮就落盘。

动作按**稳定节点 id** 寻址（`SemanticsRuntime` 内按 id 解析，A121）：

- **命中**：越界 / 零面积 / 未命中返回 `null`，壳据此回 `UIA_E_ELEMENTNOTAVAILABLE`，不假装成功。
- **统一 wire**：三端动作回传发 `a11y-invoke` / `a11y-set-value` / `a11y-expand` / `a11y-scroll`（Win32 原 `uia-*` 已改名），由各端 `translate()` 转成 `Semantics*Event`。
- **Invoke**：在节点中心派发一次**合成 tap**，把"点哪个控件"交回既有输入路由——读屏点与鼠标点走同一条路。
- **Scroll**：`setSemanticsScroll()` 沿命中链找实现 `ScrollMetrics` 的容器 State，对每根轴各自把百分比换算成偏移后 `scrollTo($offset, $axis)`；请求的轴一根都没滚（没声明 / 装得下 / 百分比是 `-1`）⇒ 返回 `false`，壳回 `UIA_E_NOTSUPPORTED`。

语义推送分三档，档位由**四个事实**决定，缺一个都会静默漏推：

| 事实 | 来源 | 变了意味着 |
|---|---|---|
| 结构版本 | `Pipeline::structureVersion()` | 增删 / 换序了节点 |
| 内容版本 | `Pipeline::contentVersion()`（`Element::update()` 里 bump） | 文本 / 标签 / disabled 变了，几何可能没动 |
| 布局计数 | `Pipeline::layoutCount()`（`RenderBox::layout()` 里 bump，唯一入口） | 真重排过，几何变了 |
| 焦点元素 | `FocusManager::focused()` | 读屏的高亮与 Tab 位置变了 |

四者都没变 ⇒ `none`：不建树、不推送。**这是常态档**，空闲帧的成本只剩四次整数比较。结构变了 ⇒ `full`、立即推（增量表达不了"多了一个节点"，焦点延迟会让人以为键盘失灵）；内容 / 布局变了 ⇒ 同样整棵重推，快照永远是完整的；动画中 ⇒ `coalesce`、攒够上限才推一次（动画可以在没有任何版本变化时改语义值，例如进度条，所以这条不能省）。

只比结构版本是不够的：改一个 `Text` 的字、或把按钮 `disabled()`，`structureVersion` 不动而语义值已变；只比内容版本也不够，重排后几何变了但字符串没变。这也是 `none` 档能成立的前提——判据不全就只能每帧重推。

快照下标在两次推送之间可能指到别的节点（与任何 UI 自动化一样的竞态），结构变化会立刻整棵重推，窗口很短。

## 读屏实时播报（announce / live region）

`Application::announce(string $message, bool $assertive = false): bool` 让读屏念一句短消息：不依赖选中、不弹系统通知（那条走 `Notifier`）、不进语义树。端口是 `WindowHost::announce()`，由 `Window::onSemantics()` 与语义树一起接上（单独测播报可用 `Application::setAnnounceSink()`）；没接语义树 ⇒ 返回 `false` 且不调桥，空白消息同样拒绝。

- **三端映射**：Win32 走 UIA `UiaRaiseNotificationEvent`（`NotificationKind_Other`，`$assertive` 映射 `ImportantMostRecent` / `MostRecent`；该出口 Win10 1709+ 才有，动态解析，老系统静默忽略）；macOS 走 `NSAccessibilityPostNotificationWithUserInfo` + `NSAccessibilityAnnouncementRequestedNotification`（`PriorityKey` High / Medium）；X11 走 AT-SPI2 `Announcement` 事件（`org.a11y.atspi.Event.Object`，`detail` 空串、`detail1` = `AtspiLive`：1 polite / 2 assertive，value 为文本），发在窗口根节点上。
- **语义**：`$assertive = true` 打断当前朗读（断言型），默认排队（礼貌型）。消息是给人听的一句短句，不是日志——长文本会长时间占用朗读。
- **边界**：需先 `onSemantics()`；三端真机读屏（NVDA / VoiceOver / Orca）均未验，目前只有协议接线与桥锚点判据。

## 测试与诊断

- `SemanticsTree::toArrays()` 是 devtools 语义查询的唯一字段搬运工（`debug a11y` / `query('semantics')`）；`text()` 是人读转储。加语义字段只改 `SemanticsNode` 与 `toArrays()` 两处。查询拿到的下标是这份数组的顺序（与三端桥快照同源），**不是**结构节点号，别拿去 `debug node --node=N`。
- `toArrays()` 里的三态字段各自独立成键，不要合成一个 bool——C++ 侧据此决定给不给对应 Pattern。
- `SemanticsTree::hitTest()` 取前序中最后一个包含该点的节点（跳过零面积），不是"最深"：浮层根的深度从 0 重算，按深度会选错。检查器与 `debug a11y --x --y` 共用这个判据。
- 探针脚本按**语义名**定位并点击真机窗口，而不是截图量像素：名字是应用自己声明的，改布局不会失效；矩形来自 `get_BoundingRectangle`；找不到就响亮失败。语义动作事件也有专用探针。
- 语义树规模是"有角色的控件数"，句柄 / 索引都是标量，可以安全地做断言与快照对比；判断状态一律读三态字段，不要拿 `name` / `value` 的字符串去分支（措辞会改、拼错也不报错）。

诊断顺序：

1. 先看有没有消费者：没接 `setSemanticsSink()` 时树根本不建，探针必然两手空空。
2. 接了却读不到节点：查控件是否声明了角色、是否给了 `width/height` 撑出有效几何（`BoundingRectangle` 为 `Rect.Empty` 是几何恒 0 的典型症状）。
3. 节点在但读屏点不动：查 Pattern 是否按角色 / 状态分派了，`enabled` 是否为真，Invoke 消息是否进了输入队列。
4. 值改了但客户端没反应：查属性变更事件是否按 `key` 在同一节点上发出；文本控件要同时有 `ValueValue` 与 `TextChanged` 两个事件。

## 相关

- [自定义控件](./custom-widgets.md)
- [平台能力端口](./platform-ports.md)
- [诊断与错误码](../reference/diagnostics.md)
- [测试](./testing.md)
