<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 系统字体懒加载集合（AppScope 用）：启动只带内置/包内字体面，
 * 首次需要**命名家族**或当前链缺字（彩色 emoji 回退等）时才枚举系统字体。
 *
 * ★ 为什么：`AppScope::metrics()` 在 attach 首帧同步解析全部系统字体面（本机
 *   341 个 face 的扫描 + 解析 ≈ 300ms），是冷启动首帧未归属的大头；而绝大多数
 *   界面只用逻辑家族 `sans` 与包内字体，根本不碰系统字体。
 * ★ 语义不变：一旦触发，加载器返回包含全部系统面的新集合；此前已解出的链
 *   仍由新集合重建（加载器内部登记新面后重新 `collection()`）。
 * ★ 里面只做"要不要加载"的判断与一次转发，不缓存 family→face 结果（由内层
 *   `DeterministicFontCollection` 缓存）。
 *
 * @internal
 */
final class LazyFontCollection implements FontCollection
{
    private ?FontCollection $inner = null;

    private bool $loadedSystems = false;

    /**
     * @param \Closure(): FontCollection $base 只用内置/包内面构建的集合
     * @param \Closure(): FontCollection $withSystems 描上系统字体面后的集合（每次调用返回新集合）
     */
    public function __construct(
        private readonly \Closure $base,
        private readonly \Closure $withSystems,
    ) {
    }

    public function resolve(
        FontFamily $family,
        FontWeight $weight,
        FontSlant $slant,
        FontWidth $width = FontWidth::Normal,
        array $variations = [],
    ): array {
        $inner = $this->inner();
        $chain = $inner->resolve($family, $weight, $slant, $width, $variations);
        // 命名家族没命中，且系统面还没枚举过 ⇒ 枚举一次再解析（逻辑家族走默认链，不在此列）
        if ($chain === [] && !$family->isLogical() && !$this->loadedSystems) {
            $inner = $this->loadSystems();
            $chain = $inner->resolve($family, $weight, $slant, $width, $variations);
        }

        return $chain;
    }

    public function faceFor(
        int $codepoint,
        FontFamily $family,
        FontWeight $weight,
        FontSlant $slant,
        FontWidth $width = FontWidth::Normal,
        array $variations = [],
    ): FontFace {
        $inner = $this->inner();
        $face = $inner->faceFor($codepoint, $family, $weight, $slant, $width, $variations);
        // 当前链没有这个字形（如 emoji / 系统特有文种）⇒ 系统面里可能回退得到
        if ($face instanceof NotdefFontFace && !$this->loadedSystems) {
            $inner = $this->loadSystems();
            $face = $inner->faceFor($codepoint, $family, $weight, $slant, $width, $variations);
        }

        return $face;
    }

    private function inner(): FontCollection
    {
        return $this->inner ??= ($this->base)();
    }

    private function loadSystems(): FontCollection
    {
        $this->loadedSystems = true;

        return $this->inner = ($this->withSystems)();
    }
}
