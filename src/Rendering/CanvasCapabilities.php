<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Errors;

/**
 * 后端能力登记：按 profile 声明每个 op 的支持档位。
 *
 * ★ 唯一事实源：`PROFILES` 的每行是一个后端 profile，每列是一个 op；
 *   各后端 `capabilities()` 返回对应 profile 的 `CapabilityTable`，契约测试对账。
 * ★ 档位相对参考语义（Skia CPU）判定：`exact` 同义，`approximate` 有登记降级，
 *   `unsupported` 发起即响亮失败。降级说明住 `NOTES`。
 * ★ `RECT` / `TEXT` / `SAVE` / `CLIP_RECT` 等原语无条件支持，不在表里。
 *
 * @api
 */
final class CanvasCapabilities
{
    public const string OP_ELLIPSE = 'ellipse';
    public const string OP_LINE = 'line';
    public const string OP_GRADIENT = 'gradient';
    public const string OP_DASH = 'dash';
    public const string OP_CLIP_PATH = 'clip_path';
    public const string OP_PATH = 'path';
    public const string OP_LAYER = 'layer';
    public const string OP_BACKDROP = 'backdrop';
    public const string OP_IMAGE = 'image';
    public const string OP_SHADOW = 'shadow';

    public const string PROFILE_SOFT_RASTER = 'soft-raster';
    public const string PROFILE_SKIA_CPU = 'skia-cpu';
    /** 声明档位，尚未启用（deps 未开 Ganesh）；能力面与 skia-cpu 同 */
    public const string PROFILE_SKIA_GPU = 'skia-gpu';

    /**
     * profile => [op => 档位字符串]。每个 profile 必须列全所有 op。
     *
     * @var array<string, array<string, string>>
     */
    public const array PROFILES = [
        self::PROFILE_SOFT_RASTER => [
            self::OP_ELLIPSE => 'exact',
            self::OP_LINE => 'exact',
            self::OP_GRADIENT => 'approximate',
            self::OP_DASH => 'approximate',
            self::OP_CLIP_PATH => 'approximate',
            self::OP_PATH => 'approximate',
            self::OP_LAYER => 'exact',
            self::OP_BACKDROP => 'approximate',
            self::OP_IMAGE => 'approximate',
            self::OP_SHADOW => 'unsupported',
        ],
        self::PROFILE_SKIA_CPU => [
            self::OP_ELLIPSE => 'exact',
            self::OP_LINE => 'exact',
            self::OP_GRADIENT => 'exact',
            self::OP_DASH => 'exact',
            self::OP_CLIP_PATH => 'exact',
            self::OP_PATH => 'exact',
            self::OP_LAYER => 'exact',
            self::OP_BACKDROP => 'exact',
            self::OP_IMAGE => 'exact',
            self::OP_SHADOW => 'exact',
        ],
        self::PROFILE_SKIA_GPU => [
            self::OP_ELLIPSE => 'exact',
            self::OP_LINE => 'exact',
            self::OP_GRADIENT => 'exact',
            self::OP_DASH => 'exact',
            self::OP_CLIP_PATH => 'exact',
            self::OP_PATH => 'exact',
            self::OP_LAYER => 'exact',
            self::OP_BACKDROP => 'exact',
            self::OP_IMAGE => 'exact',
            self::OP_SHADOW => 'exact',
        ],
    ];

    /** op => 语义 / 近似偏差说明 */
    public const array NOTES = [
        self::OP_ELLIPSE => '外接矩形内切，居中描边口径',
        self::OP_LINE => '胶囊体谓词，端点一次量化',
        self::OP_GRADIENT => '近似端：逐像素插值、无抗锯齿，与参考着色器采样口径不同',
        self::OP_DASH => '近似端：虚线仅线段为真；矩形 / 椭圆 / 路径描边退化为实线',
        self::OP_CLIP_PATH => '近似端：每行区间掩码、硬边无抗锯齿、奇偶规则',
        self::OP_PATH => '近似端：硬边无抗锯齿，只做 Miter join + Butt cap',
        self::OP_LAYER => '整层离屏合成：层内先合成再按 alpha 混合，与 Skia 同语义',
        self::OP_BACKDROP => '近似端：空实现，不模糊，退化为半透明面板',
        self::OP_IMAGE => '近似端：最近邻采样，1:1 逐字节相同，缩放时与双线性不同',
        self::OP_SHADOW => '缺位端直接 drawShadow 响亮失败，ShadowPainter 降级形状',
    ];

    /** 按 profile 取能力表；未知 profile 抛异常（写错名字不许静默降级） */
    public static function forProfile(string $profile): CapabilityTable
    {
        $row = self::PROFILES[$profile] ?? null;
        if ($row === null) {
            throw new \InvalidArgumentException(\sprintf('未知渲染后端 profile：%s', $profile));
        }

        $levels = [];
        foreach ($row as $op => $level) {
            $levels[$op] = CapabilityLevel::from($level);
        }

        return new CapabilityTable($profile, $levels);
    }

    /** 线段的 Fill 风格检查（两个后端同一口径）：Fill 语义不存在，静默按 1px 画最难查。 */
    public static function assertStrokePaint(Paint $paint, string $op): void
    {
        if (!$paint->isStroke()) {
            Errors::report(\sprintf(
                '「%s 只支持描边」—— 收到的是填充风格的画笔。两条修法：'
                . '① 改用 Paint::stroke(颜色, 宽度)；② 要实心形状就用 drawRect 或 Path。',
                $op,
            ));
        }
    }

    /** 后端遇到未实现 op 时的失败消息（E-OP-UNSUPPORTED）：现象 + op 名 + 两条修法。 */
    public static function unsupportedMessage(string $op, string $backend, string $tier): string
    {
        return \sprintf(
            '「%s 不支持 %s」—— 绘制时发起了这个操作（%s 层），但当前后端没有实现它。'
            . '两条修法：① 换用实现了该层的后端（如 Skia 后端）；'
            . '② 改用已支持的操作，发起前用画布的 capabilities() 查一次能力。',
            $backend,
            $op,
            $tier,
        );
    }
}
