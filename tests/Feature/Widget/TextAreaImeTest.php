<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Widget;

use Drift\App\Application;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\ImeEvent;
use Drift\Layout\RenderTextArea;
use Drift\Widget\Column;
use Drift\Widget\TextArea;
use Drift\Widget\Widget;

/**
 * 多行输入框的 IME 组字：与单行同一套草稿模型，区别在渲染把组字区间传进 `RenderTextArea`。
 */
final class TextAreaImeTest extends SmokeTestCase
{
    public function testPreeditStagesAndComposingRangeReachesRenderTextArea(): void
    {
        $app = new ImeAreaApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::loose(new Size(320.0, 200.0)));
        $field = $app->rootElement()?->findElement(static fn($el): bool => $el->widget() instanceof TextArea);
        self::assertNotNull($field);
        $app->requestFocus($field);

        $app->dispatchInput(ImeEvent::preedit('ni'));
        check('多行框 · 预编辑串进文本但不通知 onChanged', $app->seen === [] && $app->state()?->text() === 'abni', (string) $app->state()?->text());

        $app->frame(16.0, BoxConstraints::loose(new Size(320.0, 200.0)));
        $box = $app->rootElement()?->findElement(
            static fn($el): bool => $el->widget() instanceof TextArea
        )?->findBoxOf(RenderTextArea::class);
        self::assertInstanceOf(RenderTextArea::class, $box);

        $start = new \ReflectionProperty(RenderTextArea::class, 'composingStart');
        $end = new \ReflectionProperty(RenderTextArea::class, 'composingEnd');
        check(
            '多行框 · 组字区间传到 RenderTextArea（画下划线）',
            $start->getValue($box) === 2 && $end->getValue($box) === 4,
            json_encode([$start->getValue($box), $end->getValue($box)]),
        );

        $app->dispatchInput(ImeEvent::commit('你'));
        check('多行框 · 提交通知一次最终值', $app->seen === ['ab你'] && $app->state()?->text() === 'ab你', json_encode($app->seen, JSON_UNESCAPED_UNICODE));

        $this->flushChecks();
    }
}

final class ImeAreaApplication extends Application
{
    /** @var list<string> */
    public array $seen = [];

    public string $value = 'ab';

    public function rootElement(): ?\Drift\Widget\Element
    {
        return $this->root();
    }

    public function state(): ?\Drift\Widget\TextAreaState
    {
        $element = $this->root()?->findElement(static fn($el): bool => $el->widget() instanceof TextArea);

        return $element?->findStateOf(\Drift\Widget\TextAreaState::class);
    }

    public function buildRoot(): Widget
    {
        return Column::make()->paddingAll(8.0)->children([
            TextArea::make()->value($this->value)->onChanged(function (string $value): void {
                $this->seen[] = $value;
                $this->value = $value;
            }),
        ]);
    }
}
