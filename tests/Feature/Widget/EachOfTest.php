<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\State\Cell;
use Drift\Widget\BuildContext;
use Drift\Widget\Column;
use Drift\Widget\Each;
use Drift\Widget\State;
use Drift\Widget\StatefulElement;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * `Each::of` / `Each::on`：源变只重建列表这一段，key 仍是必填。
 */
final class EachOfPageW extends StatefulWidget
{
    public function __construct(public readonly EachOfProbe $probe)
    {
        parent::__construct();
    }

    public function createState(): State
    {
        return new EachOfPageS();
    }
}

final class EachOfProbe
{
    /** @var Cell<list<array{id: int, name: string}>> */
    public Cell $rows;
    public int $pageBuilds = 0;

    public function __construct()
    {
        $this->rows = Cell::of([['id' => 1, 'name' => 'A']]);
    }
}

final class EachOfPageS extends State
{
    public function build(BuildContext $ctx): Widget
    {
        $probe = self::probe($this->widget());
        $probe->pageBuilds++;

        return Column::make()->children([
            Text::make('静态'),
            Each::of($probe->rows, $this->key(...), $this->row(...)),
        ]);
    }

    /** @param array{id: int, name: string} $row */
    private function key(array $row): int
    {
        return $row['id'];
    }

    /** @param array{id: int, name: string} $row */
    private function row(array $row): Widget
    {
        return Text::make($row['name']);
    }

    private static function probe(Widget $widget): EachOfProbe
    {
        return $widget instanceof EachOfPageW ? $widget->probe : new EachOfProbe();
    }
}

final class EachOfTest extends SmokeTestCase
{
    public function testSourceChangeRebuildsOnlyTheList(): void
    {
        $probe = new EachOfProbe();
        $root = self::mount(new EachOfPageW($probe));

        check('Each::of · 初始行上屏', self::firstRow($root) === 'A', self::firstRow($root));

        $probe->pageBuilds = 0;
        $probe->rows->set([['id' => 1, 'name' => 'B']]);
        $root->settle();

        check('Each::of · 源变只重建列表', $probe->pageBuilds === 0, 'page=' . $probe->pageBuilds);
        check('Each::of · 新行上屏', self::firstRow($root) === 'B', self::firstRow($root));

        $this->flushChecks();
    }

    public function testReadMethodBuildsList(): void
    {
        $rows = Cell::of([['id' => 1, 'name' => 'A']]);
        $root = self::mount(Each::on(
            static fn (): array => $rows->get(),
            static fn (array $row): int => $row['id'],
            static fn (array $row): Widget => Text::make($row['name']),
        ));

        check('Each::on · 初始行上屏', self::firstRow($root) === 'A', self::firstRow($root));

        $rows->set([['id' => 1, 'name' => 'B']]);
        $root->settle();

        check('Each::on · 读方法返回值变后新行上屏', self::firstRow($root) === 'B', self::firstRow($root));

        $this->flushChecks();
    }

    private static function mount(StatefulWidget $widget): StatefulElement
    {
        $element = $widget->createElement();
        $element->mount(null, smokeContext());
        $element->settle();

        return $element;
    }

    private static function firstRow(StatefulElement $root): string
    {
        $element = findElement(
            $root,
            static fn($e): bool => $e->widget() instanceof Text && $e->widget()->content() !== '静态',
        );
        $widget = $element?->widget();

        return $widget instanceof Text ? $widget->content() : '<无>';
    }
}
