# Drift 概览

> 这篇给出框架定位、三条设计公理、能力面与当前边界，以及借鉴边界和文档导航，帮助你在动手前建立正确的预期。

## 框架定位

Drift 是一个**声明式 + 自绘 + 单语言 AOT** 的桌面 GUI 框架：用 PHP 写界面，经 TypePHP AOT 编译为独立可执行程序（Windows `.exe` / Linux ELF，目标机无需 PHP 运行时）。架构与 Flutter 同构——Widget / Element / RenderObject 三棵树、单向下行、组合根注入——界面全部自绘，不走原生控件，绘制走 Skia。

「单语言」是定位的关键：业务代码与框架代码都是 PHP，编译产物是一体的原生程序，不存在额外脚本层或运行时绑定。开发态另有一条路——dev 壳动态加载业务 PHP，改代码不重编译——但发布态始终是完整的 AOT 产物。

当前是 **Windows 10/11 x64 与 Linux x64（X11，能力子集）的技术预览**；macOS arm64（AppKit）已过编译与真窗口探针门，但未做人工真机验收，不作为稳定平台承诺。整体不是稳定版本：API 不保证向后兼容，第三方不应把它当作稳定依赖。定位由能力与边界决定，而不是由控件数量决定。

## 三条设计公理

三条公理用于仲裁设计分歧，至今有效。

| 公理 | 含义 |
|---|---|
| G1 编译器优先 | 编译器能判的事，构建期就判掉，不留到运行期。 |
| G2 绝不静默 | 机制要么生效，要么响亮失败；静默早返回等于黑洞。 |
| G3 确定性优先 | 布局与渲染是纯函数：可重放、可快照、可逐字节比对。 |

G1 解释了为什么有 AOT 专属的编码纪律；G2 解释了为什么能力查询、边界配对、约束违反都要「说出来」；G3 解释了为什么会存在 `RecordingCanvas` 与 golden 比对。

三条公理冲突时的优先级也是定位的一部分：构建期可判的问题不当成运行期问题；无法判的问题宁可中止也不静默降级；可重放性是判据能成立的前提。后面的所有「有意不做」几乎都能追溯到其中某一条。

## 能力面

现有能力足以写出完整业务应用，而不是只能画玩具窗口：

- **描述与树**：不可变 Widget + fluent 链式修饰、`seal()` 封存、身份由位置与 Key 决定、帧末统一重建。
- **布局与绘制**：`RenderBox` 单遍约束布局；`Canvas` 接口的扁平 op 流，`RasterCanvas` / `SkiaCanvas` / `RecordingCanvas` 三实现；矢量 `Path` 支持 M/L/Q/C/Z 命令与 SVG path `d` 子集（`Path::fromSvg()`，含弧转三次贝塞尔；内置图标数据即 SVG 串）。
- **文本**：度量归框架自己，字体面按回退链工作；编辑边界按字素簇（UAX #29，emoji / 组合记号 / 谚文 / Indic 连写不被切半个）；IME 候选窗定位已接，组字窗交给系统画。
- **状态与异步**：`State` 标脏、`Cell` 读点订阅（`Bind` / `Computed` 收窄重建粒度）、字符串名命令派发链；`TaskHost` 的同步 / 线程 / 进程三后端。
- **交互与外观**：命中链一次三方消费、手势消歧、焦点链、浮层栈、主题 token 与语义树。
- **工程化**：统一验证入口、无头预览、dev 壳、AOT 构建、真机探针、golden 基线，以及带帧因果与重放的调试器和真机检查器。

一个真实业务闭环的例子是选图、上传、建任务、轮询、出图的应用，默认离线 mock，不触网。

一个最小应用只写一个 `Application` 子类，容器负责装配：

```php
final class HelloApplication extends Application
{
    public function buildRoot(): Widget
    {
        return Center::make(Text::make('Hello Drift')->title());
    }

    public function title(): string
    {
        return 'Hello Drift';
    }
}
```

