<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 光栅后端身份：偏好（应用要什么）× 可用性（环境有什么）。
 *
 * ★ 用 enum 而不是字符串：写错后端名在类型层面就不存在，不会静默跑成另一个后端。
 * ★ 两个维度缺一不可。只看偏好 ⇒ 纯 PHP 下默认 Skia 会调不存在的桥；
 *   只看可用性 ⇒ 无法显式选软光栅（golden / conformance 需要确定性后端）。
 * ★ 探测可注入：`$probe` 只回答桥是否可用，测试不必真删桥。
 * ★ 后端由组合根显式决定，不读环境变量。
 *
 * @api platform
 */
enum RenderBackend: string
{
    case Skia = 'skia';

    /** 软光栅：golden / conformance / 无桥回退（生产真机走 Skia） */
    case Soft = 'soft';

    /** 默认 Skia；无桥时由 {@see self::resolve()} 退化到 Soft */
    public const self DEFAULT = self::Skia;

    /**
     * 偏好 → 实际后端。
     *
     * @param self|null $preference `null` = 默认后端
     * @param (\Closure(): bool)|null $probe 桥是否可用；`null` ⇒ 现场探测
     */
    public static function resolve(?self $preference, ?\Closure $probe = null): self
    {
        $want = $preference ?? self::DEFAULT;

        if ($want === self::Soft) {
            return self::Soft;
        }

        $available = $probe !== null
            ? $probe()
            : \function_exists('drift_skia_canvas_create');

        return $available ? self::Skia : self::Soft;
    }
}
