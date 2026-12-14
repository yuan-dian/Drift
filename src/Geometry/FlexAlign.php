<?php
declare(strict_types=1);

namespace Drift\Geometry;

/**
 * 交叉轴对齐：`Flex` 的 `Start`/`Center`/`End`/`Stretch`/`Baseline`。
 *
 * 与 `Alignment`（-1..1 的连续二维对齐）同族，故落在几何层：
 * `Modifier` 要持有它，而渲染层不能反向依赖布局层。
 *
 * ★ `Baseline` 不破分层：枚举只起个名、不读度量，基线距离由 `RenderBox::baseline()`
 *   回答，而 `Layout` 本来就允许依赖 `Text`。
 *
 * @api
 */
enum FlexAlign
{
    /** 交叉轴起点 */
    case Start;
    case Center;
    case End;
    /** 拉满交叉轴 —— 交叉轴无界时退化为 `Start`（拉不满空气） */
    case Stretch;

    /**
     * 首行基线对齐：一组混排（不同字号 / 图标 + 文字）摆到同一条基线上。
     *
     * 只在水平 `Row` 上有意义；`Column` / `Wrap` 上声明按 `Start` 排并留一条 `[DX]` 诊断
     * （静默当 `Start` 会让人以为是字体问题）。无基线的子盒**按底边**参与。
     */
    case Baseline;
}
