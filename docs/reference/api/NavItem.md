# NavItem

> 顶级导航条目：导航身份（id / title / icon）+ 可选默认页面工厂。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Routing` |
| 种类 | class |
| 层 | Routing |
| 源文件 | `src/Routing/NavItem.php` |
| 公开成员 | 1（方法 1 · 属性 0 · 常量 0） |

与路由身份分开：侧栏 / 抽屉的导航条目只有顶级页才有；带参数的详情页
只有 `Route`，不产生导航条目。
页面构造器需要注入依赖时 `$build` 可传 `null`，由组合根的 `pageFactories`
按 `pageClass` 提供工厂（漏提供由 `RouteTable::navItems()` 报错，而不是留一个
调不通的 `new self()` 死闭包）。

## 方法（1）

### `route()`

```php
public function route(): NamedRoute
```

对应的顶级路由身份。
