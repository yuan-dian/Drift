# Text

> 文本控件。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Widget` |
| 种类 | class |
| 层 | Widget |
| 源文件 | `src/Widget/Text.php` |
| 公开成员 | 2（方法 2 · 属性 0 · 常量 0） |

★ 文档只教链式一种（构造器虽在，避免双表面分叉）；链式由 `TextStyleSetters` 提供。
★ 角色 / 基线 / 逐轴覆盖收在一份 `TextStyleSpec` 里，"没设"一律是 `null`：
  `size()` / `bold()` 优先于 `role()`，但**只在自己被设过时才覆盖**。

## 方法（2）

### `make()`

```php
public static function make(string $content): self
```

唯一入口 —— 只吃必填项

### `of()`

```php
public static function of(Readable $source, string $prefix = '', string $suffix = ''): ReactiveText
```

内容来自 `Readable` 的版本：读点落在文本自身，不必写 `Bind` 的 builder 闭包。
返回 `ReactiveText`（借一个 State 承载订阅），运行期产出普通 `Text` 子树。
