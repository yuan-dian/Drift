# 公开 API 面

> 说明什么算 `@api`、什么算 `@internal`，以及如何用唯一事实源生成清单、审查公开面的变化。

## 为什么要有这条线

Drift 分两层使用者：应用开发者和框架维护者。公开 API 面就是"应用开发者可以依赖什么"的边界。标成 `@api` 的是承诺稳定的公共面，可以放心调用；标成 `@internal` 的是框架实现细节，随时可能改。把这条线写清楚，应用才不会建在会动的沙子上。

这条线靠代码里的标注维护，不靠一份手写的清单文档。

## 标注的口径

只认 docblock 里的**独立标注行**，两种写法：

- 多行 docblock 中独占一行，形如 ` * @api` 或 ` * @internal`；
- 单行 docblock，形如 `/** @api ... */` 或 `/** @internal ... */`。

判断靠的是"这一行以 `*` 加 `@api` / `@internal` 开头"，或者"整个单行 docblock 以 `@api` / `@internal` 开头"。

**行内描述性提及不算标注。** 像"它本身是 `@internal` 的实现细节"这种写在句子里的字样，只是文字，不构成一条标注。按 `grep` 数字面数量会把这类提及一起算进去，得到的是错的——这正是不能手抄清单、必须用生成器的原因。

## 默认 internal

**没有标注就默认不进公共面。** 只有显式标了 `@api` 的成员才算公开；没标的、标了 `@internal` 的，都按内部处理。新增一个成员却不标注，它不会自动变成公开承诺——这是刻意的保守默认。

**唯一的继承例外：`@api` 类的 `public static function`（静态工厂）跟着类进面**。
理由不是"顺手扩大"，而是静态工厂的参数名是**唯一没有 `@deprecated` 通道**的 API 元素——
PHP 不能给参数起别名，改名即断下游的命名实参，没有中间态可走。所以
`Column::make(children:, spacing:)`、`EdgeInsets::symmetric(horizontal:, vertical:)`、
`Bind::on($read, $map)` 这些签名必须可机检，否则"参数名是承诺"这句话落不了地。

实例方法**不在**这个例外里：它们要么有独立 `@api` 行，要么仍是内部面（那条更大的
口子另议）。工厂方法自身带 `@api` / `@internal` 时以显式标注为准，继承不覆盖它。

有一条配套防线：`internal-leak` lint 规则。它的口径是：

