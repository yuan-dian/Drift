# State

> `StatefulWidget` 的纯 UI 态：只持"影响这一棵子树、必须跨 build 活"的东西； 业务数据、跨页共享、被虚拟化回收容器的滚动位置应判据赶去 Store。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Widget` |
| 种类 | class |
| 层 | Widget |
| 源文件 | `src/Widget/State.php` |
| 公开成员 | 18（方法 18 · 属性 0 · 常量 0） |

★ 跨节点记账（`pendingDirty` / `markedCount` / `rebuiltCount` / `mountedThisFrame`
  / `frameWantedCount`）**不住本类**，都住 `Pipeline`，一个应用一份。

## 方法（18）

### `widget()`

```php
public function widget(): Widget
```

### `setState()`

```php
public function setState(callable $change): void
```

改纯 UI 态。

只标脏，不立即重建：统一重建发生在帧末 flush，连点十次只重建一次。
不比较值：`setState()` 收的是"改字段"的闭包，框架必须假定变了；
"设同值不重建"的门控写在调用点（比较放在闭包外）。

### `markDirty()`

```php
public function markDirty(): void
```

只标脏、不改值。与 `setState()` 同一条时间线：重建发生在帧末 settle 段，
连标十次只重建一次；已经脏就直接返回，不重复计数。

### `tickFrame()`

```php
public function tickFrame(float $timestampMs): bool
```

每帧推进动画 —— 默认"这一帧不动"。

由 `Application::frame()` 在 settle 之前遍历树调用，内部 `setState()` 由紧随
的 settle 段消费，同一帧生效。返回 `true` = 还要下一帧，帧末 `continueFrame()`
据此记 `scheduleNextFrame()`；动画跑完（或卸载）就没人返回 true，欠账清零、
帧时钟停摆，无需谁记得 stop()。

| 参数 | 类型 | 说明 |
|---|---|---|
| `$timestampMs` | `float` | 注入的帧时间戳（不读环境时钟） |

**返回** `bool` — 还要下一帧吗

### `tickFrameStamped()`

```php
public function tickFrameStamped(float $timestampMs, int $serial): bool
```

帧时钟每帧"要不要下一帧"遍历的入口（@internal）。

同帧幂等：本帧已 `tickFrame()` 过的状态重跑一遍时不再推进，否则既有状态
一帧被推进两次、动画快进一帧。

**返回** `bool` — 这一遍是否真的推进了（= 还要下一帧）

### `initState()`

```php
public function initState(): void
```

挂载时调一次。订阅只在这里做：在 `build()` 里订阅会让订阅数随重建增长，
`watch()` 因此只在 `initializing` 期间放行，build 期订阅 ⇒ Fatal。

### `onActivate()`

```php
public function onActivate(): void
```

首次进入**可见树**时跑一次：挂载即可见，或 Offstage 从隐藏转可见。

★ 与 `initState()` 的差别：常驻容器（TabView 等）首帧就把全部子页 mount 完，
  `initState()` 因此不等于"用户进过这一页"；PageHost 则懒挂载（首次进入才
  构造与 mount）。首次取数、注册日志槽这类"进页面才开始"的副作用放这里：
  无论宿主容器是否懒挂载，它都只在该页首次可见时跑一次。

### `didChangeFocus()`

```php
public function didChangeFocus(bool $focused): void
```

焦点进入 / 离开本控件时（`FocusManager::enter/leave` 调）。默认空：
绝大多数 State 不关心焦点，覆写即可。焦点态必须跨重建存活，`State` 是
唯一生命期与 Element 对齐的对象。

### `asyncCommand()`

```php
public function asyncCommand(\Closure $task, ?\Closure $combine = null): AsyncCommand
```

命令创建 + 绑定，页面侧唯一的造命令入口。必须在 `initState()` 里调
（内部走 `watch()`，订阅只允许在那里）。

生命周期由框架收，不由页面收：`dispose()` 可覆写，命令在 `unmount()`
时由 `self::dropDisposers()` 统一停掉。

"住页面还是住 Store"判据：离开这个页面之后，这个请求还该跑完吗？该 ⇒
住 `Store`（生命周期 = 应用）；不该 ⇒ 住页面（本方法）。选错不会报错。

### `watch()`

```php
public function watch(Subject $subject, callable $handler): Subscription
```

订阅一个 `Subject`，并登记进清理袋。

### `onDispose()`

```php
public function onDispose(callable $cleanup): int
```

登记一条卸载时必跑的清理，返回 id（供 `self::replaceDisposer()` 替换）。

★ 兜底在框架侧 `unmount()`，不依赖用户覆写 `dispose()` 记得 `parent::`。

### `after()`

```php
public function after(int $milliseconds, \Closure $callback): int
```

排一个延时回调，**随本 State 卸载自动取消**（`onDispose` 兜底）。

★ 别经 `$env->after()` 裸调：那条不绑生命周期，切页 / 关浮层后仍会触发，
  回调里 `setState()` 会把已卸载的 Element 标脏，还记到当前活跃管线头上。
★ 回调异常仍走帧循环 `RECOVERABLE` 出口（debug 中止 / release 留痕继续），
  诊断文案带本 State 类名用于归属（A295 口径不变）。

| 参数 | 类型 | 说明 |
|---|---|---|
| `$milliseconds` | `int` | 延时（毫秒；负数按 0 处理） |

**返回** `int` — 定时器 id（`cancelAfter()` 用；0 = 未排入：未挂载 / 无定时器宿主）

### `cancelAfter()`

```php
public function cancelAfter(int $id): void
```

撤销本 State 排下的定时器（已触发 / id 不存在 ⇒ 无事发生，幂等）。

### `needsBuild()`

```php
public function needsBuild(): bool
```

### `requestFrame()`

```php
public function requestFrame(): void
```

声明"**我还要下一帧**"（隐式动画在 `didUpdateWidget()` / `build()` 里起飞时用）。

必须调的情况：动画**在 settle 期间**才开始。那时 `tickAnimations()` 已跑过、
目标还是旧的 ⇒ 帧时钟落闸 ⇒ 动画停在起点，且不报错（点「淡入」一动不动）。
不用调的情况：动画在**输入回调**里起飞，那种路径本来就会跑一帧。

### `handleCommand()`

```php
public function handleCommand(string $name, CommandArg $arg): bool
```

冒泡链：本控件接到了命令。

**返回** `bool` — true = "我处理了，停止冒泡"；false = "不是我管，继续往上" 默认 false：不接是常态，做成抽象会让每个 State 都白写一遍 `return false`。

### `dispose()`

```php
public function dispose(): void
```

被回收：虚拟化滚出视口 / 条件分支不渲染 ⇒ 卸载前调。

★ 清理外部资源优先用 `self::onDispose()`（框架侧兜底，不必记得
  `parent::dispose()`）；本钩子留给"卸载时算点什么"的逻辑。

### `build()`

```php
public function build(BuildContext $ctx): Widget
```

描述子层。

默认实现只为"直接产盒"的控件存在：它们的 `build()` 不会被调用。
默认实现而非抽象：PHP/AOT 无法表达"`build()` 与 `createRenderObjectFromState()`
二选一必填"（无反射）。返回零尺寸而非抛异常：遗漏 override 无害，真出错是
"控件不显示"不是崩溃。
