# 状态与数据

> 先按四条写：UI 局部态住 `State`，业务字段住 `Cell`，动作走命令，异步流程按来源选 `Machine` 或 `AsyncScope`。下面的细节按需往下看。

## 先放对位置

| 手里是什么 | 放哪 | 怎么读 |
|---|---|---|
| 展开、悬停、草稿、视图粒度 | `State` | `setState()` 标脏，帧末重建这一棵子树 |
| 一个业务字段：计数、标题、进度 | `Cell` | `Bind` / `Text::of` 在读点订阅，值变只重建那一段 |
| 派生值 | `Computed` | 跟着依赖走，不自带重建 |
| 跨页共享、要恢复的数据 | `Store` + `Cell` | 页面用 `Bind` 读格子 |
| 一次性 UI 动作：通知、模态、定时器 | `Environment` | 不塞进业务状态 |

判断标准不是「这个字段属于哪个页面」，而是「谁在写它、谁要读它、进程重启后还要不要它」。业务层不必依赖 Widget：`Cell` 与 `Subject` 都在 `Drift\State\`。

## State：标脏，不是立即重画

用 `StatefulWidget` + `createState()` 的判据：值必须跨 build 活，且只影响这一棵子树。业务数据、跨页共享、需要恢复的导航栈与滚动位置归 `Store` 与 `AppScope::restoration()`。

`setState(callable)` 只标脏，不做值比较；写回同值也会重建。热路径先自己早退：

```php
if ($this->hovered === $index) {
    return;
}
$this->setState(function () use ($index): void { $this->hovered = $index; });
```

订阅在 `initState()` 里建立，`onDispose()` 登记退订；否则首帧读不到值。`didChangeFocus(bool)` 与 `didUpdateWidget(Widget)` 分别处理焦点变化与新描述。`needsBuild()` / `consumeDirty()` 供框架用，业务代码一般不直接调。

State 里排定时器用 `State::after($ms, $cb)`：随本 State 卸载自动取消（`onDispose()` 兜底），`cancelAfter($id)` 手动撤。别裸调 `$env->after()`——那条不绑生命周期，切页 / 关浮层后仍会触发，回调里的 `setState()` 会把已卸载的 Element 标脏。回调异常仍走 `RECOVERABLE`（debug 中止 / release 留痕），诊断文案带 State 类名。

两条容易踩的线：

- `get()` 只在 `build()` 期间订阅；事件处理器里读只是「看一眼当前值」，用 `peek()` 表达意图。
- `build()` 里写格子会报 `E-FLUSH-CYCLE`。输入回调里 `markDirty()` 就够；只有在 settle 期（`build()` / `didUpdateWidget()`）才开始动的动画或轮询，才要额外 `requestFrame()`。

动画别每帧 `setState`：走 `tickFrame()` / `tickFrameStamped()`，改盒上的合成槽或相位。

## Cell：读点决定重建边界

```php
private Cell $count;                                 // 声明
$this->count = Cell::of(0)->named('count');          // initState
$this->count->update(fn(int $n): int => $n + 1);     // 写：不 setState
Text::of($this->count, '计数 ')->body();             // 读：读点就在这一层
```

按读点落在哪选写法：

| 写法 | 重建范围 | 用在哪 |
|---|---|---|
| 页面 `build()` 里 `$cell->get()` | 整页 | 状态少、页面小；默认 |
| `Text::of($cell)` | 那一个 State | 局部热点，低频变 |
| `Bind::of($src, $this->panel(...))` | 这一段 | 源是 `Readable`（`Cell` / `Computed` / `AsyncCommand`） |
| `Bind::on($store->label(...), $this->panel(...))` | 这一段 | Store 只导出返回值，不必为订阅改公开面 |
| `Bind::ofCtx($src, $this->panel(...))` | 这一段 | 映射里要主题色 / 语言，收第二个 `BuildContext` |
| `Each::of/on($src, $key, $item)` | 列表段 | 列表源变只重建列表；key 必填 |
| `Bind::make(fn (BuildContext $ctx): Widget => …)` | 这一段 | 读点本身要 `BuildContext`（框架内部 / 特殊场景） |
| `LiveText::of($cell)` | 零 build，只换渲染盒 | 高频：时钟 / 进度 / 实时读数 |
| 控件参数收通道（`Table::selectionFrom($cell)`） | 控件自己的 `State` | 受控高频参数：点行选中 |
| `Computed::of(fn)` | 不自带重建，跟着依赖走 | 派生值（`clicks × 2`） |

★ 拿得到 `Readable` 就用 `of`；Store 只导出返回值（`authLabel(): string`）就用 `on`。映射写成具名私有方法、用 `$this->panel(...)` 方法引用：读点一行，映射还能单测。

```php
Bind::on($store->query(...), $this->searchField(...));

private function searchField(string $query): Widget
{
    return TextField::make()->value($query)->onChanged($this->store->setQuery(...));
}

