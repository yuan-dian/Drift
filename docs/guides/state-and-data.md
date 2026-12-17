# 状态与数据

> 本篇解决：UI 局部态、细粒度值、业务状态和命令四条缝怎么分工，门控为什么要求稳定的值身份，以及读点响应式的重建边界落在哪。

## 四条缝先分开

- UI 局部态住 `State`：`setState()` 标脏、帧末重建。
- 细粒度值住 `Cell`：写入自动通知，重建边界由**读点**决定，不用再决定"该标谁脏"。见下文「读点响应式」一节。
- 业务状态默认住 `Cell`：一字段一格，写入自动通知，重建边界由读点决定。`Subject` 只作为基座和控件内部信号（`State::watch()` 仍可订阅已有的 `Subject`），不再作为业务状态的推荐写法；多字段一致快照目前没有原语，见下文「Cell 还是 Subject」。`Cell` 与 `Subject` 都在 `Drift\State\`，所以业务层零 GUI 依赖是结构事实。
- 动作走字符串名命令，见 [命令与动作](./commands.md)。

把业务数据塞进 `State`，跨页共享与恢复就没地方放；把悬停项塞进 `Store`，每次鼠标移动都要广播一次。两者别混。**高频值（时钟、进度、实时读数）尤其别走 `setState`** —— 那是每帧整棵子树重建，改用 `LiveText`（见下文）。

## State：跨 build 的 UI 态

用 `StatefulWidget` + `createState()` 的判据是：值必须跨 build 活、且只影响这一棵子树。展开状态、悬停项、编辑草稿、日历的视图粒度都属于这一类。业务数据、跨页共享、需要恢复的导航栈与滚动位置归 `Store` 与 `AppScope::restoration()`，不放这里。

`initState()` 在首次 build 前跑，订阅要在里面到位，否则首帧读不到值。`State::watch(Subject, callable)` 返回 `Subscription`，`onDispose()` 登记退订，卸载时统一清掉；`watchSlot()` 给同一个 Subject 挂多个槽。`didChangeFocus(bool)` 与 `didUpdateWidget(Widget)` 分别处理焦点变化和新描述。

`State::setState(callable)` 只标脏，不做值比较：写回同值也会重建。真正想省重建，在调用点先判同值——

```php
if ($this->hovered === $index) {
    return;
}
$this->setState(function () use ($index): void { $this->hovered = $index; });
```

`State::needsBuild()` / `consumeDirty()` 供框架在帧末判定是否重建，业务代码一般不直接调。

## Subject 与整块广播

★ **业务状态不写这个**。界面会读的字段用下一节的 `Cell` + `Bind`：一字段一格、写进去自动通知、读点即订阅。

`Subject` 仍是订阅机制的**基座**：`Cell` 继承它、`AsyncCommand` 继承它，控件内部的信号（`SelectPanelSignal` / `ComboBoxQuery` / `PickerPanelSignal`）也用它。`notifyChanged()` 由应用手动调。`subscribeFor(object $owner, callable $handler)` 里的 `$owner` 只用于诊断（报错点出是谁的回调炸了），退订只有 `Subscription::cancel()` 一条路 —— 没有"按属主整批退"：源上记属主身份就得存强引用（handler 几乎总捕获属主 ⇒ 属主永不回收），存 `WeakMap` 弱标识能做但没必要（那个场景里订阅方本来就拿着这些句柄，袋子在它手上）；整批退用订阅方自己的袋子（`State::$disposers`）。每个订阅者异常隔离，先记账、通知完再报，避免第一个炸掉后面全收不到。`Subscription` 按自增 id 管理，回调里退掉还没轮到的订阅者，它本轮仍会收到（遍历的是快照，与 Flutter `ChangeNotifier` 同此）。

★ **没有"整块广播 + 切片订阅"这条路**：`SubjectBuilder`（`select` + `builder` 两段闭包，外加手工同值门控与抖动检测）已退役——`State` 的依赖采集做了同样的事。自造 `Subject` 子类之后，读法只有两种：

- 读点落在某个 `State::build()` 里 ⇒ 值一变**整棵子树重建**。适合"订阅者只有一两个、块很小"的内部信号；
- 要更细的粒度 ⇒ 把字段改成 `Cell`，**不要**在 `Subject` 上再铺一层切片。

多字段必须同频变化、读方要一次性拿到一致快照的形态目前**没有原语**。真到非它不可的时候，按 A18 定的重裁条件做"格子组合原语"，不要回退整块广播。

## 相等门控

格子 `set()` 的门控：两边都是 `Equatable` 就按值比较，否则 `===`。同值 ⇒ 什么都不发生（订阅者不会被叫醒）。

这条默认很重要：`===` 对对象是身份比较。如果每次写都 `new` 一个内容相同的值对象，门控会判定"变了"，子树白重建。`Cell` 侧按内容比已经兜住数组 / 标量；真要自定义比较规则，用 `Cell::of()->equalsBy(callable)`。

数组按 `===` 时还比较键序：键序不同就是"不同"。真正多字段一致的内容用值对象表达，别用随手拼的数组。

## Equatable 或复用实例：应用侧契约

想让门控按值比，应用侧两条路选一条：

1. 值对象实现 `Equatable`（`src/State/`），实现 `equals(Equatable $other): bool`。相等语义由实现者保证，框架只在门控点问一次；不要求不可变，但别在门控之外偷偷改它。
2. 让 `select` **复用同一个实例**——值没变就返回旧对象。同实例的 `===` 为真，门控自然挡住重建。

`StatusMessage` 实现 `Equatable`，单值对象切片本来就稳定。`AsyncValue` 刻意**不实现** `Equatable`，四态必须保留对象本身并用 `fold()` 分支，不要拿 `stateName()` 当分支，也不要把它塞进数组切片——那会白重建。

## 读点响应式：Cell / Computed / Bind / LiveText

`setState` 是"我改了，这棵子树整棵重建"。当值只影响一小块、或者变得很频繁时，改用**格子**：写入自动通知，重建边界由读点决定。

```php
private Cell $count;                                 // 声明
$this->count = Cell::of(0)->named('count');          // initState
$this->count->update(fn(int $n): int => $n + 1);     // 写：不 setState
Text::of($this->count, '计数 ')->body();             // 读：读点就在这一层
```

四档粒度，按"读点落在哪"选：

| 写法 | 重建范围 | 用在哪 |
|---|---|---|
| 页面 `build()` 里 `$cell->get()` | 整页 | 状态少、页面小；默认 |
| `Text::of($cell)` | 那一个 State（约 3 个元素） | 局部热点，低频变 |
| `Bind::of($src, $this->panel(...))` | 这一段 | 源是 `Readable`（`Cell` / `Computed` / `AsyncCommand`） |
| `Bind::on($store->label(...), $this->panel(...))` | 这一段 | Store 只导出返回值，不必为订阅改公开面 |
| `Bind::ofCtx($src, $this->panel(...))` | 这一段 | 映射里要主题色 / 语言，收第二个 `BuildContext` 参数 |
| `Each::of/on($src或读方法, $key, $item)` | 列表段 | 列表源变只重建列表；key 必填 |
| `Bind::make(fn (BuildContext $ctx): Widget => …)` | 这一段 | 读点本身要 `BuildContext`（框架内部 / 特殊场景） |
| `LiveText::of($cell)` | **零 build**，只换渲染盒 | 高频：时钟 / 进度 / 实时读数 |
| 控件参数收通道（`Table::selectionFrom($cell)`） | 控件自己的 `State` | 受控高频参数：点行选中 |
| `Computed::of(fn)` | 不自带重建，跟着依赖走 | 派生值（`clicks × 2`） |

★ **`of` 与 `on` 的分界**：拿得到 `Readable` 就用 `of`；Store 只导出返回值
（`authLabel(): string`）就用 `on`。`of` 的映射只收值、`ofCtx` 的映射收值和 ctx，
两者不能混用（AOT 按声明校验实参个数，写错是 Fatal）。映射逻辑写成具名私有方法、
用 `$this->panel(...)` 方法引用：读点只剩一行，映射还能单测。

★ **示例程序就是样板**：`examples/users` 与 `music` 按上表写，应用层不再留 `Bind::make`
手写闭包和 `$store = $this` 别名。表单的每个字段仍各自包一层 `Bind` —— 合成一个大表单会
让一个字段的输入重建整张表、当场丢焦点。

```php
// 读方法 → 具名映射：读点一行，映射可单测
Bind::on($store->query(...), $this->searchField(...));

