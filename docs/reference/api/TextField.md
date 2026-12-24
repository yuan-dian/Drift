# TextField

> 单行输入框。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Widget` |
| 种类 | class |
| 层 | Widget |
| 源文件 | `src/Widget/TextField.php` |
| 公开成员 | 1（方法 1 · 属性 0 · 常量 0） |

★ 受控：`value()` 是唯一文本来源，`onChanged()` 是唯一写回出口；
  不提供控制器对象。
★ 它自己不是盒：有编辑态 ⇒ `StatefulWidget`，而 `StatefulWidget` 不产盒。
  盒由 `TextFieldBox` 造、渲染态由 `TextFieldState` 持。
★ 剪贴板与指针框选由 `Application` 的编辑命令环处理 —— `State` 拿不到平台，
  环在加速键之前，门控不满足整族回落（没有剪贴板时它们不是死键）。

## 方法（1）

### `make()`

```php
public static function make(): self
```

唯一入口 —— 必填项由链式给
