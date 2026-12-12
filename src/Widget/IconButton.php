<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Rendering\Path;

/**
 * 纯图标按钮（工具栏 / 顶条右侧 / 卡片操作位）。
 *
 * ```php
 * IconButton::of(IconName::Search, '搜索')->onPressed(fn() => $this->search());
 * IconButton::of(IconName::Close, '关闭')->variant(ButtonVariant::Flat);
 * IconButton::path($myGlyph, '收藏')->onPressed(fn() => $this->star());
 * ```
 *
 * ★ `$label` **不进视觉**，只作可访问名（UIA `Name`）—— 纯图标按钮没有可读文本，
 *   不传名等于对读屏用户隐形。这也是它**必须**有两个参数的原因。
 *
 * ★ 为什么是 `of()` 而不是 `make()`：`Button::make(string $label): self` 是父类签名，
 *   子类改成"图标 + 名字"会 **Fatal**（`Declaration ... must be compatible`）——
 *   PHP 对静态方法同样查 LSP。`Size::of()` / `TextStyle::of()` 是同款先例。
 *
 * ★ 继承 `Button` 拿到全部行为链（焦点 / 键盘激活 / `command()` / 悬停 / 语义），
 *   本类只改"画什么"：`labelVisible = false` ⇒ `RenderButton` 收到空标签，
 *   于是不建 `RenderText`、尺寸退化成 `图标 + 四边等距内边距`（正方形）。
 *
 * @api
 */
final class IconButton extends Button
{
    public function __construct(IconName $icon, string $label)
    {
        parent::__construct($label);
        // 构造期直接赋字段（不走 `->icon()`：那条路要 `mutate()`，而 mutate 是
        // "封存后不许改"的检查点，构造期不该触发它）
        $this->icon = $icon;
        $this->labelVisible = false;
    }

    public static function of(IconName $icon, string $label): self
    {
        return new self($icon, $label);
    }

    /**
     * 自绘图标（归一化 0..1 路径，与 `Icon::path()` 同口径）。
     *
     * ★ 走构造再清掉内置图标字段：`$icon` 与 `$iconGlyph` 恰好一个非 null 是
     *   `Button::createRenderObject()` 的分支前提，占位值不能留。
     */
    public static function path(Path $glyph, string $label): self
    {
        $button = new self(IconName::Menu, $label);
        $button->icon = null;
        $button->iconGlyph = $glyph;

        return $button;
    }

    /**
     * ★ 覆写成**响亮失败**，不是沿用父类：`Button::make()` 里是 `new self`（= `Button`），
     *   `IconButton::make('保存')` 会静默返回一个**没有图标**的普通按钮 —— 而返回类型
     *   写着 `self`，读代码的人以为拿到了图标按钮，跑起来只是"图标不见了"。
     *   本类的图标是必填的，`make(label)` 无法表达 ⇒ 指回 `of()`（G2：要么生效，要么响）。
     */
    public static function make(string $label): self
    {
        throw new \LogicException(
            "IconButton::make() 无法表达图标（构造必需 IconName）⇒ 用 IconButton::of(\$icon, '{$label}')",
        );
    }
}
