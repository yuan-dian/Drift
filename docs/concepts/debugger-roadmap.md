# 调试器成熟度路线：从证据引擎到 DevTools

> **本页不是机制说明，而是能力记账**：调试器现在能做什么、还差什么、什么明确不做。第一次使用从[调试器上手](../guides/debug-walkthrough.md)开始，术语与原理再回[调试模型](debug-model.md)与[证据模型](evidence-model.md)。

## 结论

Drift 的调试器建立在三条不同于多数 GUI 框架的取舍上：**因果是精确记录的，不是采样推断的；记录是可重放的，不是一次性快照；证据是可携带的，不是绑在某个面板里的**。这三条构成了"证据引擎"的底座，也让"这一帧为什么这样"成为可复算的问题。

它还不是一个成熟的 DevTools 产品。差距不在面板数量，而在三条能力线：**采集预算与生命周期**、**调试体验的连贯性**、**生态扩展**。下一阶段的中心不是"再加几个视图"，而是先把采集、生命周期与生产可用补齐，再让视图消费同一份证据。任何新域如果没有预算、没有判据、没有独立消费者，就不进入主线。

## 能力现状

**已落地** = 有代码、有判据、有消费者；**切片** = 主路径可用但缺关键一块；**未做** = 只有设计或只有查询面。成熟参照只用于定位差距，不作为照搬目标。

| 能力 | 现状 | 成熟参照 | 判断 |
|---|---|---|---|
| 帧因果（谁写、谁重建、父传播） | 已落地：三挂点 + 精确边 + 结构折叠 | Chrome initiator、Flutter rebuild stats | 因果不是估的 |
| 重放与指纹 | 已落地：脚本驱动 + 三指纹 + 重开 N 次 | Chrome Recorder、Redux 时间旅行 | 重放是重新执行 |
| 证据包 | 已落地：NDJSON + manifest + 版本 + 逐域 counts + 导入校验 | Chrome trace、Perfetto | 语义化、可复算 |
| 几何与约束链 | 已落地：帧末记录 + 复算 + 三类 miss | Chrome Elements、Flutter Layout Explorer | 给的是传播链，不只是当前值 |
| 属性（Widget / State） | 仅 dev 即时内省，不进证据包、不写快照 | Flutter Inspector、React DevTools | 内省与证据分家 |
| 网络 | 切片：骨架 + 发起者 + 落地帧；报文原文走独立出口且脱敏 | Chrome Network、Flutter Network | 缺阶段分解（DNS / TTFB / 下载）与 throttle |
| 确定性发现 | 切片：规则注册表 + 三级严重度 + 按编号开关 + 基线回归 | Lighthouse audits、Flutter lint | 缺规则权重与外部规则加载 |
| 证据搜索 | 已落地：节点类型 / 网络骨架按字面子串找，产物是地址 | Chrome 全局搜索 | 未覆盖属性与绘制域 |
| 结构树 / 检查器 | 已落地：节点注册表投影 + 按帧回放 + CLI / Web 共用查询 | Chrome Elements、Flutter Inspector | 不复制逐帧结构；靠生命周期两端反推 |
| 真机检查器叠加 | 已落地：`bounds` / `box-model` / `repaint` / `perf` / `hud` 五层，视口裁剪，选中链满；性能 HUD 不依赖选中并显示损伤区 | Chrome Elements、Android Layout Inspector、Flutter perf overlay | 只做实时、不切窗、空间关系；不报墙钟 FPS |
| 两帧结构对比 | 已落地：出生 / 离开 / 重建事件，区间左开右闭 | Chrome Changes 抽屉 | 没有逐帧父 / 类型快照，移位与改型不报 |
| 终端面板 | 切片：时间轴 + 因果树 + why + 结构树 + 节点卡 | Flutter DevTools、Chrome | 键盘可用，不做全屏 TUI |
| Web 视图 | 切片：几何画布 + 帧 / 网络 / 异步泳道 + 结构树 + 发现 + 节点卡 + 搜索 | Chrome / Flutter 多标签 | 渲染正确性靠人工清单，不是自动判据 |
| 实时 attach | 切片：dev 壳可 attach 真窗口，pause / step / query 同协议 | Chrome、Flutter、GammaRay | `t` 来自墙钟，不可重放；AOT 发布态不做 |
| 多窗口 / 多 target | 已落地：每窗口一份录制器，会话并列只读视图 | 成熟 DevTools 多 target | 并列看得见，跨窗口归因未做 |
| 交互式提问 | 已落地：`debug eval` 对活宿主求值，默认关、只绑 loopback | Chrome Console | 不是证据；求值前后比指纹 |
| 绘制 / layer / GPU | 切片：重画集合 + 层缓存命中 / 未命中原因 + 60 帧窗口 | Chrome Layers、Flutter Raster | 缺 layer 树、绘制矩形与 GPU 段 |
| 内存 / 泄漏 | 已落地：`gc_status()` 标量 + WeakMap 存活跨度 | Chrome Memory、Tracy | 不做堆转储与字节数（PHP 无此 API） |
| 源码位置 | 已落地：反射把 `site` 翻成方法定义位置，仅 dev | Chrome Sources、LLDB | 不是证据，当场反射 |
| 异步 / worker 时间线 | 已落地：后端内侧 tap 记提交 / 派发 / 结算帧 + 发起者 | Chrome async stacks、Perfetto | 只记后端调度过的 job |
| 崩溃 / 生产黑匣子 | 已落地：标量环 + 可恢复面包屑 + native sidecar | Sentry breadcrumb、Chrome trace | 符号化靠 MAP + `rva2sym` |
| 协议版本 / 能力发现 | 已落地：`capabilities` 在 `open` 之前可问，目录从动词表派生 | CDP `Schema.getDomains`、LSP `initialize` | 客户端不再靠试探认识宿主 |
| 事件通道 / 实时唤醒 | 已落地：`frame` 事件与响应共用 NDJSON，Web 由 SSE 唤醒 | CDP `Runtime.consoleAPICalled`、DAP event | 全通道推只在 `MIN_VERSION = VERSION = 2` 成立 |
| 出口生命周期 | 已落地：所有出口经同一会话作用域，报告编排独立成模块 | Click/Cobra 命令对象 | 加出口不必复制十步样板 |
| 规则扩展 / 插件 | 切片：规则注册表 + 开关；外部规则未做 | ESLint、Lighthouse | 生态门槛 |
| 源码跳转 / 断点 | 切片：源码位置已落地（`debug probe --what=source`，仅 dev，见上一行）；断点未做 | Flutter Debugger、Qt Creator | 不作为近期目标 |
| 无障碍检查 | 切片：语义树查询已落地；语义节点 ↔ 结构节点跳转未做 | Chrome A11y、Flutter Semantics | 跨坐标系归因 |

