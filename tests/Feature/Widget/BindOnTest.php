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
 * `Bind::on` 收**读函数**：Store 只导出返回值时也能一行订阅。
 *
 * ★ 判据的重点不是"值到了手上"，而是**订阅真的生效** —— 读函数里读的 `Cell`
 *   必须被 build 期采集栈记下，否则它只是一次性快照。
 */
final class BindOnPageW extends StatefulWidget
{
    public function __construct(public readonly BindOnProbe $probe)
    {
        parent::__construct();
    }

    public function createState(): State
    {
        return new BindOnPageS();
    }
}

final class BindOnProbe
{
    public Cell $name;
    public int $pageBuilds = 0;
    public int $bindBuilds = 0;
    public int $reads = 0;

    public function __construct()
    {
        $this->name = Cell::of('初始');
    }

    /** 透出原始值（`mixed`）—— 类型由映射的签名守，不在这里强转 */
    public function raw(): mixed
    {
        $this->reads++;

        return $this->name->get();
    }
}

final class BindOnPageS extends State
{
    public function build(BuildContext $ctx): Widget
    {
        $probe = self::probe($this->widget());
        $probe->pageBuilds++;

        return Column::make()->children([
            Text::make('静态'),
            Bind::on($probe->raw(...), $this->caption(...)),
        ]);
    }

    private function caption(string $value): Widget
    {
        self::probe($this->widget())->bindBuilds++;

        return Text::make('v=' . $value);
    }

    private static function probe(Widget $widget): BindOnProbe
    {
        return $widget instanceof BindOnPageW ? $widget->probe : new BindOnProbe();
    }
}

final class BindOnTest extends SmokeTestCase
{
    public function testReadFunctionIsSubscribed(): void
    {
        $probe = new BindOnProbe();
        $root = self::mount(new BindOnPageW($probe));

        check('Bind::on · 读函数在 build 期调用', $probe->reads > 0, 'reads=' . $probe->reads);
        check('Bind::on · 值上屏', self::boundText($root) === 'v=初始', self::boundText($root));

        $probe->pageBuilds = 0;
        $probe->bindBuilds = 0;
        $probe->name->set('改过');
        $root->settle();

        check('Bind::on · 值变只重建这一段', $probe->bindBuilds === 1, 'bind=' . $probe->bindBuilds);
        check('Bind::on · 页面不重建', $probe->pageBuilds === 0, 'page=' . $probe->pageBuilds);
        check('Bind::on · 新值上屏', self::boundText($root) === 'v=改过', self::boundText($root));

        $this->flushChecks();
    }

    /** 读函数读的是 `int`，映射声明 `string` ⇒ 当场 TypeError，不静默兜底 */
    public function testWrongTypeFailsLoudly(): void
    {
        $probe = new BindOnProbe();
        $probe->name = Cell::of(42);

        $failed = false;
        try {
            self::mount(new BindOnPageW($probe));
        } catch (\TypeError) {
            $failed = true;
        }

        check('Bind::on · 类型不符当场 TypeError', $failed);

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
