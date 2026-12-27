# Route

> 路由身份：值对象（类型 + 参数）。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Routing` |
| 种类 | interface |
| 层 | Routing |
| 源文件 | `src/Routing/Route.php` |
| 公开成员 | 4（方法 4 · 属性 0 · 常量 0） |

★ 页面缓存 / 保活 / 存档恢复都以 `key()` 为准：必须含参数且全局唯一，
  同一路由不同参数 = 不同页面实例。
★ `toArray()` / `fromArray()` 是窗口存档与冷启动恢复的口径：`toArray()`
  必须带 `'kind' => static::kind()`，`Router::fromArray()` 按 `kind` 找解码器。

## 方法（4）

### `kind()`

```php
public static function kind(): string
```

存档类型标签（同类型路由共用一个值，如 `'user'`）。

### `key()`

```php
public function key(): string
```

缓存 / 保活 / 存档恢复身份（必须含参数）。

### `toArray()`

```php
public function toArray(): array
```

**返回** `array<string, mixed>`

### `fromArray()`

```php
public static function fromArray(array $data): static
```

| 参数 | 类型 | 说明 |
|---|---|---|
| `$data` | `array<string, mixed>` |  |
