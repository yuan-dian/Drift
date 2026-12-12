<?php
declare(strict_types=1);

namespace Drift\Geometry;

/**
 * 主轴对齐：`Flex` 把主轴上的**剩余空间**放到哪里。
 *
 * 与 `FlexAlign`（交叉轴）分家而不是合成一个枚举：`Stretch` 在主轴无意义
 *   （主轴拉伸由 `grow` 表达 —— 那是"占份额"，不是"对齐"），`SpaceBetween` 一系
 *   在交叉轴无意义（交叉轴没有"之间"可填）。合成一个枚举就得在两个消费点各写
 *   一遍"这个 case 在这里不合法"，漏一处即静默错位。
 *
 * ★ 只在**有界主轴且子项没吃满**时起作用：有 `grow` 子时剩余已被分光，
 *   `Start` 与 `Center` 落位相同 —— 对齐不是分配，是分配之后的落位。
 * ★ 负剩余（溢出）时对齐不参与：仍从起点排，交给 `Overflow` 策略。
 *
 * @api
 */
enum MainAlign
{
    /** 起点对齐（默认，与无主轴对齐时的行为逐像素一致） */
    case Start;

    /** 居中：剩余对半分到两端 */
    case Center;

    /** 终点对齐：剩余全给起点侧 */
    case End;

    /** 两端对齐：剩余平均分到子项**之间**；单个子退化为 `Start`（没有"之间"） */
    case SpaceBetween;

    /** 环绕：每个子两侧各得半份，共 `n` 份（首尾各半份） */
    case SpaceAround;

    /** 均分：首、尾、每个间隙各得一份，共 `n + 1` 份 */
    case SpaceEvenly;
}
