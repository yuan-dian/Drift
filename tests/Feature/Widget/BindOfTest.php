<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\State\Cell;
use Drift\Text\TextRole;
use Drift\Widget\Bind;
use Drift\Widget\BuildContext;
use Drift\Widget\Column;
use Drift\Widget\State;
use Drift\Widget\StatefulElement;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * `Bind::ofCtx(Readable, $map)`：值的映射版本，`$map` 收 `(值, BuildContext)`。
 *
 * 判据三条：
 *   ① 值真的到了 `$map` 手上（不是"闭包里自己再 get 一次"）；
 *   ② `BuildContext` 是**第二个**参数（只要值时用 `Bind::of` 的 1 参形态）；
 *   ③ 读仍在 build 期发生 ⇒ 依赖由基座采集，值变只重跑这一段。
 *
 * ★ ③ 是这条原语唯一容易写错的地方：在 `of()` 里提前 `get()` 会把读挪到**构造期**，
 *   那时采集栈是空的 ⇒ 依赖登记不上、值变了永远不重建（静默失效）。
 */
final class BindOfPageW extends StatefulWidget
{
    public function __construct(public readonly BindOfProbe $probe)
    {
        parent::__construct();
    }

    public function createState(): State
    {
        return new BindOfPageS();
    }
}

final class BindOfProbe
{
    public Cell $name;
    public int $pageBuilds = 0;
    public int $bindBuilds = 0;

    public function __construct()
    {
        $this->name = Cell::of('初始');
    }
}

final class BindOfPageS extends State
{
    public function build(BuildContext $ctx): Widget
    {
        $page = $this->widget();
        $probe = $page instanceof BindOfPageW ? $page->probe : new BindOfProbe();
        $probe->pageBuilds++;

        return Column::make()->children([
            Text::make('静态标题'),
            Bind::ofCtx($probe->name, function (string $value, BuildContext $ctx) use ($probe): Widget {
                $probe->bindBuilds++;

                // 第二个参数真的是 ctx：字号从主题取，写死的话这条会红
                return Text::make($value)->size($ctx->textSize(TextRole::Title));
            }),
        ]);
    }
}

final class BindOfTest extends SmokeTestCase
{
    public function testValueAndContextReachTheMapper(): void
    {
        $probe = new BindOfProbe();
        $root = self::mount(new BindOfPageW($probe));

        check('Bind::of · 值到了 $map 手上', self::boundText($root) === '初始', self::boundText($root));
        check(
            'Bind::of · 第二个参数是 BuildContext（字号来自主题 Title=18）',
            self::boundSize($root) === 18.0,
            (string) self::boundSize($root),
        );

        $this->flushChecks();
    }

    public function testReadHappensDuringBuildSoDependenciesAreCollected(): void
    {
        $probe = new BindOfProbe();
        $root = self::mount(new BindOfPageW($probe));
        $probe->pageBuilds = 0;
        $probe->bindBuilds = 0;

        $probe->name->set('改过');
        $root->settle();

        check('Bind::of · 值变 ⇒ 这一段重跑一次', $probe->bindBuilds === 1, 'bind=' . $probe->bindBuilds);
        check('Bind::of · 页面不重建（读点在 Bind 里）', $probe->pageBuilds === 0, 'page=' . $probe->pageBuilds);
        check('Bind::of · 新值真的上屏', self::boundText($root) === '改过', self::boundText($root));

        $root->settle();
        check('Bind::of · 没有新变化 ⇒ 不重复重建（收敛）', $probe->bindBuilds === 1, 'bind=' . $probe->bindBuilds);

        $this->flushChecks();
    }

    public function testUnmountReleasesBuilder(): void
    {
        $probe = new BindOfProbe();
        $root = self::mount(new BindOfPageW($probe));
        $bind = findElement($root, static fn($e): bool => $e->widget() instanceof Bind)?->widget();

        check('Bind · 卸载前持有 builder', $bind instanceof Bind && $bind->wantsContext());

        $root->unmount();

        // 不释放的话，绑 $this 的闭包会把页面对象图拖到 shutdown（探针判据 ⑤ 非 0 退出）
        check('Bind · 卸载后释放 builder', $bind instanceof Bind && !$bind->wantsContext());

        $this->flushChecks();
    }

    public function testSameWidgetCanMountTwice(): void
    {
        $name = Cell::of('A');
        $bind = Bind::of($name, static fn (string $value): Widget => Text::make($value));
        $one = self::mount($bind);
        $two = self::mount($bind);

        check('Bind · 同一模板挂两处都上屏', self::boundText($one) === 'A' && self::boundText($two) === 'A');

        $one->unmount();
        $name->set('B');
        $two->settle();

        check('Bind · 卸一处不影响另一处', self::boundText($two) === 'B', self::boundText($two));

        $this->flushChecks();
    }

    private static function mount(StatefulWidget $widget): StatefulElement
    {
        $element = $widget->createElement();
        $element->mount(null, smokeContext());
        $element->settle();

        return $element;
    }

    /** 取 `Bind` 那一段渲染出的文本（页面里还有一个静态标题，按内容区分） */
    private static function boundText(StatefulElement $root): string
    {
        $element = findElement(
            $root,
            static fn($e): bool => $e->widget() instanceof Text && $e->widget()->content() !== '静态标题',
        );
        $widget = $element?->widget();

        return $widget instanceof Text ? $widget->content() : '<无>';
    }

    private static function boundSize(StatefulElement $root): float
    {
        $element = findElement(
            $root,
            static fn($e): bool => $e->widget() instanceof Text && $e->widget()->content() !== '静态标题',
        );
        $box = $element?->renderObject();

        return $box instanceof \Drift\Layout\RenderText ? $box->styleSize() : -1.0;
    }
}
