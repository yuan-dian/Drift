<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Platform\SurfaceProvider;
use Drift\Rendering\RenderSurface;

/**
 * Win32 的表面提供者。
 *
 * ★ 同一窗口只造一个 surface：`Application` 持有它每帧调用，每次 new 会让 `resize()`
 *   设的尺寸丢掉，表现为"窗口拉大后画面还是原大小"。
 * ★ 句柄只作为身份（数组键 / 传给 surface），不解引用 —— 解引用在桥里。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\SurfaceProvider`
 */
final class Win32SurfaceProvider implements SurfaceProvider
{
    /**
     * 默认后端（编译进产物）：`'soft'` = PHP 软光栅，`'skia'` = Skia 光栅。
     *
     * ★ 默认 skia：软光栅文字来自位图字体（CJK 16×16 二值），上屏必然点阵放大 ——
     *   那是数据形态的上限，不是调参能解决的。Skia 走真 TTF + 抗锯齿，顺带补齐字集。
     * ★ 字体查找先试 exe 所在目录（`ensureFont()`），分发时把 `fonts/` 放 exe 旁即可；
     *   找不到时记 Diagnostic 并如实不画（不中止）。
     * ★ 软光栅仍可选（`new Win32Platform('soft')`）：它是 golden / conformance 的确定性
     *   测试后端。后端由组合根显式决定，不是环境变量（nano-hygiene 禁 getenv/putenv）。
     */
    private const string DEFAULT_RENDERER = 'skia';

    private ?RenderSurface $surface = null;

    /**
     * @param string|null $renderer `'skia'` = Skia 光栅（默认）；`'soft'` = 软光栅；
     *   `null` / 其它值 = `DEFAULT_RENDERER`
     */
    public function __construct(
        private readonly int $windowHandle,
        private readonly ?string $renderer = null,
    ) {
    }

    public function surface(): RenderSurface
    {
        return $this->surface ??= $this->create();
    }

    private function create(): RenderSurface
    {
        if ($this->backend() === 'skia') {
            return new Win32SkiaSurface($this->windowHandle);
        }
        return new Win32RasterSurface($this->windowHandle);
    }

    /**
     * 选后端：认 `'skia'` / `'soft'`，其余（含 `null`）退回 `DEFAULT_RENDERER`。
     *
     * ★ `'soft'` 必须显式认下，否则会被静默翻成 skia（"软光栅可选"成空话，最难查）。
     * ★ 未知值退回默认、不报错也不引 `Errors`（平台层不依赖错误出口）。
     * ★ 做成静态纯函数是为可测：两个失败模式都静默，smoke 要能直接调一行钉住。
     *
     * @internal 公开只为可测；后端由组合根决定
     */
    public static function resolveBackend(?string $renderer): string
    {
        if ($renderer === 'skia' || $renderer === 'soft') {
            return $renderer;
        }
        return self::DEFAULT_RENDERER;
    }

    /** 实例侧只是转调 —— 逻辑**只有一份**，避免两处实现改漏一处就分叉 */
    private function backend(): string
    {
        return self::resolveBackend($this->renderer);
    }
}
