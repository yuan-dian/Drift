<p align="center">
  <img src="assets/Drift-app-icon.svg" alt="Drift" width="88">
</p>

# Drift

[![Verify](https://github.com/yuan-dian/Drift/actions/workflows/verify.yml/badge.svg)](https://github.com/yuan-dian/Drift/actions/workflows/verify.yml)
[![Windows x64](https://github.com/yuan-dian/Drift/actions/workflows/windows-build.yml/badge.svg)](https://github.com/yuan-dian/Drift/actions/workflows/windows-build.yml)
[![Linux x64](https://github.com/yuan-dian/Drift/actions/workflows/linux-build.yml/badge.svg)](https://github.com/yuan-dian/Drift/actions/workflows/linux-build.yml)
[![macOS arm64](https://github.com/yuan-dian/Drift/actions/workflows/macos-build.yml/badge.svg)](https://github.com/yuan-dian/Drift/actions/workflows/macos-build.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

> [文档站首页](docs-site/index.html) · [文档索引](docs/README.md)

> **技术预览** · Windows 10/11 x64；Linux x64/X11 缺 Wayland / IME 的 surrounding / 替换范围 / per-monitor DPI（AT-SPI 语义桥已接、真机未验）；macOS arm64/AppKit 缺 IME 的 surrounding / 替换范围（NSAccessibility 语义桥已接、真机未验），未做人工真机验收 · API 不保证向后兼容。
> 源码可见，但**不是 1.0**；第三方请勿把它当作稳定依赖。

Drift 是一个 **声明式 + 自绘 + 单语言 AOT** 的桌面 GUI 框架：用 PHP 写界面，经 TypePHP 编译为独立可执行程序（Windows `.exe` / Linux ELF / macOS Mach-O），目标机无需 PHP 运行时。架构与 Flutter 同构——Widget / Element / RenderObject 三棵树、单向下行、约束布局与组合根注入——界面全部自绘，绘制走 Skia。

它面向愿意为「可复现、可验证、单语言交付」付出工程成本的开发者：开发态用 CI 构建好的壳加载业务 PHP，改代码保存即自动重启；发布态才需要完整工具链把同一份代码 AOT 成独立程序。内置调试器提供帧因果简报、检查器叠加、源码落点与网络拦截，Web 面板与终端共用同一套证据链。

## 为什么 Drift

- **单语言交付**：业务与框架都是 PHP；发布产物是原生程序，没有额外脚本层或运行时绑定。
- **可预测的 UI**：不可变 Widget + 三棵树 + 单遍约束布局；`RecordingCanvas` 让布局与绘制可重放、可快照、可逐字节比对。
- **自绘一致性**：不包装原生控件；Skia 自绘 + 字体回退链，避免平台控件风格和文本度量漂移。
- **工程有牙齿**：`bin/drift verify` 统一入口 + 缺陷题库变异自证 + golden 基线 + T0/T1/T2 分层真机门；公开 CI 覆盖 Win32、Linux X11 与 macOS AppKit 三条真机链。

借鉴 Flutter 的三棵树与约束布局、SwiftUI 的 modifier 链；有意不借自动依赖追踪、双向绑定、原生控件包装与运行期 ABI 握手。现行结论与失效条件见[裁决索引](docs/decisions/README.md)。

## 平台支持

| 平台 | 状态 | 可执行产物 | T2 真机门 |
|---|---|---|---|
| Windows 10/11 x64 | 完整桌面实现 | `.exe` | `windows-build.yml` + `probe-window` |
| Linux x64（X11） | 已过公开 CI 端到端门；缺 Wayland / IME 的 surrounding / 替换范围 / per-monitor DPI（AT-SPI 已接、真机未验） | ELF | `linux-build.yml` + `probes/linux_x11/build.sh` |
| macOS arm64（AppKit） | 已过编译 + 真窗口探针门；缺 IME 的 surrounding / 替换范围 / 材质（NSAccessibility 已接、真机未验），未做人工真机验收，不作稳定承诺 | Mach-O | `macos-build.yml` + `probes/macos_apple/build.sh` |

X11 已接 Skia 自绘与真机事件链、xclip 多格式剪贴板（读 `text/plain` 与 `text/html`、写 `text/plain`）、zenity/yad 对话框与托盘、外观跟随、XIM 插入符定位、显示器 / 工作区、全屏 / 置顶、单实例唤起与文件拖放；缺口是 Wayland / per-monitor DPI / 系统色回读 / IME 的 surrounding / 替换范围（AT-SPI 语义桥已接、真机未验）。macOS 已接 Skia CPU 光栅真窗口、`NSPasteboard` 剪贴板、原生对话框 / 托盘菜单 / 通知、单实例、显示器、全屏 / 置顶与文件拖放；缺口是 IME 的 surrounding / 替换范围 / 材质 / `Wait` 光标（NSAccessibility 语义桥已接、真机未验）。逐端差异见[平台能力端口](docs/guides/platform-ports.md)。

## 30 秒看懂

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

- 最小应用见 [`examples/hello`](examples/hello)，从零写起见 [`examples/tutorial`](examples/tutorial)，控件与主题见 [`examples/showcase`](examples/showcase)。
- 真实业务闭环见 [`examples/watermark`](examples/watermark)：选图 → 上传 → 建任务 → 轮询 → 出图；默认离线 mock，不触网。
- 验证入口只有 `php bin/drift verify`；判据清单只在 `--list`，不抄进文档。

## 快速开始

### 获取框架

dev 壳自带运行时与扩展，跑业务只需 PHP 8.4 CLI + 框架代码；`cpp/`、Skia 与构建工具链只在 AOT 发布时需要（见路 B）。

- **推荐：作为库装进自己的项目**——`composer require yuan-dian/drift`（[Packagist](https://packagist.org/packages/yuan-dian/drift)，`v0.2.0` / PHP >= 8.4）。你拥有自己的项目，升级只改 `composer.json`。五分钟走完全程见[5 分钟上手](docs/start/first-5-minutes.md)。
- **要读源码或跑内置示例**——`git clone https://github.com/yuan-dian/Drift.git`。

作为库引入时项目根不是 Drift 包目录，接壳要给 `--project` + `--entry`，写法见[快速开始](docs/start/quickstart.md#路-a-dev-壳改-php-不重编译)。用现成壳前源码与壳同 tag（当前 `v0.2.0`），版本错位时加 `--prebuilt` 显式接受。

### 路 A：开发态（改 PHP 自动重启，免本地构建链）

> Windows 10/11 x64。壳由 CI 在产品版本 `v*` 流水线里构建并随 Release 发布，本地不用装 MSVC / tpc / PHPX / Skia。

1. 在 [Releases](https://github.com/yuan-dian/Drift/releases) 的产品版本 `v*` 下载 `drift-dev-shell-win-x64-php8.5.zip`（另有 `...php8.4.zip`）。`deps-v*` 是依赖包，不是开发壳。
2. 解压到仓库根 `_build/dev-shell/`，保持 `dev.exe` 与 DLL 同级；`php.ini` 由启动器按包位置生成。
3. 从仓库根执行：

```bash
php tools/drift-dev.php hello
# 等价：php bin/drift dev -- hello
```

源码与壳同 tag 时指纹匹配，不会编译；checkout 其他版本但只想用现成壳，加 `--prebuilt` 显式跳过指纹检查（不代表版本兼容）。本机只需任意 PHP 8.4 CLI 跑启动器，入口也可用 `--project=<目录>` + `--entry=<路径>` 指向自己的项目。完整写法见[快速开始](docs/start/quickstart.md)。

### 路 B：发布态（AOT 可执行程序）

```bash
php -v                                  # PHP >= 8.4（含 php.ini）在 PATH
php tools/doctor.php                    # 体检 MSVC / Win SDK / PHPX / tpc / php.ini
php tools/drift-build.php hello         # 首次全量，之后 tpc 增量
python tools/probe-window.py hello      # 真窗口：尺寸 / 像素 / DPI / 关窗退出码
```

改 `examples/<app>/src/` 的业务 PHP 不必重编译；日常按[决策表](docs/guides/testing.md#改什么--跑什么)选层，发版前必须跑 T2。工具链组件、路径变量与常见故障见[环境搭建](docs/contributing/setup.md)与[构建排障](docs/guides/build-troubleshooting.md)。

### Linux x64（X11）

Linux 的 T2 入口不是 `drift-build.php` + `probe-window.py`，而是端到端门：

```bash
PHPX_HOME=/path/to/phpx bash probes/linux_x11/build.sh
```

从 tpc/GCC 编出 ELF，在 Xvfb + fluxbox 下跑真窗口、输入、事件、IO、图片解码、WM、剪贴板、外观、对话框/托盘与干净退出判据；CI 对应 `linux-build.yml`。当前只覆盖 Skia + X11 桥的最小应用，不代表 Win32 能力对等。

### 从零写一个应用

读[应用解剖](docs/start/app-anatomy.md) + [`examples/tutorial`](examples/tutorial)。平台实现不出现在 `Application` 子类里：组合根只写 `PlatformFactory::create()`（A263），每个应用只有一份 `bin/Bootstrap.php`，不认识平台名。

## 版本与构建环境

根目录三个单行文件是版本锚点的唯一真相源，shell / CI 直接 `cat`：

| 文件 | 含义 | 当前值 |
|---|---|---|
| [`VERSION`](VERSION) | 框架版本，也是 git tag 与 CHANGELOG 小节名的来源 | `0.2.0` |
| [`DEPS_VERSION`](DEPS_VERSION) | 配套二进制依赖包 tag（与代码版本解耦） | `deps-v4` |
| [`SKIA_REVISION`](SKIA_REVISION) | 二进制包对应的 Skia 源码 commit | `13ffba25`（M148） |

运行时代码用 `\Drift\Core\Version::VERSION`（另有 `BASE` / `PREVIEW` / `TAG` / `DEPS_TAG`）。**这个类是生成的，不要手改**：AOT 产物读不到仓库根目录，版本必须在编译期确定，不留第二份靠人同步的真相。用 `php tools/gen-version.php` 生成、`php tools/version.php --check` 检查对齐。当前依赖包校验值（由 `pack-deps.php` 写入、`fetch-deps.php` 校验，按平台名标注）：

```text
# win-x64
7e9236e0ca1ed0250289597d2fedba8625702ba615dc7bc15e2e4eba568a9d5d
# linux-x64
da33d81a636401495c8dba1f27c290db5d9127c898d33d0db81384430817a6b3
# macos-arm64
b70e1a03ba3ea83ebbabd456d058f7761a925d5190d72be5a72db0eb925c7cda
```

同一份 `cpp/` 重打包 SHA 不变（条目按路径排序、ZIP 时间统一）；取包命令、离线分发与发布流程见[依赖与发布](docs/guides/dependencies-and-release.md)。

环境只分两档，按需补齐；`php tools/doctor.php` 是判据的单一真相源，缺什么它会逐项打印修法，不要照记忆配：

- **档 A，跑判据 / 读代码**：PHP >= 8.4 放进 `PATH`（发行版至少带 `mbstring`，CI 另装 `gd`），单元测试需 `composer install`。公开 CI 跑的就是这档。
- **档 B，编出独立程序**：在档 A 之上补 PHPX / tpc 源码树 / MSVC / Windows SDK / Skia 预编译包；位置不同用 `DRIFT_PHPX_HOME`、`DRIFT_TPC_ENTRY` 等变量覆盖，`INCLUDE` / `LIB` / `PATH` 由构建脚本自动拼好。发行版 `php.ini` 需 `opcache.enable_cli=0`，否则「改了代码却没重编」会静默假绿。

组件版本、依赖包获取与离线分发、Skia 来源与重打包见[环境搭建](docs/contributing/setup.md)和[依赖与发布](docs/guides/dependencies-and-release.md)；`doctor --strict` 是发布前自查。

## 架构一瞥

- **三棵树**：不可变 Widget 描述意图，Element 管身份与生命周期，RenderObject 管布局与绘制；单向下行，显式 `setState()`。
- **平台端口**：`Platform` 是能力端口集合，不是上帝接口；平台名只出现在组合根，壳在 C++ 侧暴露稳定 ABI，`.stub.php` 是唯一事实源，构建期做三向签名对账，运行期不握手。
- **渲染**：`Canvas` 的扁平 op 流有 `RasterCanvas` / `SkiaCanvas` / `RecordingCanvas` 三实现；X11 走 `CanvasSurface` + `X11Presenter`，不退回软光栅冒充通过。
- **验证**：`php bin/drift verify` 是唯一入口；T0 纯 PHP、T1 dev 壳 + 调试器、T2 AOT 真机。按[决策表](docs/guides/testing.md#改什么--跑什么)选层：常规改动由 CI 的 T2 门覆盖，AOT 敏感改动才本地重编译。

心智模型从[心智模型](docs/concepts/model.md)进，再看[帧管线](docs/concepts/frame-pipeline.md)与[渲染模型](docs/concepts/rendering.md)。

## 文档地图

[文档总览](docs/README.md)按六个问题组织：**5 分钟体验 · 如何安装 · 能力 · 架构 · 流程 · 如何使用**。

| 你现在要做的 | 从这里开始 |
|---|---|
| 五分钟内看到窗口、改一行就生效 | [5 分钟上手](docs/start/first-5-minutes.md) |
| 装环境、跑命令、理解 dev 与 AOT 两条路 | [快速开始](docs/start/quickstart.md) · [环境搭建](docs/contributing/setup.md) |
| 建立预期、知道边界在哪 | [框架概览](docs/start/overview.md) |
| 按任务写控件 / 布局 / 文本 / 交互 / 异步 / 状态 | [文档总览](docs/README.md) |
| 写托盘常驻 / 零窗口后台应用 | [后台应用使用指南](docs/guides/background-app.md) |
| 理解三棵树与一帧管线 | [心智模型](docs/concepts/model.md) · [帧管线](docs/concepts/frame-pipeline.md) |
| 第一次用调试器，从简报定位到节点 | [调试器上手](docs/guides/debug-walkthrough.md) |
| 查现行裁决与失效条件 | [裁决索引](docs/decisions/README.md) |
| 提 issue / 提 PR / 看协作纪律 | [CONTRIBUTING.md](CONTRIBUTING.md) · [协作流程](docs/contributing/workflow.md) |

## 当前边界

技术预览，Windows x64 是完整桌面；Linux X11 缺 Wayland / IME 的 surrounding / 替换范围 / per-monitor DPI，macOS AppKit 缺 IME 的 surrounding / 替换范围 / 材质且未做人工真机验收，API 可能变；能力面已经够写真实业务应用（见 `examples/watermark`）。i18n 已闭环（见[文本与主题](docs/guides/text-and-theme.md)）；尚无触控 / 笔、RTL、统一 `create` 脚手架、第三方组件生态与包管理、安装器 / 签名 / 自动更新；逐端缺口见[平台支持](#平台支持)。缺失项与「有意不为」以[框架概览](docs/start/overview.md)和[裁决索引](docs/decisions/README.md)为准。

## 参与贡献

欢迎可复现的缺陷报告、真实应用踩坑与判据补强。提交前先读[裁决索引](docs/decisions/README.md)避免方向已被否决，再按[协作流程](docs/contributing/workflow.md)和[环境搭建](docs/contributing/setup.md)验证；新增 lint 规则或判据必须能回答「什么变异让它报红」。安全漏洞不要开公开 issue，走[SECURITY.md](SECURITY.md)。

## 许可证

MIT，全文见 [`LICENSE`](LICENSE)；机器可读声明在 [`composer.json`](composer.json)。

随包分发的第三方组件另按其自身许可：Skia 为 BSD-3-Clause，Noto Sans SC 为 SIL OFL 1.1，另有九个静态库（Expat / FreeType / HarfBuzz / ICU / libjpeg-turbo / libpng / libwebp / Wuffs / zlib）。11 份全文与来源记录见 [`licenses/THIRD-PARTY.md`](licenses/THIRD-PARTY.md)，打包时整目录随附。
