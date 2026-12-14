<?php
declare(strict_types=1);

namespace Drift\Dev\Golden;

use Drift\App\Frame;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Layout\RenderBox;
use Drift\Rendering\RenderSurface;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\Widget;

/**
 * 整页场景的元素树投影：**挂载一页、跑一帧、摊成带绝对矩形的扁平表**。
 *
 * ## 为什么不是一个观测子系统
 *
 * 这份数据只有一个消费者 —— golden 失败时把"哪块像素变了"翻成"那一带是谁"。
 * 观测活应用的面已经是 DevTools（`devtools/Session` 的查询族，含源码定位与因果），
 * 它要 app + 窗口 + session 生命周期；这里要的是"离屏、无窗口、显式宽高"跑完一帧。
 * 入口形状不同，硬接过去等于让闸门依赖调试链。
 *
 * ## 为什么在渲染时取，而不是事后另起一次挂载
 *
 * 归因描述的必须是**产出这批像素的那棵树**。另起一次挂载要重跑页面构造器，
 * 页面一旦有副作用（建 Store、注册 Future）就可能指错节点；顺带也让归因路径
 * 不必再抄一遍"这页要哪些构造参数"（那份接线以前抄在 `regionNodes()` 里）。
 *
 * ## 只留报告真读的五个字段
 *
 * 盒树、语义树、指令直方图、`key` 都曾在这里，但下游一个都没读 —— 它们各自的家
 * 是 DevTools 的 `boxes` / `semantics` / `paint` 查询与 `#key` 寻址。
 *
 * @internal 量具专用，不进公共 API
 */
final class PageTree
{
    /** 产物格式版本（字段增删要 +1，否则旧产物会被静默误读） */
    public const SCHEMA = 2;

    /**
     * 挂载并跑一帧 —— 走真管线（settle → layout → paint），不手抄顺序。
     *
     * ★ 手抄副本会漏掉"跳过重排"这类判据（MEMORY：量具复刻管线只复刻顺序不复刻判据）。
     */
    public static function mount(
        Widget $page,
        BuildContext $context,
        int $width,
        int $height,
        RenderSurface $surface,
    ): Element {
        $element = $page->createElement();
        $element->mount(null, $context);
        (new Frame($surface))->run(
            $element,
            BoxConstraints::tight(new Size((float) $width, (float) $height)),
            0.0,
        );

        return $element;
    }

    /**
     * 元素树 DFS（文档顺序）⇒ 扁平表。
     *
     * `p` 是**结构路径**（子序号用 `.` 连），不是数组下标 —— 加一个兄弟节点时后面
     * 所有下标都错位，路径不会；报告按它做折叠，归因按它配对。
     * `r` 是绝对矩形，取自 `RenderBox::absoluteOrigin()`（沿父链自己累加都是 bug）；
     * 无盒节点（`StatelessWidget` 之类）记全 `null`，不参与几何命中。
     *
     * @return list<array{p:string, d:int, w:string, b:string, r:array{0:?float, 1:?float, 2:?float, 3:?float}}>
     */
    public static function flatten(Element $root): array
    {
        /** @var list<array{0: Element, 1: string, 2: int}> $stack */
        $stack = [[$root, '0', 0]];
        $out = [];

        while ($stack !== []) {
            [$element, $path, $depth] = array_pop($stack);

            $box = $element->effectiveBox();
            $rect = [null, null, null, null];
            $boxClass = '';
            if ($box !== null) {
                $boxClass = self::shortName($box);
                [$x, $y] = RenderBox::absoluteOrigin($box);
                $size = $box->size();
                $rect = [$x, $y, $size?->width, $size?->height];
            }

            $out[] = [
                'p' => $path,
                'd' => $depth,
                'w' => self::shortName($element->widget()),
                'b' => $boxClass,
                'r' => $rect,
            ];

            $children = [];
            $element->visitChildren(static function (Element $child) use (&$children): void {
                $children[] = $child;
            });
            // 逆序入栈 ⇒ 弹出顺序 = 文档顺序（确定性是比对的前提）
            for ($i = count($children) - 1; $i >= 0; $i--) {
                $stack[] = [$children[$i], $path . '.' . $i, $depth + 1];
            }
        }

        return $out;
    }

    private static function shortName(object $o): string
    {
        $class = get_class($o);
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }
}
