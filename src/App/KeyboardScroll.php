<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Geometry\Axis;
use Drift\Input\KeyChord;
use Drift\Widget\Element;
use Drift\Widget\ScrollMetrics;
use Drift\Widget\States;

/**
 * 翻页键 → 滚动容器（焦点链的两条**默认动作**之一，另一条是 `FocusManager` 的方向键导航）。
 *
 * ★ 为什么住 `src/App/` 而不是搬进 `ScrollInputRouter`：翻页键必须先过焦点链的
 *   "这条链上有没有人认领"（`FocusManager::dispatchKey()` 的 `$declared`）。搬到
 *   `InputRouter` 那一层就得把 `$declared` 一起带出去 —— 于是"声明了 `keyboard()`
 *   的控件返回 `false` 让位"与"压根没人认领"再也分不开，框架会去翻一个明确声明
 *   归自己的控件。所以这里只搬**策略**，归属判据留在原处。
 * ★ 方向键归焦点、翻页键归滚动：翻页键不是焦点导航语义（`Table` / `TextArea` 自己
 *   认领它，走不到这里）。
 *
 * 无状态、无构造参数：入参就是回答"翻哪儿"所需的全部事实，所以能单独喂。
 *
 * @internal
 */
final class KeyboardScroll
{
    /**
     * 吃掉一次翻页键返回 `true`；不是翻页键 / 没有可翻的容器 ⇒ `false`（不吞键）。
     *
     * @param list<Element> $roots 收集根（焦点陷阱生效时只有陷阱内的那些）
     */
    public function handle(KeyChord $chord, ?Element $focused, array $roots): bool
    {
        // 先判键再找容器：焦点为空时找容器要走全树，而本方法对**每个**没人认领的键
        // 都会被调一次（打字、方向键都过这儿）—— 先走全树再发现"不是翻页键"是白烧。
        $down = $chord->is(KeyChord::pageDown());
        $up = $chord->is(KeyChord::pageUp());
        $home = $chord->is(KeyChord::home());
        $end = $chord->is(KeyChord::end());
        if (!$down && !$up && !$home && !$end) {
            return false;
        }

        $target = $this->target($focused, $roots);
        if ($target === null) {
            return false;
        }

        $size = $target->viewportExtent();
        $page = $target->scrollAxis() === Axis::Vertical ? $size->height : $size->width;
        if ($page <= 0.0) {
            return false;   // 装得下 / 盒没挂 ⇒ 没有可翻的内容，不吞键
        }

        $offset = $target->offset();
        if ($down) {
            $offset += $page;
        } elseif ($up) {
            $offset -= $page;
        } elseif ($home) {
            $offset = 0.0;
        } else {
            $offset = $target->maxOffset();
        }

        // 一条出口：四个分支算的都是"绝对偏移"，各写一次 `scrollTo` 只会让"哪个忘了夹取"藏起来。
        $target->scrollTo($offset);

        return true;
    }

    /**
     * 翻页的接收者：焦点所在的**最近**滚动容器；焦点为空 ⇒ 收集根里视口面积最大的那个。
     *
     * ★ 焦点在、但不在任何滚动容器里 ⇒ `null`，**不去猜远处那个** —— 猜到就是
     *   "按了别处动了"。焦点为空是另一回事：长文页压根没有可聚焦项，键盘用户除了
     *   滚轮没别的路，所以必须给个默认目标。
     * ★ 只认 `ScrollMetrics`（有绝对偏移的容器）。四个滚动容器都实现了它；
     *   `Table` / `TextArea` 在光标 / 插入符是焦点时会先自己认领翻页键，走不到这里 ——
     *   这一层是"焦点在它们内部的非认领控件上"时的兜底。
     *
     * @param list<Element> $roots
     */
    private function target(?Element $focused, array $roots): ?ScrollMetrics
    {
        for ($node = $focused; $node !== null; $node = $node->parent()) {
            $state = States::of($node);
            if ($state instanceof ScrollMetrics) {
                return $state;
            }
        }

        if ($focused !== null) {
            return null;
        }

        $best = null;
        $bestArea = 0.0;
        foreach ($roots as $root) {
            $candidate = $this->largestScrollable($root);
            if ($candidate === null) {
                continue;
            }

            $area = self::areaOf($candidate);
            if ($area > $bestArea) {
                $best = $candidate;
                $bestArea = $area;
            }
        }

        return $best;
    }

    /**
     * 子树里**视口面积最大**的滚动容器（`null` = 这块没有，或全为零面积）。
     *
     * ★ 不能取"树序第一个"：`showcase` 的左侧导航本身也是 `ScrollView`，而它在树序里
     *   排在内容区前面 ⇒ 翻的是侧栏。面积是这里唯一能做主的读数（侧栏是窄条）。
     * ★ 严格大于 ⇒ 并列时先序者胜，确定性仍由树序兜底。
     * ★ 零面积的不算（盒还没挂 / 内容装得下）：选了它，`handle()` 也只能靠
     *   `$page <= 0` 再拒一次 —— 那等于把"没找到"伪装成"找到了但翻不动"。
     */
    private function largestScrollable(Element $root): ?ScrollMetrics
    {
        $best = null;
        $bestArea = 0.0;
        $state = States::of($root);
        if ($state instanceof ScrollMetrics) {
            $area = self::areaOf($state);
            if ($area > 0.0) {
                $best = $state;
                $bestArea = $area;
            }
        }

        $root->visitChildren(function (Element $child) use (&$best, &$bestArea): void {
            $found = $this->largestScrollable($child);
            if ($found === null) {
                return;
            }

            $area = self::areaOf($found);
            if ($area > $bestArea) {
                $best = $found;
                $bestArea = $area;
            }
        });

        return $best;
    }

    private static function areaOf(ScrollMetrics $state): float
    {
        $size = $state->viewportExtent();

        return $size->width * $size->height;
    }
}