平台实现不出现在这个类里；它由组合根经框架 `PlatformFactory::create()` 注入（A263：应用只有
一份 `bin/Bootstrap.php`，不认识平台名；三个平台的桥各编一份产物）。五个文件各管什么见[应用解剖](./app-anatomy.md)。

## 当前边界

边界是现状陈述，不是承诺清单：

- **平台**：Win32 为完整桌面实现（单实例锁已接：互斥 + 唤起已有窗口；全屏 / 置顶 / 显示器枚举已接；托盘与系统通知已接，托盘右键原生菜单 `Tray::setMenu()` 已接）；Linux x64（X11）已过 T2 端到端门，但仍是能力子集（无 Wayland / AT-SPI / 完整 IME 组合输入 / per-monitor DPI；剪贴板为 xclip UTF-8 纯文本，对话框/托盘依赖 zenity/yad（托盘菜单走 yad 原生菜单 + 桥内 FIFO 回灌，无 XEmbed 宿主不保证显示），暗色与高对比度走 XSettings/环境兜底；全屏 / 置顶走 EWMH、显示器走 RandR/Xinerama、单实例走文件锁、文件拖放走 XDND v5 均已接，其中跨进程唤起与拖放未真机验证）；macOS arm64（AppKit）已接 Skia CPU 光栅并过编译 + 真窗口探针门，但未做人工真机验收，仍是能力子集（托盘与原生右键菜单已接；对话框 / 通知 / 全屏 / 置顶 / 显示器枚举 / 拖放 / 文件锁单实例已接，通知需 bundle id 且同样待人工真机验收）。T2 入口与差异见[平台端口](../guides/platform-ports.md)。
- **交互**：无触控、无笔；i18n 已闭环（随包消息表 + 系统语言协商 + 占位符对账 + 日期/时刻与数字分组按 CLDR 子集排版；复数、月名、非拉丁数字仍不做），见[文本与主题](../guides/text-and-theme.md)。
- **架构**：`Application` 仍是门面式的上帝类；无增量布局与 damage rect。环境值由 `EnvironmentScope` 沿树下行，控件从 `BuildContext` 取 `env()` / `locale()` / `messages()`，不再逐层手传。
- **调试**：已有帧因果、重放、结构树与真机检查器叠加（`composer debug` 系列），但还不是成熟 DevTools：逐帧完整结构快照、layer / GPU、属性回写仍缺，现状与缺口见[调试器成熟度路线](../concepts/debugger-roadmap.md)。
- **工程**：无统一 `create` 脚手架；无第三方组件生态与包管理；无安装器、签名与自动更新。
- **稳定性**：技术预览，API 可能变化；二进制依赖与运行时版本相关，构建环境需按体检结果逐项确认。

## 借鉴边界

- **学 Flutter**：三棵树、显式 Key、显式 `setState()`、单向下行、约束布局、组合根注入。
- **学 SwiftUI**：modifier 链式表达，声明式地叠加样式与行为。
- **明确不借**：Vue `reactive()` 式读写拦截、`v-model` 式双向绑定、CSS 层叠与流式布局、原生控件包装、运行期 ABI 握手。

不借读写拦截，是因为它要求可变对象 + 代理，与"不可变声明 + 显式写入"冲突；**读**这一侧已经是自动登记（`Cell` / `Computed` 的读点，见 A2），只是**写**必须显式。不借双向绑定，是因为控件是受控的，点击只回调新值，值由应用改。这些是架构裁决，不是尚未实现的功能。

## 下一步

- **先动手**：[5 分钟上手](./first-5-minutes.md)让代码变成窗口；[应用解剖](./app-anatomy.md)解释五个文件。
- **建心智模型**：[心智模型](../concepts/model.md) → [帧管线](../concepts/frame-pipeline.md) → [渲染模型](../concepts/rendering.md)。
- **开始写业务**：控件见[控件](../guides/widgets.md)，布局见[布局](../guides/layout.md)，状态见[状态与数据](../guides/state-and-data.md)。
- **按问题查**：完整导航见[文档总览](../README.md)，六条主线（体验 / 安装 / 能力 / 架构 / 流程 / 使用）都在那里。
