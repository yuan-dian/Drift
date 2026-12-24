# Table

> 表格的**声明入口**：列定义 + 数据源（数组行 / `TableModel`）+ 行为回调。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Widget\Table` |
| 种类 | class |
| 层 | Widget |
| 源文件 | `src/Widget/Table/Table.php` |
| 公开成员 | 2（方法 2 · 属性 0 · 常量 0） |

布局、几何、交互与渲染分层在 `TableState` / `TableGeometry` / `TableBuilder`；
本类只收集声明并由 `TableState` 封存成 `TableSpec` 快照。数据变更靠"重建 +
按绝对序号 diff"，与总行数无关。

★ 行 Element 滚出窗口即被回收 ⇒ 编辑草稿必须住在 `TableState`（不随行回收）。

## 方法（2）

### `make()`

```php
public static function make(array $columns, array|TableModel $rows): self
```

唯一入口：列定义 + 行数据（其余走链式）。

`$rows` 收 `list<mixed>`（配合 `keyField()`）或 `TableModel`（自定义数据源）。
★ 数组行用 `ArrayTableModel` 包：行身份 / 取行统一走模型接口，
  `TableSpec` 因此只持一个模型对象，不再持 `rows` 数组 + `keyOf` 闭包。

★ 列对象会被 clone：调用方可能在 `make()` 之后继续改它或复用于第二张表，
  不快照的话挂载后的表会跟着列对象变，且不报错。

| 参数 | 类型 | 说明 |
|---|---|---|
| `$columns` | `list<TableColumn>` |  |
| `$rows` | `array<int, mixed>\|TableModel` |  |

### `tsvToHtml()`

```php
public static function tsvToHtml(string $tsv): string
```

选区 TSV ⇒ HTML 片段（`<table>`）—— 与 `onCopy`/`onCut` 的 TSV 配对，写多格式剪贴板用。

★ 只从 TSV 反推网格：TSV 没有列头 / 列类型 ⇒ 全是 `<td>`（不猜 `<th>`）。
  要表头由应用按自己的列定义拼；本函数给"贴进 Excel / Word / 浏览器能识成表"的通用形态。
