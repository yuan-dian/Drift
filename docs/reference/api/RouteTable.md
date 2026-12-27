# RouteTable

> 路由表：**数据**，不是控件（§12.1 第 7 条）。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Routing` |
| 种类 | class |
| 层 | Routing |
| 源文件 | `src/Routing/RouteTable.php` |
| 公开成员 | 9（方法 9 · 属性 0 · 常量 0） |

两种登记方式，对应两类路由身份：
 · `route($routeClass, $factory)` —— 按路由值对象类（带参数，如 `UserDetailRoute`）；
   工厂收到该路由对象，参数强类型。
 · `named($id, $factory)` —— `NamedRoute` 的便捷入口（顶级页 / 无参数切换）。

★ 值是**闭包工厂**而不是页面实例：路由表是数据，不该绑死在一棵具体树上。
  工厂在首次进入时调一次，之后由 `PageHostState` 按 `$route->key()` 缓存实例 ——
  切页不再重造，`State` 才保得住；同一路由不同参数 = 不同 key = 不同实例。

## 方法（9）

### `make()`

```php
public static function make(): self
```

### `route()`

```php
public function route(string $routeClass, callable $factory): self
```

按路由值对象类注册（带参数路由）。

| 参数 | 类型 | 说明 |
|---|---|---|
| `$routeClass` | `string` | `Route` 实现类名 |

### `named()`

```php
public function named(string $id, callable $factory): self
```

注册一条无参数页名路由（`NamedRoute` 便捷入口）。

### `navItems()`

```php
public function navItems(array $items, array $pageFactories = []): self
```

用页面声明的 `NavItem` 清单装配顶级页路由（`NamedRoute`）。
工厂统一做 `Page::host()` 包装；需要注入依赖的页由组合根按页面类覆写工厂。

| 参数 | 类型 | 说明 |
|---|---|---|
| `$items` | `list<NavItem>` | 导航条目（id 唯一，否则重复注册报错） |
| `$pageFactories` | `array<class-string, \Closure(): Widget\|Page>` | 页面类 → 覆写工厂 |

### `build()`

```php
public function build(Route|string $route): ?Widget
```

造一页。未命中 ⇒ `null`（开放域 ⇒ 由调用方的 `default` 分支处理）。

### `has()`

```php
public function has(Route|string $route): bool
```

### `namedIds()`

```php
public function namedIds(): array
```

已注册的具名路由（`NamedRoute` 的 id），按注册顺序。

**返回** `list<string>`

### `routeClasses()`

```php
public function routeClasses(): array
```

已注册的参数路由类名，按注册顺序。

**返回** `list<string>`

### `names()`

```php
public function names(): array
```

两张注册表的合集（先具名后路由类）—— devtools 列举 + "死路由"检查的静态输入。

**返回** `list<string>`
