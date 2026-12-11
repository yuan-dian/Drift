<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\State\Cell;
use Drift\Widget\Bind;
use Drift\Widget\BuildContext;
use Drift\Widget\Column;
use Drift\Widget\State;
use Drift\Widget\StatefulElement;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * `Bind::of` 只收值：映射拿到 1 个形参，类型由方法签名强制。
 */
final class BindOfValuePageW extends StatefulWidget
{
    public function __construct(public readonly BindOfValueProbe $probe)
    {
        parent::__construct();
    }

    public function createState(): State
    {
        return new BindOfValuePageS();
    }
}

final class BindOfValueProbe
{
    public Cell $name;
    public int $pageBuilds = 0;
    public int $bindBuilds = 0;

    public function __construct()
    {
        $this->name = Cell::of('初始');
    }
}

final class BindOfValuePageS extends State
{
    public function build(BuildContext $ctx): Widget
    {
        $probe = self::probe($this->widget());
        $probe->pageBuilds++;

        return Column::make()->children([
            Text::make('静态'),
            Bind::of($probe->name, $this->label(...)),
        ]);
    }

    private function label(string $value): Widget
    {
        self::probe($this->widget())->bindBuilds++;

        return Text::make('v=' . $value);
    }

    private static function probe(Widget $widget): BindOfValueProbe
    {
        return $widget instanceof BindOfValuePageW ? $widget->probe : new BindOfValueProbe();
    }
}

final class BindOfValueTest extends SmokeTestCase
{
    public function testValueOnlyMapperAndRebuildScope(): void
    {
        $probe = new BindOfValueProbe();
        $root = self::mount(new BindOfValuePageW($probe));

        check('Bind::of · 1 参映射拿到值', self::boundText($root) === 'v=初始', self::boundText($root));

        $probe->pageBuilds = 0;
        $probe->bindBuilds = 0;
        $probe->name->set('改过');
        $root->settle();

        check('Bind::of · 值变只重建这一段', $probe->bindBuilds === 1, 'bind=' . $probe->bindBuilds);
        check('Bind::of · 页面不重建', $probe->pageBuilds === 0, 'page=' . $probe->pageBuilds);
        check('Bind::of · 新值上屏', self::boundText($root) === 'v=改过', self::boundText($root));

        $this->flushChecks();
    }

    public function testWrongTypeFailsLoudly(): void
    {
        $probe = new BindOfValueProbe();
        $probe->name = Cell::of(123);

        $failed = false;
        try {
            self::mount(new BindOfValuePageW($probe));
        } catch (\TypeError) {
            $failed = true;
        }

        check('Bind::of · 类型不符当场 TypeError', $failed);

        $this->flushChecks();
    }

    private static function mount(StatefulWidget $widget): StatefulElement
    {
        $element = $widget->createElement();
        $element->mount(null, smokeContext());
        $element->settle();

        return $element;
    }

    private static function boundText(StatefulElement $root): string
    {
        $element = findElement(
            $root,
            static fn($e): bool => $e->widget() instanceof Text && $e->widget()->content() !== '静态',
        );
        $widget = $element?->widget();

        return $widget instanceof Text ? $widget->content() : '<无>';
    }
}
