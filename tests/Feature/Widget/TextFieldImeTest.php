<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Widget;

use Drift\App\Application;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\ImeEvent;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Layout\RenderTextField;
use Drift\Widget\Column;
use Drift\Widget\TextField;
use Drift\Widget\TextFieldState;
use Drift\Widget\Widget;

/**
 * 输入框的 IME 组字链路（`InputRouter → TextEditingBridge → EditableTextState → TextDraft`）。
 *
 * 框的是两件容易做反的事：预编辑串不能触发 `onChanged`（受控值没变），
 * 提交 / 失焦必须把组字按普通输入收口（通知一次、整段一步撤销）。
 */
final class TextFieldImeTest extends SmokeTestCase
{
    private function app(): ImeFieldApplication
    {
        $app = new ImeFieldApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::loose(new Size(300.0, 140.0)));

        return $app;
    }

    private function fieldState(ImeFieldApplication $app): TextFieldState
    {
        $field = $app->rootElement()?->findElement(
            static fn($el): bool => $el->widget() instanceof TextField
        );
        $state = $field?->findStateOf(TextFieldState::class);
        self::assertInstanceOf(TextFieldState::class, $state);

        return $state;
    }

    private function focusFirst(ImeFieldApplication $app): void
    {
        $app->dispatchInput(KeyEvent::down(KeyChord::tab()));
    }

    public function testPreeditDoesNotNotifyCommitDoes(): void
    {
        $app = $this->app();
        $this->focusFirst($app);

        $app->dispatchInput(ImeEvent::preedit('ni'));
        check('IME · 预编辑串进了草稿文本', $this->fieldState($app)->text() === 'abni', $this->fieldState($app)->text());
        check('IME · 预编辑串不通知 onChanged', $app->seen0 === [], json_encode($app->seen0, JSON_UNESCAPED_UNICODE));

        $app->dispatchInput(ImeEvent::preedit('nihao', 3));
        check('IME · 组字更新整段替换且仍不通知', $app->seen0 === [] && $this->fieldState($app)->text() === 'abnihao');

        $app->dispatchInput(ImeEvent::commit('你好'));
        check(
            'IME · 提交只通知一次且值是最终串',
            $app->seen0 === ['ab你好'] && $this->fieldState($app)->text() === 'ab你好',
            json_encode($app->seen0, JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    public function testImeIgnoredWithoutFocus(): void
    {
        $app = $this->app();

        $app->dispatchInput(ImeEvent::preedit('ni'));
        $app->dispatchInput(ImeEvent::commit('你'));

        check('IME · 没有焦点编辑框时丢弃', $app->seen0 === [] && $this->fieldState($app)->text() === 'ab');
        $this->flushChecks();
    }

    public function testKeyDuringCompositionCommitsThenRoutesKey(): void
    {
        $app = $this->app();
        $this->focusFirst($app);

        $app->dispatchInput(ImeEvent::preedit('ni'));
        $app->dispatchInput(KeyEvent::down(KeyChord::left()));

        check(
            'IME · 组字中按方向键先提交再移动',
            $app->seen0 === ['abni']
                && $this->fieldState($app)->text() === 'abni'
                && $this->fieldState($app)->caretOffset() === 3,
            json_encode($app->seen0, JSON_UNESCAPED_UNICODE) . ' caret=' . $this->fieldState($app)->caretOffset(),
        );
        $this->flushChecks();
    }

    public function testComposingRangeReachesRenderBox(): void
    {
        $app = $this->app();
        $this->focusFirst($app);
        $app->dispatchInput(ImeEvent::preedit('ni'));
        $app->frame(16.0, BoxConstraints::loose(new Size(300.0, 140.0)));

        $field = $app->rootElement()?->findElement(static fn($el): bool => $el->widget() instanceof TextField);
        $box = $field?->findBoxOf(RenderTextField::class);
        self::assertInstanceOf(RenderTextField::class, $box);

        $start = new \ReflectionProperty(RenderTextField::class, 'composingStart');
        $end = new \ReflectionProperty(RenderTextField::class, 'composingEnd');
        check(
            'IME · 组字区间从草稿传到渲染盒（画下划线的输入）',
            $start->getValue($box) === 2 && $end->getValue($box) === 4,
            json_encode([$start->getValue($box), $end->getValue($box)]),
        );
        $this->flushChecks();
    }

    public function testUndoDuringCompositionCancelsInsteadOfHistoryUndo(): void
    {
        $app = $this->app();
        $this->focusFirst($app);
        $app->dispatchInput(KeyEvent::character('X'));   // 先产生一步历史
        $app->seen0 = [];

        $app->dispatchInput(ImeEvent::preedit('ni'));
        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('Z')));

        check(
            'IME · 组字中 Ctrl+Z 只取消组字',
            $app->seen0 === [] && $this->fieldState($app)->text() === 'abX',
            json_encode($app->seen0, JSON_UNESCAPED_UNICODE),
        );

        $app->dispatchInput(KeyEvent::down(KeyChord::ctrl('Z')));
        check('IME · 再按 Ctrl+Z 才撤销真实历史', $app->seen0 === ['ab']);
        $this->flushChecks();
    }

    public function testFocusLeavingCommitsPendingComposition(): void
    {
        $app = $this->app();
        $this->focusFirst($app);
        $app->dispatchInput(ImeEvent::preedit('ni'));

        $app->dispatchInput(KeyEvent::down(KeyChord::tab()));   // 焦点移到第二个字段

        check(
            'IME · 失焦时未提交组字原样提交（不丢输入）',
            $app->seen0 === ['abni'],
            json_encode($app->seen0, JSON_UNESCAPED_UNICODE),
        );
        $this->flushChecks();
    }

    public function testEscapeDuringCompositionCancelsOnlyComposition(): void
    {
        $app = $this->app();
        $this->focusFirst($app);
        $app->dispatchInput(ImeEvent::preedit('ni'));

        $app->dispatchInput(KeyEvent::down(KeyChord::escape()));

        check(
            'IME · Esc 取消组字（不提交、不通知）',
            $app->seen0 === [] && $this->fieldState($app)->text() === 'ab',
            json_encode($app->seen0, JSON_UNESCAPED_UNICODE) . ' text=' . $this->fieldState($app)->text(),
        );
        $this->flushChecks();
    }
}

/** 夹具：两个字段；`seen0` 只记第一个字段的 onChanged 值 */
final class ImeFieldApplication extends Application
{
    /** @var list<string> */
    public array $seen0 = [];

    public string $value0 = 'ab';

    public function rootElement(): ?\Drift\Widget\Element
    {
        return $this->root();
    }

    public function buildRoot(): Widget
    {
        return Column::make()->paddingAll(8.0)->children([
            TextField::make()->value($this->value0)->onChanged(function (string $value): void {
                $this->seen0[] = $value;
                $this->value0 = $value;
            }),
            TextField::make()->value('cd'),
        ]);
    }
}
