# 升级指南

> 预览期 API 会变。这里只给**最常碰到**的改法与 before/after；完整清单永远在[变更日志](../../CHANGELOG.md)的 Breaking 条目，按版本号对号入座。

## 先判你有没有受影响

| 你写的是 | 通常要改什么 |
|---|---|
| 普通应用（只写 Widget / State / Application 组合根） | 大多数改动零感知；后台应用、单实例回调与多页导航看下面几节 |
| 多页应用（导航栈 / 路由 / 存档） | 值对象路由与 `Router` 栈，去掉 `#[Route]` 注解依赖 |
| 自定义 `Clipboard` / 平台剪贴板桥 | 多格式 MIME 协商四方法 |
| 自定义 `Screen` / `FrameClock` | 按窗口显示器刷新率设帧节奏 |
| 自定义 `WindowHost` / 平台桥 | 窗口生命周期契约、事件 wire 名 |
| 自定义 `EditableText` / 文本后端 | IME 接口与文本度量签名 |
| 自定义 `Canvas` / `RenderSurface` | 渲染表面契约与设备归属 |

## 应用侧

### 值对象路由取代 `#[Route]` 注解

`#[Route]`、`Drift\Route\`（`RouteCatalog` / `RouteDescriptor`）、`PageRegistry`、`NavigationStack`、`RouteTable::routeArgs()` 均已删除。导航身份由页面静态 `route(): NavItem`（顶级页）与 `Route` 值对象（参数页）声明，栈与守卫由 `Router` 持有，页面清单由 `gen-route-manifest.php` 编译期生成。 <!-- doccheck:allow-missing: 迁移说明列出已删除 / 改名的旧 API -->

```php
// 旧：注解声明 + 启动期反射
#[Route(id: 'buttons', title: '按钮 Button', icon: IconName::Square)]
final class ButtonsPage extends ShowcasePage { /* ... */ }

// 新：页面静态声明 + 组合根工厂表
final class ButtonsPage extends ShowcasePage
{
    public static function route(): NavItem
    {
        return new NavItem('buttons', '按钮 Button', IconName::Square, self::class, null);
    }
}
```

- 带依赖的页工厂传 `null`，由 `RouteTable::navItems($entries, $pageFactories)` 按页面类提供；零依赖页可自带默认工厂。
- 导航栈改用 `Router`（`push/pop/forward/replace/reset`）；守卫改为三参 `(Route $to, ?Route $from, NavigationAction $action)`，返回 `null` 拦截、返回路由重定向。
- 带参路由实现 `Route` 契约（`kind()` / `key()` / `toArray()` / `fromArray()`）；存档恢复把单闭包解码器换成按 `kind()` 注册的解码器表。
- 增删页面后重跑 `php tools/gen-route-manifest.php <app>`；改标题 / 图标 / 工厂无需重跑。完整写法见[路由与导航](../guides/routing.md)。

### `paddingOnly()` 没给的边改为 0

`Widget::paddingOnly()` 从"`null` = 保留上一次的那一边"改为"没给的边 = 0"，与 `EdgeInsets::only()` / `Padding::only()` 同口径；参数类型也从 `?float` 变为 `float`（默认 `0.0`）。要一次写全就用它，要合并请显式给值： <!-- doccheck:allow-missing: 迁移说明列出已删除 / 改名的旧 API -->

```php
// 旧：null 保留之前的 8，只把右边改成 2
$w->paddingAll(8.0)->paddingOnly(null, null, 2.0);

// 新：左边 8 / 右边 2，其余边为 0
$w->paddingOnly(left: 8.0, right: 2.0);
// 或直接写整份内距
$w->padding(EdgeInsets::only(left: 8.0, right: 2.0));
```

同批修正：`paddingAll()` / `paddingOnly()` 改为经虚方法 `padding()`，`Column` / `Row` / `LazyColumn` / `LazyGrid` / `PopupPanel` 上不再绕过覆写落进 `$mods`（之前 `PopupPanel::paddingAll(8)` 会与默认内距 4 叠加）。`Flex::paddingAll()` 的覆写删除（继承基类同一实现）。 <!-- doccheck:allow-missing: 迁移说明列出已删除 / 改名的旧 API -->

### 零窗口后台循环

`EventLoop::run()` 多了一个可选第三参，两参调用仍然合法，但**事件归属变了**：`Platform::input(0)` 现在是独立的应用级队列，不再回落主窗。

```php
// 旧：托盘 / 菜单事件默认落到第一个窗口应用
EventLoop::run($platform, $apps);

