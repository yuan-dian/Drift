# BuildContext

> `build()` 的入参：本次构建所处的渲染环境。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Widget` |
| 种类 | class |
| 层 | Widget |
| 源文件 | `src/Widget/BuildContext.php` |
| 公开成员 | 1（方法 1 · 属性 0 · 常量 0） |

★ 三条边界：只读（无 setter）、无业务数据（否则读值与订阅都能藏在 `$ctx`
  后面绕过 dead-subscription 判据）、无向上查找（不做 provider soup）。
★ 语境值（`EnvironmentValues`）不是业务数据：它由组合根注入、整棵子树共享、
  没有订阅语义（locale 变了由根**推**下来，不靠控件自己监听）。Store / ApiClient
  这类带订阅的东西仍走构造参数，别塞进来。
★ 响应式两条判据别混用：窗口档位用 `windowSize()`，本层可用空间用
  `LayoutBuilder` 的 `BoxConstraints`。`$width` / `$height` 是应用根的窗口约束，
  整棵树共用、档内不更新，既不是本容器空间也不该拿来做断点。

## 方法（1）

### `windowSize()`

```php
public function windowSize(): WindowSize
```

窗口档位。响应式布局的**唯一**判据（`$width` 在档内是陈旧的，别拿它做判断）。
