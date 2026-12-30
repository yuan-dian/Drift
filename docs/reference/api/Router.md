# Router

> 路由栈：导航状态的唯一持有者（当前路由 + 历史 + 守卫）。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Routing` |
| 种类 | class |
| 层 | Routing |
| 源文件 | `src/Routing/Router.php` |
| 公开成员 | 15（方法 15 · 属性 0 · 常量 0） |

与 `RouteTable` 分工：表是静态声明（路由类 → 工厂），本类管「现在在哪、
怎么返回、参数是什么」。实现 `Readable`：`get()` 在 build 期读 = 订阅；
`current()` 用 `peek()` 不订阅。

栈项是 `Route` 值对象（含参数）——`toArray()` / `fromArray()` 负责窗口存档
与冷启动恢复；`fromArray()` 按 `Route::kind()` 查调用方给的解码器表（默认只认
`NamedRoute`），不做动态类名反射，保持可达性分析静态可见。解码失败写一条
degraded 诊断并回落 `$home`。

当前路由的格子按 `key()` 判等：`replace()` 成同一路由不通知订阅者。

## 方法（15）

### `fromArray()`

```php
public static function fromArray(array $state, ?Route $home = null, ?\Closure $onChange = null, ?array $codecs = null): self
```

从存档恢复。非法存档一律回到 `$home`（外部文件不应让启动失败）；
遇未知 `kind` 或解码失败写 degraded 诊断，方便定位应用漏注册的解码器。

| 参数 | 类型 | 说明 |
|---|---|---|
| `$state` | `array<string, mixed>` |  |
| `$codecs` | `null\|array<string, \Closure(array<string, mixed>): ?Route>` |  |

### `current()`

```php
public function current(): ?Route
```

当前路由（不订阅）。

### `get()`

```php
public function get(): ?Route
```

`Readable`：build 期读 = 订阅；帧外读只是取值。

### `stack()`

```php
public function stack(): array
```

**返回** `list<Route>`

### `index()`

```php
public function index(): int
```

### `canPop()`

```php
public function canPop(): bool
```

### `canGoForward()`

```php
public function canGoForward(): bool
```

### `lastAction()`

```php
public function lastAction(): ?NavigationAction
```

最近一次成功导航的动作（转场方向等用途）；冷启动恢复 / 初始为 null。

### `push()`

```php
public function push(Route $route): bool
```

入栈：新路由截断前进历史（浏览器语义）。重复入栈同一路由不拦截（应用层决定是否短路）。

### `pop()`

```php
public function pop(): bool
```

返回上一页。守卫拒绝 / 已在栈底 ⇒ false；守卫可把落点重定向为别的路由。

### `forward()`

```php
public function forward(): bool
```

前进（浏览器语义）。

### `replace()`

```php
public function replace(Route $route): bool
```

替换栈顶并截断前进历史（顶级导航切换）。空栈上调用等价于 `reset()`。

### `reset()`

```php
public function reset(Route $route): bool
```

清栈并以给定路由作为新栈底（登录后回首页等）。

### `guard()`

```php
public function guard(\Closure $guard): self
```

加一个守卫：收到目标路由、来源路由（栈空为 null）与动作类型；
返回放行的路由（可重定向）或 `null` 拦下。

### `toArray()`

```php
public function toArray(): array
```

**返回** `array<string, mixed>`
