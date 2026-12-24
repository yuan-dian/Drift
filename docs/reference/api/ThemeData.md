# ThemeData

> 一份解析完成的主题。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Theme` |
| 种类 | class |
| 层 | Theme |
| 源文件 | `src/Theme/ThemeData.php` |
| 公开成员 | 4（方法 4 · 属性 0 · 常量 0） |

`color()` / `metric()` 是一次表查找，不向上遍历 —— 控件拿到的是解析后的值。
显式样式与 token 的优先级只在这里解析一次，下游只读值。

## 方法（4）

### `light()`

```php
public static function light(): self
```

### `dark()`

```php
public static function dark(): self
```

### `forSystem()`

```php
public static function forSystem(SystemTheme $theme): self
```

### `forAppearance()`

```php
public static function forAppearance(SystemAppearance $appearance): self
```

按一次系统外观快照解析主题。

HC 时优先用 `SystemAppearance` 的用户系统色（Win32 `GetSysColor()`），框架的
`withHighContrast()` 配色只作兜底。HC 不塞进 `dark` —— 独立标志，控件据此收敛装饰。
