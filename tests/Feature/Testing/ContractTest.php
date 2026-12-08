<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Testing;

use Drift\Geometry\BoxConstraints;
use Drift\Input\SemanticsRole;
use Drift\State\Cell;
use Drift\Testing\Finder;
use Drift\Testing\Harness;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\LayoutBuilder;
use Drift\Widget\LiveText;
use Drift\Widget\Text;
use Drift\Widget\Widget;
use PHPUnit\Framework\TestCase;

/**
 * `Drift\Testing` 模块自身的判据。
 *
 * 只用框架自己的中性控件与文案 —— 不引用任何应用场景的文案或树形，
 * 应用侧的验证归各自的工程（如 `music/tests`）。
 *
 * 也不 import 任何 `Drift\Dev\*` 夹具：用 PHPUnit 原生断言，不碰
 * `SmokeTestCase` 的 `check()`（那是框架内部搬冒烟段的转接器）。
 */
final class ContractTest extends TestCase
{
    public function testPumpSuppliesConstraintsThatLayoutBuilderNeeds(): void
    {
        $root = LayoutBuilder::make(static function (BuildContext $ctx, BoxConstraints $c): Widget {
            return Text::make('Built')->key('node');
        });

        $harness = Harness::make($root);
        // builder 要帧给出的真实约束；mount 后它还没跑，树里没有这段文本。
        self::assertCount(0, $harness->find(Finder::text('Built')));

        $harness->pump();
        self::assertCount(1, $harness->find(Finder::text('Built')));
        self::assertNotNull($harness->first(Finder::key('node')));
    }

    public function testTextFindsButtonLabelThatHasNoTextChild(): void
    {
        $root = Column::make()->children([
            Button::make('Submit'),
            Text::make('Caption'),
        ]);

        $harness = Harness::make($root)->pump();

        self::assertCount(1, $harness->find(Finder::text('Submit')));
        self::assertCount(1, $harness->find(Finder::text('Caption')));
        self::assertCount(1, $harness->find(Finder::type(Button::class)));
    }

    public function testTextFindsLiveTextThatHasNoTextChild(): void
    {
        // LiveText 走叶子路径（没有 build、树里没有 Text 子节点），文字只在渲染盒里；
        // 它恰好是"实时读数"最常见的形态，按可见语义查必须找得到。
        $harness = Harness::make(Column::make()->children([
            LiveText::of(Cell::of('42')),
            Text::make('Plain'),
        ]))->pump();

        self::assertCount(1, $harness->find(Finder::text('42')), '叶子产盒的文本也要按可见语义查到');
        self::assertCount(1, $harness->find(Finder::text('Plain')));
    }

    public function testSemanticsFinderUsesDeclaredName(): void
    {
        $root = Column::make()->children([
            Button::make('Sign in')->semantics(SemanticsRole::Button, name: 'Sign-in button'),
        ]);

        $harness = Harness::make($root)->pump();

        self::assertCount(1, $harness->find(Finder::semantics('Sign-in button')));
        self::assertCount(0, $harness->find(Finder::semantics('Sign in')));
    }

    public function testSurfaceRecordsCommandsWithoutRasterizing(): void
    {
        $harness = Harness::make(Text::make('Hello'))->pump();

        self::assertGreaterThan(0, $harness->surface()->list()->count());
    }
}
