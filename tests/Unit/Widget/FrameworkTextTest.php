<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Async\AsyncValue;
use Drift\Core\Literal;
use Drift\Text\ArrayMessages;
use Drift\Text\Messages;
use Drift\Widget\AppBar;
use Drift\Widget\AsyncView;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\ComboBox;
use Drift\Widget\Element;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\ErrorPlaceholder;
use Drift\Text\LocalTime;
use Drift\Widget\Select;
use Drift\Widget\Text;
use Drift\Widget\Picker\TimeView;
use Drift\Widget\Widget;
use PHPUnit\Framework\TestCase;

/**
 * 框架自带文案走语境值：装了消息表就换，没装回退中文。
 *
 * 判据：① 默认（空快照）逐字不变 —— 这是"接 i18n 不动基线"的保证；
 * ② 给了键就换；③ 应用显式给的参数压过消息表（`->placeholder()`）。
 */
final class FrameworkTextTest extends TestCase
{
    public function testAppBarWindowButtonsFallBackToChinese(): void
    {
        self::assertSame(['最小化', '最大化', '关闭'], $this->appBarLabels(smokeContext()));
    }

    public function testAppBarWindowButtonsFollowMessages(): void
    {
        self::assertSame(['Minimize', 'Maximize', 'Close'], $this->appBarLabels($this->english([
            'appBar.minimize' => 'Minimize',
            'appBar.maximize' => 'Maximize',
            'appBar.close' => 'Close',
        ])));
    }

    public function testComboBoxPlaceholder(): void
    {
        self::assertSame('请选择', ComboBox::make([])->placeholderText(smokeContext()));

        $en = $this->english(['comboBox.placeholder' => 'Select one']);
        self::assertSame('Select one', ComboBox::make([])->placeholderText($en));

        // 应用显式给了就压过消息表 —— 否则"我能改"是假的
        self::assertSame('Pick', ComboBox::make([])->placeholder('Pick')->placeholderText($en));
    }

    public function testSelectPlaceholder(): void
    {
        self::assertSame('请选择', Select::make([])->placeholderText(smokeContext()));
        self::assertSame(
            'Choose',
            Select::make([])->placeholderText($this->english(['select.placeholder' => 'Choose'])),
        );
    }

    public function testErrorPlaceholderTreatsMessageAsArgument(): void
    {
        self::assertSame('此内容出错：boom', $this->firstText($this->mount(ErrorPlaceholder::make('boom'), smokeContext())));

        // 前缀走 `:message` 而不是拼接 ⇒ 译文的语序可以反过来
        self::assertSame('Failed: boom', $this->firstText($this->mount(
            ErrorPlaceholder::make('boom'),
            $this->english(['error.placeholder' => 'Failed: :message']),
        )));
    }

    public function testErrorPlaceholderShowsSourceAndLabel(): void
    {
        $widget = ErrorPlaceholder::make('boom', 'Foo.php:12', 'users');

        self::assertSame('Foo.php:12', $widget->source());
        self::assertSame('users', $widget->label());
        self::assertSame(
            ['此内容出错：boom', '位置：Foo.php:12 · 上下文：users'],
            $this->texts($this->mount($widget, smokeContext())),
        );
        self::assertSame(
            ['Failed: boom', 'Location: Foo.php:12 · Context: users'],
            $this->texts($this->mount($widget, $this->english([
                'error.placeholder' => 'Failed: :message',
                'error.placeholder.source' => 'Location: :source',
                'error.placeholder.label' => 'Context: :label',
            ]))),
        );
    }

    public function testAsyncViewDefaultArmsFollowMessages(): void
    {
        $view = AsyncView::of(
            new Literal(AsyncValue::loading()),
            static fn (AsyncValue $v): Widget => Text::make('ignored'),
        );

        self::assertSame(
            'Loading…',
            $this->firstText($this->mount($view, $this->english(['async.loading' => 'Loading…']))),
        );
    }

    public function testTimeViewHeadersFollowMessages(): void
    {
        $view = TimeView::make(LocalTime::make(9, 5));

        self::assertSame(['时', '分'], $this->texts($this->mount($view, smokeContext())));

        $en = $this->english(['time.hour' => 'Hr', 'time.minute' => 'Min']);
        self::assertSame(['Hr', 'Min'], $this->texts($this->mount($view, $en)));
    }

    /** @param array<string, string> $table */
    private function english(array $table): BuildContext
    {
        return smokeContext()->withEnv(
            EnvironmentValues::empty()->withKey(Messages::class, new ArrayMessages($table)),
        );
    }

    /** @return list<string> */
    private function appBarLabels(BuildContext $ctx): array
    {
        $labels = [];
        foreach (AppBar::make()->title('条')->windowButtons()->buildChildren($ctx) as $child) {
            if ($child instanceof Button) {
                $labels[] = $child->label();
            }
        }

        return $labels;
    }

    private function mount(Widget $widget, BuildContext $ctx): Element
    {
        $root = $widget->createElement();
        $root->mount(null, $ctx);

        return $root;
    }

    private function firstText(Element $root): string
    {
        $texts = $this->texts($root);
        self::assertNotSame([], $texts, '树里应有 Text');

        return $texts[0];
    }

    /** @return list<string> */
    private function texts(Element $element): array
    {
        $out = [];

        $widget = $element->widget();
        if ($widget instanceof Text) {
            $out[] = $widget->content();
        }

        $element->visitChildren(function (Element $child) use (&$out): void {
            foreach ($this->texts($child) as $text) {
                $out[] = $text;
            }
        });

        return $out;
    }
}