// 新：有后台应用时显式登记，它优先接应用级事件
$background = new BackgroundApplication(...);
$windowSet->background($background);
EventLoop::run($platform, $apps, $background);
```

后台应用不建树、不挂表面，只接 `handleSystemEvent()`，并且**不能**同时 `attach()` 到窗口。退出统一走 `Application::quit()`；最后一个窗口关闭不再自动退出。接法见[后台应用](../guides/background-app.md)。

### 单实例激活载荷

`SingleInstance::claim()` 多一个可选 `ActivationPayload`；不传就是旧行为。要转发第二实例的 `args/cwd/token` 时：

```php
$payload = ActivationPayload::current();   // argv/cwd/token 从当前进程取样；程序名不入参数表
if (!SingleInstance::claim($platform, 'my-app', $payload)) {
    // 已有实例；载荷由 EventLoop 每轮取一次，交后台应用或首个窗口应用
}
```

## 平台桥侧

### 剪贴板改为多格式 MIME 协商

`Clipboard` 接口从 `hasText()` / `readText()` / `writeText()` 改为 `formats()` / `has(string $format): bool` / `read(string $format): string` / `write(array $formats): bool`，格式常量 `Clipboard::TEXT`（`text/plain`）与 `Clipboard::HTML`（`text/html`）。`Environment` 投影为 `clipboardFormats()` / `clipboardRead()` / `setClipboard(array)`；旧 `hasClipboardText()` / `setClipboardText()` 保留。

自定义平台桥按需补格式：Win32 增 `RegisterClipboardFormat("HTML Format")`（CF_HTML 头读写）；macOS 增 `NSPasteboardTypeHTML`；X11 经 `TARGETS` 枚举并可按 `text/html` 读，写仍只 `text/plain`（xclip 单 target）。细节见[平台端口](../guides/platform-ports.md)。

### `Screen::refreshRate()` 与帧节奏

`Screen` 接口新增 `refreshRate(): ?float`（未知回退 60Hz）；`FrameClock::STALL_MS` 移除，`advance()` 去掉 `$suspendedMs` 参数，原生模态挂起统一走 `noteSuspended()`。自定义 `Screen` 需给出窗口所在显示器的刷新率；`EventLoop` 每秒重查并注入每窗 `FrameClock`，无欠账时只泵 IO / 任务 / 定时器、不产空帧。原生 vsync 未接，当前 120Hz 以内可用。 <!-- doccheck:allow-missing: 迁移说明列出已删除 / 改名的旧 API -->

### 动作 wire 从 `uia-*` 改名 `a11y-*`

三端动作回传统一为 `a11y-invoke` / `a11y-set-value` / `a11y-expand` / `a11y-scroll`。**只有自己写壳或脚本匹配旧字符串才要改**：

```text
uia-invoke     → a11y-invoke
uia-set-value  → a11y-set-value
uia-expand     → a11y-expand
uia-scroll     → a11y-scroll
```

载荷字段（`id` / `value` / `expand` / `scroll`）与 `int` 节点 id 都没变；`drift_win_uia_push` 这类 C 函数名保留。调试用的 `uia-snapshot` 是下标口径字段名，不属于这条 wire。

### `WindowHost` 新增生命周期契约

自定义实现必须补 `hide(int $windowHandle): void` 与 `focus(int $windowHandle): void`。隐藏 ≠ 销毁，前置 ≠ 显示；三端已有默认实现，照[平台端口](../guides/platform-ports.md)的口径写。

## 文本与编辑侧

### 自定义 `EditableText` 要接 IME

`EditableText` 新增 `applyIme(ImeEvent)`；`TextChange` 新增 `Compose` 枚举值。预编辑串进缓冲但不进已提交值与撤销栈，`Compose` 只重画不通知；提交走一次普通输入，失焦先提交。口径见[文本与主题](../guides/text-and-theme.md)的 IME 段。

### 自定义文本后端要补新参数

- `TextMetricsProvider::layout()` 与 `Paragraph::keyFor()` 增可选 `preserveTrailingWhitespace`：只对最后一行保留尾部空白，编辑框传 `true`，静态文本默认 `false`。
- `FontFace` 的 `rasterize()` 改为 `rasterizeGlyph(int $glyphId, float $pixelSize)`；后端只按 `fontKey + glyphId` 画，不按码点自行回退。
- `TextShaper::shape()` 收 `ShapeRequest`，`drift_text_shape()` 增 `features` / `script` / `rtl` 参数。

普通应用不直接调这些接口，无需改动。

## 渲染侧

第三方 `Canvas` / `RenderSurface` 实现要跟上这些契约变化：

- `RenderDevice` 与 `CanvasSurface::device()` 已删；设备职责合进 `CanvasSurface`，关窗由 `AppShell::willDestroy()` 调 `RenderSurface::release()`。 <!-- doccheck:allow-missing: 迁移说明列出已删除 / 改名的旧 API -->
- `RenderSurface::beginFrame()` 带可选损伤区；`SurfacePresenter::present()` 尾参是物理像素损伤矩形（`null` = 整帧）。
- `Canvas` 新增 `drawLayer()` / `drawPicture()` / `pushClipRegion()`；`Canvas::capabilities()` 返回按 profile 声明的 `CapabilityTable`。

判据与取舍见[渲染模型](../concepts/render-backend-roadmap.md)；自定义实现必须自己补齐，否则会静默降级成整帧绘制。

## 升级后怎么验

按改动类型选层，别只跑最便宜的一档：

```bash
composer verify                 # T0：静态 + 行为快项
composer dev -- <app>           # T1：开发态壳，真窗口
composer build -- <app>         # T2：AOT 增量构建
composer probe -- <app>         # T2：真机探针
```

碰过 AOT 敏感写法（类型钉死、闭包元数、多字节堆、新增跨类符号）必须跑 T2；返回码 `2` 表示没测到，不是通过。分层理由见[测试与验证](../guides/testing.md)。