Each::on($store->visible(...), static fn (User $u): int => $u->id, $this->row(...));
```

表单每个字段各自包一层 `Bind`；合成一个大表单会让一个字段的输入重建整张表、当场丢焦点。`examples/users` 与 `examples/music` 是样板；示例台 `Reactive` 页把整页 build / 段 build / 派生重算摆在一起，可直接看重建边界。

`LiveText` 只收 `Cell`；派生值的变化频率与源一致时，`Text::of(Computed)` 就够。

## 进阶：Subject、相等门控、值对象

`Subject` 是订阅机制的基座：`Cell` 与 `AsyncCommand` 继承它，控件内部信号（`SelectPanelSignal` 等）也用它。`notifyChanged()` 由应用手动调；`subscribeFor(object $owner, callable $handler)` 里的 `$owner` 只用于诊断，退订只有 `Subscription::cancel()`。订阅者异常隔离，通知完再报；遍历用快照，回调里退掉还没轮到的订阅者，本轮仍会收到。

业务状态不写 `Subject`。`SubjectBuilder` 那类「整块广播 + 切片订阅」已退役：读点落在 `State::build()` 里就是整棵子树重建；要更细粒度就把字段改成 `Cell`，不要在 `Subject` 上再铺一层切片。多字段必须同频变化、读方要一致快照的形态目前**没有原语**；真到非它不可时再设计组合原语，不回退整块广播。

格子 `set()` 的门控：两边都是 `Equatable` 就按值比，否则 `===`。同值 ⇒ 订阅者不被叫醒。`===` 对对象是身份比较，每次 `new` 一个内容相同的值对象会白重建；`Cell::of()->equalsBy(callable)` 可自定义比较。数组按 `===` 还比键序，多字段一致的内容请用值对象表达。

值对象想按值比，两条路选一条：实现 `Equatable::equals()`，或让 `select` 复用同一实例（值没变返回旧对象）。`StatusMessage` 实现 `Equatable`；`AsyncValue` 刻意不实现，四态要保留对象本身并用 `fold()` 分支，不要拿 `stateName()` 当分支，也不要塞进数组切片。

## 值形态还是通道形态

|  | 值形态 `->selection($value)` | 通道形态 `->selectionFrom($cell)` |
|---|---|---|
| 谁来重建 | 应用自己 `setState`，整页 | 控件自己的 `State`，只有那一棵子树 |
| 读点在哪 | 页面 `build()` 里 | 控件的 `build()` 里 |
| 适合 | 低频、变了几乎整页都要跟着变 | 高频、只有控件该跟着变 |

通道形态仍然是**应用持有状态**：`onSelectionChange` 里把新值写回同一个格子。页面上跟着这个值变的其它地方（「已选 N 项」那一行）要自己用 `Bind` 开读点，否则停在首帧数字。示例台表格页：选中走通道，排序走值。

`Cell` 与 `extends Subject` 的取舍：默认 `Cell`（一字段一格、读点即订阅、业务状态）；`Subject` 留给订阅者只有一两个的控件内部信号。不要给每个字段写格子之后再整块 `notifyChanged()`，也不要为省格子把几个字段合成一个数组切片。

## 受控控件

控件显示什么由应用给的值决定，点击只回调**新值**，控件不持有第二份真相：

```text
应用字段 → setState → build 把值传进 checked()/value()
   → 用户操作 → onChanged(新值) → 应用改字段 → setState → 下一帧
```

`Checkbox` / `Radio` / `Toggle` 用 `checked()` + `onChanged()`（单选还有 `value()` / `group()`），`TextField` 用 `value()` + `onChanged()`。激活统一走 `InputRouter::activateFocusedWidget()`。`onChanged` 里要用 `setState()` 改字段，值住在格子里的直接写格子；只写字段不标脏，显示该值的地方不会更新。

受控纪律换来的是「提交时读到的值」与「屏幕上的值」同一份。不要用属性钩子包这一层。

## 多事件源与线性流水线

| 形态 | 用什么 | 判据 |
|---|---|---|
| 多事件源仲裁：防抖、拖拽、对话框、远程搜索 | `Machine` + `Seq` | 只有「当前持有的那一次」算数；`step` 是纯函数，`Seq::next()` 发 attempt 号挡迟到答案 |
| 线性流水线：签名 → 上传 → 轮询 → 下载 | `AsyncScope::task()` + `Future` | 状态就是协程指令指针，天然互斥；取消走 `AsyncCommand::abandon()` 与 `guardCancelled()` |

不要把线性流程拆成 Machine 的状态变体，那会退回「回调 + 标志 + 二次守卫」。`Machine` 的状态用 `int` 常量 + `===` 链，不用 enum with payload 或状态子类；「没有在途」用 `0` 而非 `null`，避免 AOT 下 nullable 属性退化成 `php::Var`。

## 相关

- [用 Widget 组合界面](./widgets.md)
- [交互与输入](./interaction.md)
- [异步数据流](./async.md)
- [数据模型](../concepts/model.md)