## 架构分层

```text
L3 消费者     CLI 出口（清单见命令速查）  Web 视图        AI / CI          IDE（未来）
                    \              |               |               /
L2 投影        Brief / Findings  Inspector     Timeline     Network     Async     Tree     Loop     Paint     Memory
                    \              |               |               /
L1 证据        FrameStore   NodeRegistry   GeometryStore   NetworkStore   AsyncRecord   Script   Digest   Evidence
                    \              |               |               /
L0 采集        frame  state-write  rebuild  input  network  geometry  paint  memory  async
```

这是**语义分层**，不是物理分布。编译边界横切它：写面与事件契约留在产物里，证据读面、投影与协议物理住 `devtools/`，不在任何应用的编译范围里；属性、内存、报文、调用链这类**复算不了**的内省只在 dev 存在，不属于这四层的任何一层。

四条不变量：

- **一份数一个名字**：每个域只有一个写入点、一个查询入口、一份投影；不在消费者里重算。
- **四层不越层**：消费者只读投影，投影只读证据，证据只由采集写。
- **窗口是常态**：任何交给消费者的证据都要逐域自报 from / to / capacity / dropped。
- **诊断器不产出改法**：规则只给地址、度量、阈值、复算方式；"怎么改"归 AI / CI，且必须引用地址。

## 采集预算

调试代码按"能不能进产物"分层，不按"是不是调试"一刀切。新增证据域一律默认关，先证明预算。

| 域 | 默认 | 说明 |
|---|---|---|
| frames / causes | 开 | 因果主路径，不可关 |
| geometry | `changed` | 只存变化；`all` 每帧全量，`off` 不采 |
| network skeleton | 开 | 方法 / URL / 状态 / 字节 / 帧号 / 发起者 |
| network bodies | **关** | 显式开启才抓；未开启时独立出口报 `bodies-not-captured`，不返回空 |
| props | 关 | 查询时按需读，仍走独立窗口 |
| paint / memory / async | 关 | 新域一律默认关 |

预算随证据包 manifest 导出，才能判断"这份证据为什么没有报文"。几何签名去重让代价 O(变化量)，不是 O(节点数)/帧。

## 当前缺口

按"补得动"排序：

1. **采集扩面**：网络阶段分解（DNS / TTFB / 下载）与新 curl 常量的 CI 验证。
2. **跨窗口归因**：需要全局节点 id；目前多 target 只能并列观察，不能把一条因果归到另一个窗口。
3. **生态**：外部规则加载、规则权重。
4. **绘制深挖**：layer 树、绘制矩形与 GPU 段。

## 明确不做

不是没做，是不做：

- **真机 `hover` 跟随**：Chrome 的高亮是调试器自己的透明层；Drift 的 highlight 由宿主在应用自己的绘制流程里真画，`mousemove` 一写就制造真实绘制与重排，脏帧会混进 paint 统计与证据包。要真做等于第二套渲染器。
- **属性实时回写**：改 Widget 无效（不可变，父级 `build` 一跑就覆盖）；改 State 字段 + `setState` 有效但不持久。Chrome 那种持久覆盖要一层影子样式表，让几何不再唯一 —— 与"几何可复算、证据可重算"这条最强纪律直接冲突。
- **源码断点**：调试出口以命令手册为准，断点不在其中。

以上边界在满足失效条件（上游给出编译期诊断、出现外部消费者等）时重评，结论登记在裁决索引。

## 相关

- [调试器上手](../guides/debug-walkthrough.md)——按症状走一遍
- [调试模型](debug-model.md)——一帧的因果怎么记
- [证据模型](evidence-model.md)——记录怎么变成可携带的证据
- [命令速查](../reference/cli.md)——调试出口的实际参数
