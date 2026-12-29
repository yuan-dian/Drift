# Drift 文档

> 按"你要做什么"组织，不按目录分区。这里只回答"去哪看"；每页只描述现在是什么、怎么做或为什么。开发过程与失效判断进[变更日志](../CHANGELOG.md)和[裁决索引](decisions/README.md)。网页入口见[文档站](../docs-site/index.html)（深色顶栏 + 紫色主视觉，带文档检索）。

## 四条路径：按你的目的进

第一次来的推荐顺序：[框架概览](start/overview.md) → [5 分钟上手](start/first-5-minutes.md) → [应用解剖](start/app-anatomy.md)；要装工具链或编独立 exe，再读[快速开始](start/quickstart.md)与[环境搭建](contributing/setup.md)。之后按目的直接跳。

| 你是来… | 从这里开始 |
|---|---|
| **跑起来**：第一次接触，想看到窗口 | [5 分钟上手](start/first-5-minutes.md) · [应用解剖](start/app-anatomy.md) · [四段教程](../examples/README.md)（`examples/tutorial/`：hello / 计数器 / 浮层 / 异步） |
| **做判断**：评估能不能用、边界在哪 | [框架概览](start/overview.md) · [平台端口](guides/platform-ports.md) |
| **解决问题**：出了错、界面不对 | [调试器上手](guides/debug-walkthrough.md) · [诊断体系](guides/debugging.md) |
| **深入实现**：想知道为什么这样设计 | [心智模型](concepts/model.md) · [裁决索引](decisions/README.md) |

四条路径只是入口，下面按任务查完整索引。

## 写业务：按任务查

### 界面

| 你要做的事 | 去哪 |
|---|---|
| 按任务抄一段能跑的代码（表单 / 列表 / 浮层 / 进度 / 无障碍 / 主题） | [任务配方](guides/recipes.md) |
| 组合界面、写有状态控件、理解受控语义 | [Widget 与状态](guides/widgets.md) |
| 做多页应用：导航栈、带参数路由、守卫、存档恢复与导航清单 | [路由与导航](guides/routing.md) |
| 排布元素、处理溢出与滚动、写自己的 RenderBox | [布局](guides/layout.md) |
| 写文本、用主题 token、处理字体与中文字符 | [文本与主题](guides/text-and-theme.md) |
| 接键盘、指针、手势、焦点与浮层 | [交互](guides/interaction.md) |
| 扩展控件：组合还是自绘、怎么接线 | [自定义控件](guides/custom-widgets.md) |
| 建语义树、接三端无障碍桥（Win32 UIA / macOS NSAccessibility / X11 AT-SPI） | [语义与无障碍](guides/semantics.md) |

### 数据与异步

| 你要做的事 | 去哪 |
|---|---|
| 用 `Bind::of/on` 与 `Each::of/on` 收窄重建粒度、管好页面状态 | [状态与数据](guides/state-and-data.md) |
| 注册命令、让控件事件走冒泡链 | [命令](guides/commands.md) |
| 写后台任务、处理取消、失败与进度 | [异步开发](guides/async.md) |
| 给图片喂本地或网络地址、理解缓存与降级 | [异步资源](guides/async-assets.md) |

### 平台与工程

| 你要做的事 | 去哪 |
|---|---|
| 用平台端口、处理多窗口、DPI、IME 与 ABI | [平台与窗口](guides/platform-ports.md) |
| 写托盘常驻 / 零窗口后台应用（菜单、退出、事件归属） | [后台应用](guides/background-app.md) |
| 重建边界、虚拟化、损伤区与帧时量具 | [性能与优化](guides/performance.md) |
| 获取 Skia/字体包、管版本、发版 | [依赖与发布](guides/dependencies-and-release.md) |
| 装环境、配工具链 | [环境搭建](contributing/setup.md) |

## 出问题：按症状查

调试相关页先分清职责：概念看[调试模型](concepts/debug-model.md)（一帧怎么被记下来、如何查询回放）与[证据模型](concepts/evidence-model.md)（证据形态、投影与消费者）；能力现状看[调试器成熟度路线](concepts/debugger-roadmap.md)；动手操作看[调试器上手](guides/debug-walkthrough.md)；错误码与退化日志看[诊断体系与静默坑](guides/debugging.md)。

| 症状 | 去哪 |
|---|---|
| 画面不对，想知道哪一帧、哪个节点导致的 | [调试器上手](guides/debug-walkthrough.md)——5 分钟从简报定位到节点 |
| 像素、几何叠加、网络泳道要看画面 | [浏览器里的真机视面](guides/debug-web.md) |
| 静默失败、错误码看不懂、日志退化 | [调试](guides/debugging.md) |
| 构建卡住：真卡 / 假卡 / 孤儿进程 | [构建卡住怎么办](guides/build-troubleshooting.md) |
| 改完不知道该跑哪层验证 | [测试与验证](guides/testing.md) |
| 命令参数、退出码、调试出口清单 | [命令速查](reference/cli.md) |
| AOT 编译期报错、编码纪律 | [AOT 约束](reference/aot-constraints.md) |
| 错误分级、`[DX]` 退化、异步 Failure 码 | [诊断](reference/diagnostics.md) |

## 深入机制：理解为什么这样设计

这几页解释机制，不是使用说明。先看前三页，遇到具体问题再回到上面按任务查。

