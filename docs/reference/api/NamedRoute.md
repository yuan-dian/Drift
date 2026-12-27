# NamedRoute

> 无参数页名路由：顶级导航与简单页面切换的默认身份。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Routing` |
| 种类 | class |
| 层 | Routing |
| 源文件 | `src/Routing/NamedRoute.php` |
| 公开成员 | 4（方法 4 · 属性 0 · 常量 0） |

## 方法（4）

### `kind()`

```php
public static function kind(): string
```

### `key()`

```php
public function key(): string
```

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
