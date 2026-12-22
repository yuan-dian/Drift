# Drift 概览

> 先看三件事：用 PHP 写声明式界面，发布时 AOT 成原生程序，当前仍是技术预览。读完这一页应该知道 Drift 适合什么、不适合什么，以及下一步去哪。

## 它是什么

Drift 是**声明式 + 自绘 + 单语言 AOT** 的桌面 GUI 框架：用 PHP 写界面，经 TypePHP AOT 编成独立可执行程序（Windows `.exe` / Linux ELF / macOS Mach-O），目标机无需 PHP 运行时。

架构与 Flutter 同构：Widget / Element / RenderObject 三棵树、单向下行、组合根注入。界面全部自绘，绘制走 Skia，不包装原生控件。开发态另有 dev 壳动态加载业务 PHP，改代码不重编译；发布态始终是完整 AOT 产物。

当前仍是技术预览：Windows 10/11 x64 是完整桌面；Linux x64（X11）缺 Wayland / per-monitor DPI（XIM 回调风格由框架画预编辑串，position 回退系统自绘；AT-SPI 语义桥已接、真机未验）；macOS arm64（AppKit）已过编译与真窗口探针门，preedit / commit 已接但 surrounding / 替换范围未接，缺材质（NSAccessibility 语义桥已接、真机未验），未做人工真机验收。API 不保证向后兼容。

## 三条设计公理

| 公理 | 含义 |
|---|---|
| G1 编译器优先 | 编译器能判的事，构建期就判掉。 |
| G2 绝不静默 | 机制要么生效，要么响亮失败。 |
| G3 确定性优先 | 布局与渲染是纯函数：可重放、可快照、可逐字节比对。 |

冲突时的顺序是：构建期可判的不留到运行期；无法判的宁可中止也不静默降级；可重放性是判据成立的前提。后面的「有意不做」基本都能追到这三条。

表达上借鉴 Flutter 的三棵树、Key、约束布局与组合根，以及 SwiftUI 的链式 modifier；不借 `reactive()` 式读写拦截、`v-model` 式双向绑定、CSS 层叠与流式布局、原生控件包装、运行期 ABI 握手。

## 能做什么

- **描述与树**：不可变 Widget、fluent 修饰、`seal()` 封存、位置与 Key 决定身份、帧末统一重建。
- **布局与绘制**：`RenderBox` 单遍约束布局；`Canvas` 扁平 op 流与 `RasterCanvas` / `SkiaCanvas` / `RecordingCanvas` 三实现；`Path` 支持 M/L/Q/C/Z 与 SVG `d` 子集。
- **文本**：度量归框架自己，字体按回退链工作；编辑边界按字素簇（UAX #29），三端桥接 preedit / commit，框架自绘预编辑串、候选窗归系统输入法；组字中 Esc 取消、每次提交独立撤销。
- **状态与异步**：`State` 标脏、`Cell` 读点订阅（`Bind` / `Computed` 收窄重建）、字符串名命令派发链；`TaskHost` 三后端（同步 / 线程 / 进程）。
- **交互与外观**：命中链一次三方消费、手势消歧、焦点链、浮层栈、主题 token 与语义树。
- **工程化**：统一验证入口、无头预览、dev 壳、AOT 构建、真机探针、golden 基线，以及带帧因果与重放的调试器和真机检查器。

一个最小应用只写 `Application::buildRoot()`，装配在组合根完成，平台实现由 `PlatformFactory::create()` 注入；五个文件各管什么见[应用解剖](./app-anatomy.md)。

## 先看边界

边界是现状陈述，不是承诺清单。硬约束撞上这些行，就先别选 Drift。

| 你的硬约束 | 现状 |
|---|---|
| 要原生控件外观与深度系统整合 | 界面全自绘；语义树经三端平台桥（UIA / NSAccessibility / AT-SPI）暴露给无障碍客户端，不是原生控件替身 |
| 要触控 / 笔 / 移动端 | 只做桌面键鼠；触控与笔未接，没有移动端点 |
| 要靠第三方组件库或包管理堆功能 | 无组件生态与包管理，控件靠框架自带或自己写 |
| 要 Web 或 Electron 式一套代码多端 | 三端同源但没有 Web 产物；X11 缺 Wayland，macOS 缺材质与真机验收 |
| 要把 API 当长期稳定依赖 | 技术预览，API 可能变化；二进制依赖与运行时版本相关 |
| 要完整 i18n（复数、月名、非拉丁数字、RTL） | 只做 CLDR 子集：消息表、语言协商、占位符对账与日期/数字分组 |
| 要成熟 DevTools 的全部能力 | 帧因果、重放、真机检查器已有；逐帧完整结构快照、layer / GPU、属性回写仍缺 |
| 要开箱即用的工程配套 | 无统一 `create` 脚手架、无安装器、签名与自动更新 |
| 要完整平台对等 | Linux X11 缺 Wayland / per-monitor DPI / 系统色回读，XIM position 回退下预编辑串系统自绘 / surrounding 未接；macOS 缺 surrounding / 替换范围 / 材质 / Wait 光标，且未做人工真机验收 |

细节跟[平台端口](../guides/platform-ports.md)、[文本与主题](../guides/text-and-theme.md)与[调试器成熟度路线](../concepts/debugger-roadmap.md)走。架构上 `Application` 是门面，每窗口根树、帧循环、焦点、输入与浮层住 `AppShell`；自动重排边界与损伤区已落地（局部布局与局部重绘），环境值由 `EnvironmentScope` 沿树下行，控件从 `BuildContext` 取 `env()` / `locale()` / `messages()`，不逐层手传。

## 下一步

- **先动手**：[5 分钟上手](./first-5-minutes.md)让代码变成窗口；[应用解剖](./app-anatomy.md)解释五个文件。
- **建心智模型**：[心智模型](../concepts/model.md) → [帧管线](../concepts/frame-pipeline.md) → [渲染模型](../concepts/rendering.md)。
- **开始写业务**：控件见[控件](../guides/widgets.md)，布局见[布局](../guides/layout.md)，状态见[状态与数据](../guides/state-and-data.md)。
- **按问题查**：完整导航见[文档总览](../README.md)。