private function searchField(string $query): Widget
{
    return TextField::make()->value($query)->onChanged($this->store->setQuery(...));
}

// 列表同理，key 必填且在 item 前
Each::on($store->visible(...), static fn (User $u): int => $u->id, $this->row(...));
```

不要倒退回旧形态：

```php
$store = $this->store;
Bind::make(static fn (BuildContext $ctx): Widget => TextField::make()
    ->value($store->query())
    ->onChanged(static fn (string $v) => $store->setQuery($v)));
```

示例台的 `Reactive` 页把这几档摆在同一页上，并给出三个计数器（整页 build / 段 build / 派生重算）。跑起来 `ticks` 飞涨而整页计数纹丝不动 —— 那就是"零重建"的证据，不必靠读代码相信。

三条契约，违反了都不报错：

- **读点即边界**：`get()` 只在 `build()` 期间订阅。在事件处理器里读什么都不订 —— 那是"看一眼当前值"；要让这个意图可读，用 `peek()`。
- **build 期禁写**：`build()` 里写格子当场报 `E-FLUSH-CYCLE`（否则活锁成每帧重建）。让动画或轮询起飞：在**输入回调**里 `markDirty()` 就够 —— 它除了标脏，还会把自己登记进动效活跃表。只有在 `build()` / `didUpdateWidget()` 这类 **settle 期**才开始动的，才要额外 `requestFrame()`：那时本帧的 tick 段已经跑过，不举手就停在起点，且不报错。
- **`LiveText` 只收 `Cell`**：高频直写的值必然是可写格子；派生值的变化频率与源一致，`Text::of(Computed)` 就够。

### 值形态还是通道形态

控件参数有两种受控写法，判据是**"变了之后谁该跟着重建"**：

| | 值形态 `->selection($value)` | 通道形态 `->selectionFrom($cell)` |
|---|---|---|
| 谁来重建 | 应用自己 `setState`，整页 | 控件自己的 `State`，只有那一棵子树 |
| 读点在哪 | 页面 `build()` 里 | 控件的 `build()` 里 |
| 适合 | 低频、变了几乎整页都要跟着变（排序换数据） | 高频、只有控件该跟着变（点行选中） |

通道形态仍然是**应用持有状态**：`onSelectionChange` 里把新值写回同一个格子，双向绑定归应用。页面上其它跟着这个值变的地方（"已选 N 项"那一行）要自己用 `Bind` 开读点 —— 页面既然不重建，不包的那一行就停在首帧的数字上。

示例台的表格页是这两种形态的对照：选中走通道（点一行只重建表格），排序走值（排序换数据，页面本来就要重排）。

### Cell 还是 Subject

**默认 `Cell`**。判据一句话：**订阅方要的是"一个字段"还是"一次事务里的几个字段"**。

| | `Cell`（默认） | `extends Subject`（基座 / 内部信号） |
|---|---|---|
| 形状 | 一字段一格，`$store->time()->get()` | 整块广播 + `notifyChanged()` |
| 读点 | `Bind` 的 builder 里读什么订什么 | 某个 `State::build()` 里直读 ⇒ 整棵重建 |
| 粒度 | 格子粒度：进度 tick 不碰表单段 | 一次广播唤醒全部订阅者，重建面看读点在哪 |
| 适合 | 界面读的绝大多数状态 | 订阅者只有一两个的控件内部信号 |

水印应用（`WatermarkStore` 十来个格子）与用户目录（`AppStore` / `SignupForm` / `UserStore` 各几格，外加一个命令）是前一种；后一种在 `examples/` 里只剩控件内部信号（下拉面板开合、远程搜索的查询）。`Subject` 本身仍被 `AsyncCommand` 这类"一个对象就是一个事件"的地方继承 —— 那是另一种用法，不是状态。

两条纪律：

- **不混用**：给每个字段写格子之后再整块 `notifyChanged()`，等于两套机制一起跑，每次都白通知一遍。
- **不为省格子合并**：把几个字段合成一个数组切片塞进同一格，会让改一个字段唤醒所有读它的段 —— 正是格子要解决的问题。

`Cell` 本身就是 `Subject` 子类，所以"业务层零 GUI 依赖"在两条路上都成立。

## 受控控件的数据流

受控控件的值是应用给的，控件只回调新值。完整一圈是：

```text
应用字段 → setState → build 把值传进 checked()/value()
   → 用户操作 → onChanged(新值) → 应用改字段 → setState → 下一帧
