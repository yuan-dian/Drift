# PageHost

> **容器控件**：跟着一个 `Readable` 的页名，换页 = 旧页 `Offstage` 化而非卸载（§12.1 第 7 条）。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Routing` |
| 种类 | class |
| 层 | Routing |
| 源文件 | `src/Routing/PageHost.php` |
| 公开成员 | 9（方法 9 · 属性 0 · 常量 0） |

**懒挂载**：未访问的页不构造也不挂载（工厂首次进入才调），首帧只付当前页的
  成本；访问过的页留在 `Offstage` 里保活，切走再切回 `State` 原样还在。
  给 `from()` 传 `Router` 时：`NamedRoute` 仍全量保活，带参数路由只保留仍在
  导航栈里的页（弹出的页随下次重建卸载 dispose，避免参数路由缓存无界增长）。

与 `RouteTable` 的分工：表是**数据**（路由身份 → 工厂，可枚举、可单测）；
本类是**容器**（持当前页 Element，决定保活）。简单应用在 `Root` 里直接
`match` 即可 —— 那是同一件事的最简形态，不需要这个概念。

```php
PageHost::make()
    ->from($router)              // Router / Cell / Computed，读它 = 订它
    ->table($routeTable)
```

**路由来源收成一个 `Readable`**：`build()` 期读一次源即订阅，相等门控交给格子，
  不再手写订阅与同值比较。
也可**直接从父级传**（`current()` / `route()`）：纯 UI 态切换不必造格子；页面实例缓存仍在 State 里。

**未命中的页名原样保留**：什么都不显示，而不是崩。兜底页是应用自己的决定
  （再 route 一个名字叫 '404' 的就是了）—— 框架替它选页面就是替它做了一个产品决定。

## 方法（9）

### `make()`

```php
public static function make(): self
```

### `from()`

```php
public function from(Readable $source): self
```

页名的通道：`Cell` / `Computed` 都行（读它 = 订它）。

收 `Readable` 而不是 `Subject` + `select`：派生页名（"登录了就显示 A"）
  用 `Computed::of()` 表达，不必让本类再认识切片函数。

### `table()`

```php
public function table(RouteTable $table): self
```

### `current()`

```php
public function current(string $page): self
```

直接给当前页名：页切换是纯 UI 态时不必造格子。

与 `from()` 二选一；同时给定时本方法优先。

### `route()`

```php
public function route(Route $route): self
```

直接给当前路由（含参数的值对象）：与 `current()` 二选一，本方法优先。

### `expanded()`

```php
public function expanded(bool $value = true): self
```

每页是否撑满内容区高度。嵌在固定高度的 Row/Column 里时必须开，
否则页根 `ScrollView` 量到的是全部内容高，外层滚不动。

### `transition()`

```php
public function transition(float $durationMs = 220.0): self
```

切页转场：新旧两页叠放交叉淡化，时长 `$durationMs`（`0` = 关闭，默认关）。

关闭时换页是**瞬时**的：旧页立刻 `Offstage` 化，新页直接出现。开启后两页
共存一段时间 —— 旧页仍绘制、但已 `inert()`（不接指针、不进焦点与语义），
收口才隐藏。

**默认关**：换页要不要过渡是产品决定，不是框架决定；且关掉时结构少一层
  `Opacity`（每页一个代理盒），不用的应用一分钱不付。
曲线固定 `easeInOutCubic`，不给选：两页各跑一条 `0..1`、旧页反向，只有
  **中心对称**的曲线（`f(s) + f(1-s) === 1`）才能让两者之和恒为 1；换别的
  会让整块画面在转场中途整体变亮或变暗，而那种闪变没人会归因到曲线。
转场中再切页是安全的：每页一个控制器、各自朝自己的目标跑，打断只是
  多起一段，不存在"全局进度被谁接管"的问题。

### `transitionEffect()`

```php
public function transitionEffect(PageTransition $effect): self
```

切页转场的合成效果：默认 `fade` 交叉淡化；`PageTransition::scale()` 叠加缩放、
`PageTransition::slide()` 按 `Router::lastAction()` 方向叠加平移。需先
`transition($durationMs)` 给时长才生效（`0` = 关闭）。

### `guard()`

```php
public function guard(bool $value = true): self
```

路由页面是否默认套错误边界：默认开，一页崩只换该页占位，窗口与兄弟页继续。

关掉它得到的是**严格模式**：页面构造 / build / 渲染异常照旧冒到帧循环
  走 Fatal 序列，适合 CI 与开发期把页面错误当硬失败。开关只决定"包不包"，
  不改 `Frame` 对无边界异常的策略（G2）。
