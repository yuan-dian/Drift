<?php
declare(strict_types=1);

namespace Drift\Theme;

use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\ThemeScopeElement;
use Drift\Widget\Widget;

/**
 * 面覆盖：整棵子树换一份主题。
 *
 * 与点覆盖（`ThemeData::withColor()`，改一个 token）区分：面覆盖不改 token 表，
 * 改的是"这一片子树去哪张表里取值"。
 *
 * 两种写法：
 * ```php
 * // ① 换一份现成的表：这一屏暗色，里面的按钮/文字自动换表，调用点一个字不改
 * ThemeScope::make(ThemeData::dark(), $page)
 *
 * // ② 从**父主题**派生：注册过的扩展、应用自定义 token 全部带过来
 * ThemeScope::derive(static fn (ThemeData $t): ThemeData => $t->withColor(...), $page)
 * ```
 *
 * ★ ②存在的理由：`make()` 要一份完整主题，于是"只想改一个 token"的调用方要么现造
 *   `ThemeData::light()`（注册过的 `ButtonTheme` 就在这棵子树里丢了），要么把 `$theme`
 *   一路当参数传下来。两种都是 footgun，且都靠注释防 —— 派生把它变成一行。
 *
 * 嵌套时最内层赢，没有特异性权重：外层把 ThemeData 写进 ctx，内层再覆盖一次。
 * 结构节点，不绘制、不进盒树；`->background()` 这类修饰对它没有视觉效果。
 *
 * @api
 */
final class ThemeScope extends Widget
{
    /**
     * 两者恰有一个：`$data` = 整份替换，`$derive` = 从父主题派生。
     *
     * ★ 不用 `ThemeData|Closure` 联合类型：tpc 下联合退化成 `php::Var`（同
     *   `BoxStyle` 的渐变字段），两个可空字段由 `resolve()` 一处收敛。
     */
    private function __construct(
        private readonly ?ThemeData $data,
        private readonly ?\Closure $derive,
        private readonly Widget $child,
    ) {
        parent::__construct();
    }

    public static function make(ThemeData $data, Widget $child): self
    {
        return new self($data, null, $child);
    }

    /**
     * 从父主题派生一份再覆盖子树。
     *
     * @param \Closure(ThemeData): ThemeData $derive 收父主题，返回子树的主题
     */
    public static function derive(\Closure $derive, Widget $child): self
    {
        return new self(null, $derive, $child);
    }

    /** 整份替换的那份主题；`derive()` 造的没有 ⇒ null */
    public function data(): ?ThemeData
    {
        return $this->data;
    }

    public function child(): Widget
    {
        return $this->child;
    }

    /**
     * 面覆盖的落点：把子层的 ctx 换成带这份主题的那份。
     *
     * `derive()` 在这里才拿到父主题 —— 它必须读**当前** ctx，不是构造时的那份，
     * 否则同一份 Widget 在亮/暗两棵子树里会派生出同一个结果。
     */
    public function childContext(BuildContext $context): BuildContext
    {
        return $context->withTheme($this->resolvedTheme($context->theme()));
    }

    private function resolvedTheme(ThemeData $parent): ThemeData
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $derive = $this->derive;

        return $derive === null ? $parent : $derive($parent);
    }

    /** 这个节点要自己的 Element：包住一棵子树，还要改子树的环境 */
    public function createElement(): Element
    {
        return new ThemeScopeElement($this);
    }
}
