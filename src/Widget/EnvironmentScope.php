<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 面覆盖：整棵子树**合并**一份语境值（locale / 消息表 / 应用自定义）。
 *
 * 与 `ThemeScope` 同一形状、不同槽位：那个换"画成什么样"，这个换"在什么语境里"。
 * ★ 语义差异要记牢：主题是**整份替换**，语境值是**按键合并** —— 只声明 locale
 *   的 scope 不会把外层装好的消息表弄丢。嵌套时内层赢，没有特异性权重。
 *
 * 结构节点，不绘制、不进盒树。
 *
 * ```php
 * // 这一屏切英文。消息表是接口槽，必须走 withKey —— of() 按运行时类索引，
 * // 存进去的键会是 ArrayMessages，按 Messages::class 取不到。
 * EnvironmentScope::make(
 *     EnvironmentValues::of(new Locale('en'))
 *         ->withKey(Messages::class, new ArrayMessages(['calendar.weekday.1' => 'Mon'])),
 *     $page,
 * );
 * ```
 *
 * @api
 */
final class EnvironmentScope extends Widget
{
    public function __construct(
        private readonly EnvironmentValues $values,
        private readonly Widget $child,
    ) {
        parent::__construct();
    }

    public static function make(EnvironmentValues $values, Widget $child): self
    {
        return new self($values, $child);
    }

    public function values(): EnvironmentValues
    {
        return $this->values;
    }

    public function child(): Widget
    {
        return $this->child;
    }

    /** 面覆盖的落点：内层快照覆盖外层，兄弟节点不受影响。 */
    public function childContext(BuildContext $context): BuildContext
    {
        return $context->withEnv($context->envValues()->merge($this->values));
    }

    public function createElement(): Element
    {
        return new EnvironmentScopeElement($this);
    }
}