- **类型级**：非 `Drift\` 前缀的代码引用 `@internal` 类型，默认报 error；若该类型带了 `@internal-use-allowed:` 说明，降为 warn。
- **方法级**：调用框架类的 `@internal` 方法报 warn；它绝不按方法名猜测，只解析静态可确定的接收者。

这条防线让"内部面被外部依赖"在 lint 阶段就能被发现，而不是等到公开面被破坏。

## 唯一事实源：`lint --api`

公开 API 面清单由 `php tools/lint.php --api` 生成，这是唯一事实源。它扫描 `src/`，排除 fixtures、build、`_build`、`.git`、`vendor`、`node_modules`——夹具和产物不是 API 面。

生成器的几条保证：

- 按 `@api` / `@internal` 分组、按层列出，可以直接当文档看。
- 要求 docblock 与声明紧邻；遇到无法归属到声明的标注会记成 `unmatched`，自检断言它为 0。漏解析一种声明形态会被当成错误抓出来，而不是静默少算。
- 输出里不带行号锚点，避免清单随代码挪动就失效。

composer 侧没有单独的 API 脚本，直接用 `php tools/lint.php --api`。命令入口见[命令速查](./cli.md)。

## 逐类参考（生成）

`lint --api` 的清单适合机读与审查；面向读者的逐成员说明由同一个 `ApiSurface::scan()` 渲染成 `docs/reference/api/<Class>.md`：

```bash
php tools/api-doc.php            # 打印将生成的文件与行数
php tools/api-doc.php --write    # 写入 / 刷新（多余页删除）
php tools/api-doc.php --check    # 与磁盘比对，缺文件 / 过期 / 多余即退出 1
```

首批覆盖十个核心类（`ApiReference::CORE_CLASSES`）：`Widget` / `State` / `BuildContext` / `Application` / `ThemeData` / `Table` / `TextField` / `LazyColumn` / `Text` / `Canvas`，入口见[文档总览](../README.md)。

- 生成页**不含行号、不手改**：改了 `@api` 成员的 docblock 或签名后跑 `--write`；`--check` 是 `bin/drift verify` 的 `apidoc` step。
- **成员集合仍以 `@api` 为准**：没标 `@api` 的成员（例如所在 trait 整体标 `@internal` 的链式 setter）不会出现在参考里——与 `lint --api` 同源，不另立口径。
- 排序稳定：自有成员按声明顺序在前，trait 成员按 trait 名分组在后，并标注来源 trait。

## 不要手抄快照

不要在文档里维护一份 `@api` 清单的拷贝，也不要抄某次生成的数量。原因有三：

- 清单随 `src/` 的标注变化，手抄会立刻过期；
- 按关键字数出来的字面数量包含大量描述性提及，口径本就是错的；
- 清单是**渲染**不是**基线**：机器比对用的是 `api-surface.json`（符号 => 签名），那份由命令生成、不手改。手抄 markdown 只会误导读者，而且它不会随代码更新。

需要知道当前公开面时，重新跑一次 `php tools/lint.php --api`，以那次输出为准。

## 基线：机器判定公开面变了没有

`docs/reference/api-surface.json` 是 `@api` 面的基线，记的是**符号 => 签名**。签名已归一化——一行写完与"跨行 + trailing comma"产出同一份文本，所以纯格式化不会误报。

```bash
php tools/lint.php --api-snapshot   # 重新生成基线
php tools/lint.php --api-check      # 与基线比对，有差异即退出 1
```

`--api-check` 是 `bin/drift verify` 的 `apiface` step，本地 `--fast` 与 CI 跑同一条命令。差异分三类：

| 类别 | 含义 | 处置 |
|---|---|---|
| `removed` | 符号消失 | 破坏性变更 |
| `changed` | 签名变了（参数名 / 类型 / 默认值 / 返回类型） | 破坏性变更——**改参数名也算**，PHP 8 的 named argument 会断 |
| `added` | 新增承诺 | 不破坏，但仍要更新基线 |

**任何差异都退出 1，包括 `added`。** 加一条 `@api` 该是有意识的决定，不是顺手加的；而且放行 `added` 会让基线悄悄过期，下一次真实改动时 `removed` / `changed` 的比较基准就是错的。

确认改动符合预期后跑 `--api-snapshot` 更新基线；破坏性的还要在 `CHANGELOG` 写 Breaking。

## 公开面变化怎么审查

改动公开面要当作破坏性变更对待，按下面的顺序过一遍：

1. **确认是不是真的要公开。** 新成员默认 internal；确实要给应用用，才加 `@api` 独立标注行。能用现有 `@api` 表达的就别新增。
2. **确认标注写对形式。** 独立标注行或单行 docblock；写在句子里的字样不算，别以为标了其实没标。
3. **跑机器比对。** `php tools/lint.php --api-check`——有差异会列出 `removed` / `changed` / `added` 并退出 1。
4. **跑 lint 看内部面有没有泄漏。** `php bin/drift lint`，重点看 `internal-leak` 有没有新报。
5. **按分层验证。** 公开面变化通常改的是 `src/`，按[决策表](../guides/testing.md#改什么--跑什么)选层：常规改动由 CI 的 T2 门覆盖，触发 AOT 敏感条件时本地重编译，不能只靠 dev 壳。

移除或改签名一个已有 `@api`，等于破坏对外承诺，要按发布层面的破坏性变更处理，不能只当普通重构。

0.x 预览期允许直接删改公开 API：无消费者的 API 直接删除，不发弃用通知；1.0 起公开面退场才先走弃用期，移除放在下一个 major。

## 相关

- [核心类 API 参考（生成）](./api/Widget.md)
- [命令速查](./cli.md)
- [AOT 约束与代码纪律](./aot-constraints.md)
- [协作流程](../contributing/workflow.md)