```

`Checkbox` / `Radio` / `Toggle` 用 `checked()` + `onChanged()`，`TextField` 用 `value()` + `onChanged()`。激活统一走 `InputRouter::activateFocusedWidget()`，控件不自持状态。这样"提交时读到的值"与"屏幕上的值"是同一份。

这是**值形态**：每次变化都 `setState`，整页重建。表格选中这类高频参数改用**通道形态**（见上文「值形态还是通道形态」），读点落在控件自己的 `State` 上。

注意 `TextField` 的输入态标脏：受控值、语义树与 `TextChanged` 事件都跟着这份值走，所以 `onChanged` 里要用 `setState()` 改字段（值住在格子里的，直接写格子，见 `SignupForm` 的 `setName()`）。只写字段不 `setState()`，依赖该值显示的部分不会更新；但仅在提交时一次性读取的草稿字段可以采用后者——先想清楚这个值有没有被显示在屏幕上。

★ 不要用属性钩子（`public string $name { get => ...; set ... }`）做这层包装，即使它让调用点看起来更短 —— 理由见裁决 C8。

## 页面状态与应用状态边界

- 页面私有、跨 build、不需要恢复：放 `State`（视图粒度、草稿、悬停）。
- 业务数据、跨页共享、别页也要读：放 `Store`，页面用 `Bind` 读它的格子（Store 若整块广播，读点就落在一个 `State` 里 —— 那是整块重建，不推荐）。
- 需要跨进程冷启动恢复（表单、导航栈、滚动位置）：走 `AppScope::restoration()` 配 `RestorableValue` / `NavigationStack`。一个 bucket 是唯一真相源，窗口几何另归 `WindowStateStore`。
- 一次性 UI 动作（弹通知、开模态、延时回调）：从 `Environment` 取，不塞进业务状态。

判断标准不是"这个字段属于哪个页面"，而是"谁在写它、谁要读它、进程重启后还要不要它"。

## 多事件源仲裁用 Machine，线性流水线用 AsyncScope

两者不是替代关系，看事件从几个方向来：

- **多事件源仲裁**（防抖、拖拽、对话框流程、远程搜索）——几个事件随时都能进来，
  只有"当前持有的那一次"的答案算数：用 `Machine` + `Seq`。`step` 是纯函数
  `(state, event, seq) → state`，只回答"变成什么"，不碰外部；`dispatch()` 应用新状态
  并返回它，调用方从状态读结果（不另设"命令"通道）。`Seq::next()` 给每次请求发 attempt 号，
  状态变体持有它，号不匹配的迟到答案在 step 里落到默认分支、什么也不做
  （attempt fence）。示例台的 `RemoteSearchStore` 是样板：快连打时只有最后一次
  查询的结果落地。
- **线性流水线**（签名 → 上传 → 轮询 → 下载这种一条道走到黑的异步链）——状态就是
  协程的指令指针，天然互斥：用 `AsyncScope::task()` 写成一段顺序的 `await`。
  它的取消靠 `AsyncCommand::abandon()` + `Future` 取消硬契约 + `await()` 的
  `guardCancelled()`，已是更强的 fence；不要把这类流程拆成 Machine 的状态变体，
  那会把线性代码拆回"回调 + 标志 + 二次守卫"。

`Machine` 的状态用 `int` 常量 + `===` 链表达，不用 enum with payload 或状态子类
（tpc 对 `switch` 出 C2440，子类是去虚化缺陷面）。"没有在途"用 `0` 而非 `null`，
避免 AOT 下 nullable 属性退化 `php::Var`。

## 相关

- [用 Widget 组合界面](./widgets.md)
- [交互与输入](./interaction.md)
- [异步数据流](./async.md)
- [数据模型](../concepts/model.md)
