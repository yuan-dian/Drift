<?php
declare(strict_types=1);

namespace Drift\Geometry;

/**
 * 交叉轴对齐：`Flex` 的 `Start`/`Center`/`End`/`Stretch` 四个离散位置。
 *
 * 与 `Alignment`（-1..1 的连续二维对齐）同族，故落在几何层：
 * `Modifier` 要持有它，而渲染层不能反向依赖布局层。
 *
 * ★ 没有 `Baseline`：要拿文本度量才知道基线在哪，而布局不许依赖文本 ⇒ 留到控件层。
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
}
