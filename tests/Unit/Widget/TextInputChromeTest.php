<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\EdgeInsets;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderObject;
use Drift\Layout\RenderTextArea;
use Drift\Layout\RenderTextField;
use Drift\Rendering\ColorToken;
use Drift\Rendering\MetricToken;
use Drift\Text\TextRole;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\InlineEditorBox;
use Drift\Widget\TextArea;
use Drift\Widget\TextField;
use Drift\Widget\TextEditorPalette;
use Drift\Widget\Widget;

/**
 * 三个输入盒的外观是**一份解析**：单行 / 多行 / 格内编辑只在行策略、井、内边距上
 * 各有一处显式差异。
 *
 * ★ 守的是"漏一处 = 静默错像素"：插入符宽传 0 看不见插入符、描边串成选中色、
 *   格内编辑多一层内边距让文字在进入编辑时横跳 —— 三种都不报错。
 * ★ 判据读渲染盒上的**解析结果**（`inputChrome()`），不读 Widget 字段：
 *   字段只要还在，两个 Box 就能各自漂。
 */
final class TextInputChromeTest extends SmokeTestCase
{
    public function testThreeSitesShareOneAppearance(): void
    {
        $ctx = smokeContext();
        $border = $ctx->metric(MetricToken::BorderWidth);
        $insets = EdgeInsets::symmetric($ctx->metric(MetricToken::Padding), $ctx->metric(MetricToken::Gap) * 0.5);

        $field = self::boxOf(TextField::make()->value('x'), $ctx, RenderTextField::class);
        $area = self::boxOf(TextArea::make()->value('x'), $ctx, RenderTextArea::class);
        $inline = self::boxOf(InlineEditorBox::make('x', 0, 0, 0), $ctx, RenderTextField::class);

        check('单行 · maxLines = 1（插入符几何依赖它）', $field?->inputChrome()->style->maxLines === 1);
        check('多行 · maxLines = 0（不限）', $area?->inputChrome()->style->maxLines === 0);
        check('格内 · maxLines = 1（与单行同一份样式规则）', $inline?->inputChrome()->style->maxLines === 1);

        foreach (['单行' => $field, '多行' => $area, '格内' => $inline] as $name => $box) {
            $width = $box?->inputChrome()->caretWidth ?? -1.0;
            check(
                $name . ' · 插入符宽 = BorderWidth 且 > 0（0 宽 = 看不见插入符，不报错）',
                $width === $border && $width > 0.0,
                \sprintf('%.2f', $width),
            );
        }

        foreach (['单行' => $field, '多行' => $area] as $name => $box) {
            $chrome = $box?->inputChrome();
            check($name . ' · 井底 = Pane', $chrome?->box->background?->toArgb() === $ctx->color(ColorToken::Pane)->toArgb());
            check($name . ' · 描边 = Border', $chrome?->box->borderColor?->toArgb() === $ctx->color(ColorToken::Border)->toArgb());
            check($name . ' · 描边宽 = BorderWidth', $chrome?->box->borderWidth === $border);
            check($name . ' · 圆角 = Radius', $chrome?->box->radius === $ctx->metric(MetricToken::Radius));
            check($name . ' · 内边距 = 对称(Padding, Gap/2)', $chrome?->insets->equals($insets) === true);
        }

        check(
            '格内 · 不画井（无底无边无圆角）',
            $inline?->inputChrome()->box->background === null
            && $inline?->inputChrome()->box->borderColor === null
            && $inline?->inputChrome()->box->radius === 0.0,
        );
        check('格内 · 零内边距（文字位置与静态格逐像素一致）', $inline?->inputChrome()->insets->isZero() === true);

        check(
            '占位符色同源（三处都是 Caption）',
            $field?->inputChrome()->placeholderColor->toArgb() === $ctx->textColor(TextRole::Caption)->toArgb()
            && $area?->inputChrome()->placeholderColor->toArgb() === $ctx->textColor(TextRole::Caption)->toArgb()
            && $inline?->inputChrome()->placeholderColor->toArgb() === $ctx->textColor(TextRole::Caption)->toArgb(),
        );

        $this->flushChecks();
    }

    public function testInvalidChangesOnlyTheBorderColor(): void
    {
        $ctx = smokeContext();
        $box = self::boxOf(TextField::make()->value('x')->error('必填'), $ctx, RenderTextField::class);

        check(
            '出错 · 描边 = Danger',
            $box?->inputChrome()->box->borderColor?->toArgb() === $ctx->color(ColorToken::Danger)->toArgb(),
        );
        check(
            '出错 · 底仍是 Pane（不跟着变）',
            $box?->inputChrome()->box->background?->toArgb() === $ctx->color(ColorToken::Pane)->toArgb(),
        );
        check(
            '出错 · 交互反馈也从 Danger 递进（不是恒 Border）',
            $box?->inputChrome()->borderColor->toArgb() === $ctx->color(ColorToken::Danger)->toArgb(),
        );

        // 上面守的是值对象里的字段；这里守「Box 真把它交给了盒子」——
        // 否则字段改对了、反馈仍用 Border，读字段的判据照样绿。
        $hover = $box === null
            ? null
            : (new \ReflectionProperty(RenderObject::class, 'interactionHover'))->getValue($box);
        check(
            '出错 · 悬停反馈色 = Danger 向正文色递进 28%',
            $hover !== null && $hover->toArgb() === TextEditorPalette::hoverBorder(
                $ctx->color(ColorToken::Danger),
                $ctx->color(ColorToken::Text),
            )->toArgb(),
            $hover === null ? '未落反馈色' : '',
        );

        $this->flushChecks();
    }

    private static function boxOf(Widget $widget, BuildContext $ctx, string $class): ?RenderBox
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
