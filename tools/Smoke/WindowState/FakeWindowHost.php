<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\WindowState;

use Drift\Geometry\Point;
use Drift\Geometry\Rect;
use Drift\Geometry\Size;
use Drift\Input\CursorShape;
use Drift\Platform\WindowHost;
use Drift\Platform\WindowMaterial;
use Drift\Platform\WindowMaterialCapabilities;

/**
 * `WindowHost` 的测试替身（§5.4 `WindowStateStore` 的夹具底）。
 *
 * ★ **为什么要替身而不是真窗口**：`WindowStateStore` 的全部契约都在
 *   "读 → 校验 → 降级 / 写"这一段，而窗口由 `Win32WindowHost` 管（真机侧）。
 *   替身让 store 的每条分支在**解释器里**就能跑到，不依赖 cl.exe 构建 ——
 *   这正是 T1/T2 分级里"廉价闸门"的意思。
 * ★ `place()` 的调用被**逐个录下来**（含参数），断言的是"还原动作真的发生了"，
 *   而不是"没抛异常"。
 */
final class FakeWindowHost implements WindowHost
{
    /** @var list<array{0: Rect, 1: bool}> */
    public array $placed = [];

    private bool $fullscreen = false;

    private bool $alwaysOnTop = false;

    public function __construct(
        private ?Point $position = null,
        private Size $client = new Size(0.0, 0.0),
        private bool $maximized = false,
    ) {
    }

    public function createWindow(string $title, int $width, int $height): int
    {
        return 7;   // 固定假句柄
    }

    public function show(int $windowHandle): void
    {
    }

    /** 夹具：隐藏 / 聚焦调用次数 */
    public int $hides = 0;

    public int $focuses = 0;

    public function hide(int $windowHandle): void
    {
        ++$this->hides;
    }

    public function focus(int $windowHandle): void
    {
        ++$this->focuses;
    }

    /** 夹具：`close()` 被调用的次数（= 请求关闭，不一定会销毁） */
    public int $closeRequests = 0;

    public function close(int $windowHandle): void
    {
        ++$this->closeRequests;
    }

    /**
     * 夹具：**执行**关闭的次数（`EventLoop` 在应用同意之后调的）。
     *
     * ★ 与 `closeRequests` 分开记：这正是"请求 / 执行"二分的可证伪点 ——
     *   应用拒绝时执行次数必须是 0，而请求次数照常增长。
     */
    public int $destroys = 0;

    public function destroy(int $windowHandle): void
    {
        ++$this->destroys;
        $this->alive = false;
    }

    /**
     * 夹具：窗口是否"还活着"。`destroy()` 之后变 `false`（模拟壳的 `IsWindow`）。
     *
     * ★ 可显式置 `false`（`$host->alive = false`）来模拟"**没有守卫的窗口**被
     *   用户点 X 直接销毁"—— 那条路上框架收不到任何事件，只能靠这个查询发现。
     */
    public bool $alive = true;

    public function isAlive(int $windowHandle): bool
    {
        return $this->alive;
    }

    /** 夹具：最后一次 `setCloseGuard()` 的值（`null` = 从未调用） */
    public ?bool $closeGuarded = null;

    public function setCloseGuard(int $windowHandle, bool $armed): void
    {
        $this->closeGuarded = $armed;
    }

    public function setTitle(int $windowHandle, string $title): void
    {
    }

    /** 夹具：记录最后一次设的最小尺寸（真机行为由 WM_GETMINMAXINFO 挡，头侧只验接线） */
    public ?array $minSize = null;

    public function setMinSize(int $windowHandle, int $width, int $height): void
    {
        $this->minSize = [$width, $height];
    }

    /**
     * 夹具：记录**最后一次**应用的材质（P1 收敛，2026-10-26）。
     *
     * ★ 记一份而不是"列表"：材质是**一次性快照**（壳按值调和、与调用顺序无关），
     *   没有"先开再关"的真实用法 —— 要改外观就重新 `applyMaterial()` 一份新值对象。
     *   ★ `$windowHandle` 在这里被忽略（假窗不区分句柄）—— 与 `place()` 等夹具一致。
     */
    public ?WindowMaterial $material = null;

    public function applyMaterial(int $windowHandle, WindowMaterial $material): void
    {
        $this->material = $material;
    }

    /**
     * 夹具：报告一份"全能力"平台（opacity / 逐像素 / blur / acrylic / 圆角都支持）。
     *
     * ★ 替身的目的不是模拟 Win10 限制，而是让"应用的自适应分支"能跑 —— 返回全 true
     *   才能让测试覆盖到"能力齐全"那条路径。要测"降级"分支应由测试自行构造
     *   一个 `materialCapabilities()` 返回受限值的替身，而不是在这里分叉。
     */
    public function materialCapabilities(int $windowHandle): WindowMaterialCapabilities
    {
        return WindowMaterialCapabilities::fromBits(0x01 | 0x02 | 0x04 | 0x08 | 0x10);
    }

    /** 夹具：记录无边框请求的拖动带高度（逻辑像素；真机行为在壳里，头侧只验接线） */
    public ?int $framelessDragHeight = null;

    public function setFrameless(int $windowHandle, int $dragHeight): void
    {
        $this->framelessDragHeight = $dragHeight;
    }

    /** 夹具：`beginDrag()` 调用次数（AppBar 拖动接线的断言目标） */
    public int $dragStarts = 0;

    public function beginDrag(int $windowHandle): void
    {
        ++$this->dragStarts;
    }

    /** 夹具：窗口按钮调用次数（自绘最小化/最大化按钮的接线断言） */
    public int $minimizes = 0;

    public function minimize(int $windowHandle): void
    {
        ++$this->minimizes;
    }

    public int $maximizeToggles = 0;

    public function maximizeToggle(int $windowHandle): void
    {
        ++$this->maximizeToggles;
    }

    public function clientSize(int $windowHandle): Size
    {
        return $this->client;
    }

    public function isMaximized(int $windowHandle): bool
    {
        return $this->maximized;
    }

    /** 假窗口也记状态：全屏切换的**幂等性**要靠它验（重复设 true 不重抓还原点） */
    public function setFullscreen(int $windowHandle, bool $on): void
    {
        $this->fullscreen = $on;
    }

    public function isFullscreen(int $windowHandle): bool
    {
        return $this->fullscreen;
    }

    public function setAlwaysOnTop(int $windowHandle, bool $on): void
    {
        $this->alwaysOnTop = $on;
    }

    public function alwaysOnTop(): bool
    {
        return $this->alwaysOnTop;
    }

    public function setCursor(int $windowHandle, CursorShape $shape): void
    {
    }

    public function position(int $windowHandle): ?Point
    {
        return $this->position;
    }

    public function place(int $windowHandle, Rect $rect, bool $maximized): void
    {
        $this->placed[] = [$rect, $maximized];
    }

    /** @var list<array<string,mixed>> 记录 pushSemantics 收到的扁平节点（UIA 夹具断言，§9 / M5） */
    public array $pushedSemantics = [];

    public function pushSemantics(int $windowHandle, array $flatNodes): void
    {
        $this->pushedSemantics = $flatNodes;
    }

    /** @var list<array{int, string, bool}> 记录 announce 调用（读屏播报夹具断言） */
    public array $announces = [];

    public function announce(int $windowHandle, string $message, bool $assertive): void
    {
        $this->announces[] = [$windowHandle, $message, $assertive];
    }
}
