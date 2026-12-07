<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 夹具：`ui-text-literal` 的已知错误 —— **每个落点恰好一处**。
 *
 * ★ 条数必须等于落点表（`UiTextLiteral::sinks()`）的条数：selftest 用这条对账
 *   「表里加了落点、夹具没跟上」。改表就要同步改这里。
 */
final class UiTextLiteralBad
{
    public function build(BuildContext $ctx, mixed $w, object $source): void
    {
        Text::make('加载中…');
        $w->title('设置');
        $w->label('姓名');
        $w->placeholder('请输入姓名');
        $w->helper('必填');
        $w->tooltip('点击提交');
        $w->semantics(SemanticsRole::Dialog, '确认');
        Text::of($source, '共 ');
    }
}
