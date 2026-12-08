<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Rendering\Color;
use Drift\Text\TextStyle;

/**
 * 正文色的唯一出口：`TextStyle::$argb` → `Color`。
 *
 * ★ 换色只有一条路（A160）：角色色 / `style()` / `tone()` / `color()` 全在
 *   `TextStyleSpec::resolve()` 落成 `argb`，绘制层**只读不判**。
 * ★ `argb === -1` 是"未指定"。到了绘制层还出现，意味着上游漏了解析（主题角色色、
 *   `tone`、`color` 随便哪一层都会给它值）⇒ 按黑兜底。兜底只在这里：四处各写一遍
 *   "`-1` 就黑"会让它看起来像配色策略，其实它是对上游 bug 的降级。
 *
 * @api
 */
final class TextPaint
{
    public static function color(TextStyle $style): Color
    {
        $argb = $style->argb;

        return $argb === -1 ? Color::black() : Color::fromArgb($argb);
    }
}