| 你想搞懂 | 去哪 |
|---|---|
| 三棵树、身份、写即标脏、组合根、依赖方向 | [心智模型](concepts/model.md) |
| 一帧的阶段、时钟、事件回贴、跳帧与多窗口 | [帧管线](concepts/frame-pipeline.md) |
| 约束布局、Canvas op 流、三后端、确定性与文本栈 | [渲染模型](concepts/rendering.md) |
| 后端选型、GPU 档与文本栈的终态 / 现状 | [渲染后端路线](concepts/render-backend-roadmap.md) |
| 一帧为什么变成这样、因果怎么记、调试器边界在哪 | [调试模型](concepts/debug-model.md) |
| 记录怎么变成可追问、可复算、可携带的证据 | [证据模型](concepts/evidence-model.md) |

## 查阅与项目治理

| 主题 | 去哪 |
|---|---|
| 升级：Breaking 的 before/after 改法 | [升级指南](start/migration.md) |
| `@api` / `@internal` 口径与公开面审查 | [API 面](reference/api-surface.md) |
| 术语速查：Widget / Element / Cell / 语义 IR 等 | [术语表](reference/glossary.md) |
| 现行裁决与失效条件；新结论按主题登记 | [裁决索引](decisions/README.md) · [架构与表达](decisions/architecture.md) · [编译器与代码纪律](decisions/compiler.md) · [异步与资源](decisions/async.md) · [平台与能力](decisions/platform.md) · [工程与知识](decisions/engineering.md) |
| 调试器还差什么、按什么顺序补 | [调试器成熟度路线](concepts/debugger-roadmap.md) |
| 提交、验证与发布纪律 | [协作流程](contributing/workflow.md) |
| 示例、教程、控件图鉴与完整业务的定位 | [`examples/` 示例总览](../examples/README.md) |
| 量具与开发壳 | [`dev/`](../dev/README.md) |

### 核心类 API 参考（生成）

逐成员的签名、参数与说明，由 `php tools/api-doc.php --write` 从源码 `@api` 标注生成，勿手改；口径与审查流程见[公开 API 面](reference/api-surface.md)。

| 类 | 是什么 |
|---|---|
| [Widget](reference/api/Widget.md) | 控件根基类：链式修饰、交互、焦点与语义 |
| [State](reference/api/State.md) | `StatefulWidget` 的纯 UI 态：只标脏、帧末统一重建 |
| [BuildContext](reference/api/BuildContext.md) | `build()` 的入参：本次构建的渲染环境 |
| [Application](reference/api/Application.md) | 应用声明与公共门面：`buildRoot()` / `title()` / `commands()` |
| [ThemeData](reference/api/ThemeData.md) | 一份解析完成的主题：颜色、排版与间距 token |
| [Table](reference/api/Table.md) | 表格声明入口：列定义 + 数据源 + 行为回调 |
| [TextField](reference/api/TextField.md) | 单行输入框 |
| [LazyColumn](reference/api/LazyColumn.md) | 按视口造子层的纵向虚拟化列表 |
| [Text](reference/api/Text.md) | 文本控件：内容来自字面量或 `Readable` |
| [Canvas](reference/api/Canvas.md) | 绘制目标：Skia / 软光栅 / 录制三种实现 |
| [Router](reference/api/Router.md) | 路由栈：当前路由、历史、守卫（目标/来源/动作）与存档恢复 |
| [Route](reference/api/Route.md) | 路由值对象契约：`kind()` / `key()` / 序列化恢复 |
| [NamedRoute](reference/api/NamedRoute.md) | 无参数页名路由（顶级页 / 导航栈） |
| [RouteTable](reference/api/RouteTable.md) | 路由表：具名页 / 强类型带参路由工厂与 `NavItem` 装配 |
| [NavItem](reference/api/NavItem.md) | 顶级页导航条目：id / 标题 / 图标 / 页面类 / 可选默认工厂 |
| [PageHost](reference/api/PageHost.md) | 页面容器：懒挂载、`Offstage` 保活、参数路由随栈裁剪与转场 |

## 维护纪律

1. **一页一主题**：新增主题先加导航，再写页面；不写跨主题的大杂烩。
2. **不写行号锚点**：定位用类名、方法名、小节标题。行号每次改代码都会漂。
3. **正文不写开发史**：日期更新段、分期表、完成记录不进指南与概念页，统一进 CHANGELOG 与裁决索引；裁决号只在解释"为什么"时作溯源引用，不拿来记功。
4. **不手抄会漂的清单**：判据清单只在 `php bin/drift verify --list`，公开面清单只在 `php tools/lint.php --api`。能力按语义分家、不另建矩阵：ABI 看 `.stub.php`，运行期能力看 `debug capabilities`，平台现状看[平台端口](guides/platform-ports.md)。
5. **裁决要写失效条件**：写进[裁决索引](decisions/README.md)时同时回答"什么条件下这条结论需要重评"。
6. **提交前跑文档检查**：`php tools/doccheck.php`。它守链接可达、页面结构、无行号锚点、无旧路径、裁决表完整、导航无孤儿，核对现行文档反引号里的 `Type::member` 符号引用（类在仓库内就必须有该成员；`docs/decisions/` 是历史快照不查；刻意引用已删旧 API 的行尾写 `<!-- doccheck:allow-missing: 理由 -->`）与 `platform-ports.md` 的三态能力矩阵，并阻止开发史回流正文；`php tools/doccheck.php --selftest` 跑两套自测。
7. **段落要短**：一段只说一件事；超过三句的段落改成要点或表格。长页开头给「速览」（最多三条），不重复正文。
