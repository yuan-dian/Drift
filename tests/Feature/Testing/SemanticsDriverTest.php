<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Testing;

use Drift\Input\KeyChord;
use Drift\Input\SemanticsRole;
use Drift\Testing\Harness;
use Drift\Widget\Button;
use Drift\Widget\Checkbox;
use Drift\Widget\Column;
use Drift\Widget\TextField;
use PHPUnit\Framework\TestCase;

/**
 * `Drift\Testing` 的语义驱动判据：按角色 + 可访问名点击 / 激活 / 聚焦 / 输入 / 推进，
 * 用 `Expectation` 断言状态。不引用 `Drift\Dev\*` 夹具。
 */
final class SemanticsDriverTest extends TestCase
{
    public function testClickByRoleAndNameActivatesButton(): void
    {
        $count = 0;
        $h = Harness::make(Column::make()->children([
            Button::make('Add')->onPressed(static function () use (&$count): void {
                $count++;
            }),
        ]));

        self::assertTrue($h->expect(SemanticsRole::Button, 'Add')->exists());
        self::assertTrue($h->expect(SemanticsRole::Button, 'Add')->name('Add'));
        self::assertTrue($h->click(SemanticsRole::Button, 'Add'));
        self::assertSame(1, $count);
        self::assertFalse($h->click(SemanticsRole::Button, 'Missing'));
    }

    public function testActivateUsesInvokePath(): void
    {
        $count = 0;
        $h = Harness::make(Column::make()->children([
            Button::make('Add')->onPressed(static function () use (&$count): void {
                $count++;
            }),
        ]));

        self::assertTrue($h->activate(SemanticsRole::Button, 'Add'));
        self::assertSame(1, $count);
    }

    public function testDisabledButtonReportsDisabledAndIgnoresClick(): void
    {
        $count = 0;
        $h = Harness::make(Column::make()->children([
            Button::make('Save')
                ->disabled(true)
                ->onPressed(static function () use (&$count): void {
                    $count++;
                }),
        ]));

        self::assertTrue($h->expect(SemanticsRole::Button, 'Save')->disabled());
        self::assertFalse($h->expect(SemanticsRole::Button, 'Save')->enabled());
        $h->click(SemanticsRole::Button, 'Save');
        self::assertSame(0, $count);
    }

    public function testTabMovesFocusAndFocusBySemanticsWorks(): void
    {
        $h = Harness::make(Column::make()->children([
            Button::make('First')->onPressed(static function (): void {
            }),
            Button::make('Second')->onPressed(static function (): void {
            }),
        ]));

        $h->press(KeyChord::tab());
        self::assertTrue($h->expect(SemanticsRole::Button, 'First')->focused());
        self::assertFalse($h->expect(SemanticsRole::Button, 'Second')->focused());

        $h->press(KeyChord::tab());
        self::assertTrue($h->expect(SemanticsRole::Button, 'Second')->focused());

        self::assertTrue($h->focus(SemanticsRole::Button, 'First'));
        self::assertTrue($h->expect(SemanticsRole::Button, 'First')->focused());
        self::assertFalse($h->expect(SemanticsRole::Button, 'Second')->focused());
    }

    public function testTypeTextReachesFocusedField(): void
    {
        $seen = '';
        $h = Harness::make(Column::make()->children([
            TextField::make()
                ->label('Name')
                ->value('')
                ->onChanged(static function (string $text) use (&$seen): void {
                    $seen = $text;
                }),
        ]));

        self::assertTrue($h->expect(SemanticsRole::TextField, 'Name')->exists());
        self::assertTrue($h->focus(SemanticsRole::TextField, 'Name'));
        $h->typeText('a');
        self::assertSame('a', $seen);
    }

    public function testClickReachesCheckboxCallback(): void
    {
        $last = null;
        $h = Harness::make(Column::make()->children([
            Checkbox::make('Agree')
                ->checked(false)
                ->onChanged(static function (bool $on) use (&$last): void {
                    $last = $on;
                }),
        ]));

        self::assertTrue($h->expect(SemanticsRole::Checkbox, 'Agree')->checked(false));
        self::assertTrue($h->expect(SemanticsRole::Checkbox, 'Agree')->text('unchecked'));
        self::assertTrue($h->click(SemanticsRole::Checkbox, 'Agree'));
        self::assertTrue($last);
    }

    public function testPointerDownAndAdvanceFireLongPress(): void
    {
        $log = [];
        $h = Harness::make(Column::make()->children([
            Button::make('Hold')->onLongPress(static function (float $x, float $y) use (&$log): void {
                $log[] = 'longPress';
            }),
        ]));

        $node = $h->node(SemanticsRole::Button, 'Hold');
        self::assertNotNull($node);
        $x = $node->x + $node->w / 2.0;
        $y = $node->y + $node->h / 2.0;

        $h->pointerDown($x, $y);
        $h->advance(499.0);
        self::assertSame([], $log);
        $h->advance(1.0);
        self::assertSame(['longPress'], $log);
        $h->pointerUp($x, $y);
        self::assertSame(['longPress'], $log);
    }

    public function testDoubleClickUsesMultiClickPath(): void
    {
        $log = [];
        $h = Harness::make(Column::make()->children([
            Button::make('Tap')
                ->onPressed(static function () use (&$log): void {
                    $log[] = 'press';
                })
                ->onDoubleTap(static function (float $x, float $y) use (&$log): void {
                    $log[] = 'double';
                }),
        ]));

        self::assertTrue($h->doubleClick(SemanticsRole::Button, 'Tap'));
        self::assertSame(['double'], $log);
        self::assertFalse($h->doubleClick(SemanticsRole::Button, 'Missing'));
    }

    public function testStatusAssertionsRequireExactlyOneMatch(): void
    {
        $h = Harness::make(Column::make()->children([
            Button::make('Dup')->onPressed(static function (): void {
            }),
            Button::make('Dup')->onPressed(static function (): void {
            }),
        ]));

        self::assertTrue($h->expect(SemanticsRole::Button, 'Dup')->count(2));
        self::assertFalse($h->expect(SemanticsRole::Button, 'Dup')->enabled());
        self::assertNull($h->expect(SemanticsRole::Button, 'Dup')->node());
        self::assertTrue($h->expect(SemanticsRole::Button, 'None')->absent());
    }
}
