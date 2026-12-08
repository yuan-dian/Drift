<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderTextArea;
use Drift\Layout\RenderTextField;
use Drift\Text\TextRole;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\TextArea;
use Drift\Widget\TextField;
use Drift\Widget\Widget;

/**
 * 输入控件的正文色只有一条路：`TextStyle::$argb`。
 *
 * ★ 单行曾经有第二条（`-1` ⇒ 黑），多行更彻底 —— 另收一个 `Color $textColor`
 *   构造参数，而 `TextAreaBox` 造的样式根本不带色。两个控件必须同源，否则
 *   "换色只剩一条路"（A160）对它们不成立：换主题要同时改参数与样式，漏一处就静默不同步。
 *
 * ★ 判据取渲染盒上解析后的样式，不读构造参数：参数只要还在，就能各自漂移。
 */
final class TextEditorColorTest extends SmokeTestCase
{
    public function testTextColorLivesInTheStyle(): void
    {
        $ctx = smokeContext();
        $body = $ctx->theme()->textColor(TextRole::Body)->toArgb();

        $field = self::mountBox(TextField::make()->value('x'), $ctx, RenderTextField::class);
        check(
            'TextField · 正文色在样式里（Body 角色的 argb，不是第二个参数）',
            $field instanceof RenderTextField && $field->style()->argb === $body,
            $field instanceof RenderTextField ? \sprintf('%08X', $field->style()->argb) : '没找到盒',
        );

        $area = self::mountBox(TextArea::make()->value('x'), $ctx, RenderTextArea::class);
        check(
            'TextArea · 正文色与单行同一个来源（不再单传 Color）',
            $area instanceof RenderTextArea && $area->style()->argb === $body,
            $area instanceof RenderTextArea ? \sprintf('%08X', $area->style()->argb) : '没找到盒',
        );

        $this->flushChecks();
    }

    private static function mountBox(Widget $widget, BuildContext $ctx, string $class): ?RenderBox
    {
        $element = $widget->createElement();
        $element->mount(null, $ctx);
        $element->settle();

        return self::findBoxOf($element, $class);
    }

    private static function findBoxOf(Element $element, string $class): ?RenderBox
    {
        $box = $element->effectiveBox();
        if ($box instanceof $class) {
            return $box;
        }

        for ($i = 0; $i < $element->childCount(); $i++) {
            $child = $element->childAt($i);
            if ($child === null) {
                continue;
            }

            $found = self::findBoxOf($child, $class);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
