<?php
declare(strict_types=1);

namespace Drift\Platform;

use Drift\Geometry\BoxConstraints;
use Drift\Theme\SystemAppearance;
use Drift\Theme\SystemTheme;

/**
 * 屏幕 / DPI / 视口 / 系统主题。
 *
 * ★ `viewport()` 是根约束的唯一出处（`Application::attach()` / `frame()` 的第二个参数）：
 *   逻辑单位的紧约束（客户区 / `scale()`），物理像素量化只在 `RenderSurface::resize()`。
 * ★ `scale()` 变化 ⇒ `DpiChanged` ⇒ 全树重建（不是 relayout）—— 它改 `build()` 输入
 *   （字号 / 间距 token 都会变）。
 *
 * @api platform
 */
interface Screen
{
    /**
     * DPI 缩放（1.0 = 96dpi；125% ⇒ 1.25）。
     *
     * ★ 分数缩放必须全程保留小数，不许中途取整 —— 取整点只有 `Scale::quantizeRect()`。
     */
    public function scale(): float;

    /**
     * 该窗口客户区的逻辑尺寸，作为根约束。
     *
     * 返回紧约束：窗口尺寸就是应用可用的全部空间，根子树没有"想多大就多大"的余地。
     *
     * ★ `Screen` 是**窗口级**的（`Platform::screen($windowHandle)`）：多窗口下每个
     *   窗口的客户区不同 ⇒ 根约束不同 ⇒ 必须由调用方指定是哪个窗口。
     */
    public function viewport(): BoxConstraints;

    /**
     * 系统深色模式。
     *
     * ★ Win32 来源：`WM_SETTINGCHANGE`（`lParam == "ImmersiveColorSet"`）或启动时读注册表
     *   `AppsUseLightTheme`。复用现有事件通道，不新增端口方法。
     */
    public function systemTheme(): SystemTheme;

    /**
     * 系统外观快照：明暗 + 高对比度 + HC 时用户选的系统色。
     *
     * ★ 每次现读，不缓存：HC 与明暗都是运行期事件，缓存就要配失效逻辑。
     * ★ `systemTheme()` 是它的明暗子集；新代码用这个，别让 HC 状态散在第二个通道里。
     */
    public function appearance(): SystemAppearance;

    /**
     * 当前窗口所在显示器的刷新率（Hz，近似值）；`null` / 非法值 ⇒ 调用方按 60Hz 兜底。
     *
     * ★ 按窗口查询：多屏可不同刷新率。值只作帧节奏提示，不是 vsync 相位；
     *   未知、虚拟屏、无头环境都允许答不上来。
     */
    public function refreshRate(): ?float;

    /**
     * 枚举显示器（物理像素 + 每屏缩放）。
     *
      * ★ **进程级**事实（不随窗口变），归"屏幕"域，不为它另开 `Platform` 方法。
      * ★ 顺序不保证：要"主屏在前"按 `$m->primary` 自己排（各平台枚举顺序都不稳定）。
     * ★ 空数组 = 平台没接 / 枚举不到（远程会话、无头环境、X11 未链 RandR），
     *   **不是错误** —— 调用方据此退化到"只有当前窗口所在屏"。
     * ★ 坐标空间与 `scale` 的关系见 {@see Monitor}（macOS 混合缩放按主屏 factor
     *   统一折算，不要拿副屏 `scale` 除它的 `bounds`）。
     *
     * @return list<Monitor>
     */
    public function monitors(): array;
}
