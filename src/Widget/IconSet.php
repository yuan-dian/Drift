<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Rendering\Path;

/**
 * 内置图标的**图形数据**：SVG path `d` 串（0..1 方格）→ 目标尺寸的 `Path`。
 *
 * ★ 为什么数据是 SVG 串：图标的事实标准就是一段 `d`（Lucide / Feather / Material …），
 *   新增或替换图标只改字符串，不再写 `moveTo()` / `quadTo()` 构造链；解析走
 *   `Path::fromSvg()`，产出与手写构造同一张命令表。
 * ★ 为什么是 `Path` 而不是一堆 `drawLine`：一个图标 = **一个** `DisplayList` op；
 *   且曲线（`Search` 的圆）`drawLine` 表达不了。
 * ★ 为什么坐标在这里乘 `$size` 而不是用画布缩放：`Canvas` **没有 `scale`**
 *   （只有 `save` / `translate` / `restore`）—— 缩放必须在几何层做。
 * ★ 为什么 `Path` 在**构造渲染盒时**生成一次（不是每帧）：`RenderIcon` 持已缩放的
 *   Path，`size` 不变就不重建；`Icon` 是 `RenderBoxWidget`，重建时才走
 *   `createRenderObject()`。
 *
 * ★ 坐标口径：**0..1 的方格**，线宽另给（`RenderIcon` 按 `size` 推）。这样同一份
 *   数据在 12 / 16 / 24 / 32 上形状一致，加图标只改这里。
 *
 * @api
 */
final class IconSet
{
    /**
     * 图标名（`IconName` 的 value）→ SVG path `d`（0..1 方格）。
     *
     * ★ 圆（`Info` / `Search`）是四段二次贝塞尔，系数 `4/3·(√2−1)` 取 0.5523
     *   （逼近误差 < 0.03%）。
     * ★ `More` 的三个点与 `ListBullets` 的圆点画成极短横线（`Path` 无法画"零长描边"）。
     */
    private const array DATA = [
        'menu' => 'M 0.2 0.28 L 0.8 0.28 M 0.2 0.5 L 0.8 0.5 M 0.2 0.72 L 0.8 0.72',
        'close' => 'M 0.26 0.26 L 0.74 0.74 M 0.74 0.26 L 0.26 0.74',
        'check' => 'M 0.22 0.52 L 0.42 0.72 L 0.78 0.3',
        'arrow-left' => 'M 0.62 0.22 L 0.36 0.5 L 0.62 0.78',
        'arrow-right' => 'M 0.38 0.22 L 0.64 0.5 L 0.38 0.78',
        'arrow-up' => 'M 0.5 0.78 L 0.5 0.22 M 0.26 0.46 L 0.5 0.22 L 0.74 0.46',
        'arrow-down' => 'M 0.5 0.22 L 0.5 0.78 M 0.26 0.54 L 0.5 0.78 L 0.74 0.54',
        'chevron-down' => 'M 0.24 0.4 L 0.5 0.64 L 0.76 0.4',
        'plus' => 'M 0.5 0.2 L 0.5 0.8 M 0.2 0.5 L 0.8 0.5',
        'minus' => 'M 0.2 0.5 L 0.8 0.5',
        'search' => 'M 0.43 0.22 Q 0.545983 0.22 0.64 0.43 Q 0.64 0.545983 0.43 0.64 Q 0.314017 0.64 0.22 0.43 Q 0.22 0.314017 0.43 0.22 M 0.58 0.58 L 0.82 0.82',
        'more' => 'M 0.23 0.5 L 0.33 0.5 M 0.45 0.5 L 0.55 0.5 M 0.67 0.5 L 0.77 0.5',
        'grid' => 'M 0.22 0.22 L 0.78 0.22 L 0.78 0.78 L 0.22 0.78 L 0.22 0.22 M 0.5 0.22 L 0.5 0.78 M 0.22 0.5 L 0.78 0.5',
        'text-lines' => 'M 0.24 0.3 L 0.76 0.3 M 0.24 0.5 L 0.76 0.5 M 0.24 0.7 L 0.56 0.7',
        'square' => 'M 0.26 0.28 L 0.74 0.28 L 0.74 0.72 L 0.26 0.72 L 0.26 0.28',
        'list-bullets' => 'M 0.22 0.3 L 0.3 0.3 M 0.4 0.3 L 0.78 0.3 M 0.22 0.5 L 0.3 0.5 M 0.4 0.5 L 0.78 0.5 M 0.22 0.7 L 0.3 0.7 M 0.4 0.7 L 0.78 0.7',
        'bell' => 'M 0.28 0.66 L 0.28 0.46 Q 0.28 0.2 0.5 0.2 Q 0.72 0.2 0.72 0.46 L 0.72 0.66 M 0.22 0.66 L 0.78 0.66 M 0.44 0.76 L 0.56 0.76',
        'play' => 'M 0.34 0.24 L 0.74 0.5 L 0.34 0.76 L 0.34 0.24',
        'image' => 'M 0.22 0.3 L 0.78 0.3 L 0.78 0.72 L 0.22 0.72 L 0.22 0.3 M 0.28 0.66 L 0.44 0.48 L 0.56 0.6 L 0.64 0.52 L 0.74 0.64',
        'sliders' => 'M 0.22 0.36 L 0.78 0.36 M 0.4 0.28 L 0.4 0.44 M 0.22 0.64 L 0.78 0.64 M 0.62 0.56 L 0.62 0.72',
        'info' => 'M 0.5 0.22 Q 0.654644 0.22 0.78 0.5 Q 0.78 0.654644 0.5 0.78 Q 0.345356 0.78 0.22 0.5 Q 0.22 0.345356 0.5 0.22 M 0.5 0.34 L 0.5 0.36 M 0.5 0.44 L 0.5 0.66',
        'brush' => 'M 0.6 0.26 L 0.74 0.4 L 0.36 0.78 L 0.22 0.78 L 0.22 0.64 L 0.6 0.26',
    ];

    /**
     * 解析后的归一化基准路径缓存（按图标名）。SVG 解析一次约 0.03 ms，图标挂载
     * 每次都重解析不划算；`scaled()` 就地改 ⇒ 返回前必须 `clone`。
     *
     * @var array<string, Path>
     */
    private static array $base = [];

    public static function path(IconName $name, float $size): Path
    {
        $key = $name->value;
        if (!isset(self::$base[$key])) {
            self::$base[$key] = Path::fromSvg(self::DATA[$key]);
        }

        return (clone self::$base[$key])->scaled($size);
    }
}
