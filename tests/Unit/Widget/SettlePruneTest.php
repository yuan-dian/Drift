<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Widget\BuildContext;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\State;
use Drift\Widget\StatefulElement;
use Drift\Widget\StatefulWidget;
use Drift\Widget\StatelessElement;
use Drift\Widget\StatelessWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 帧末重建只走脏路径：干净兄弟的子树不进 `settlePass()`。
 *
 * 旧实现每遍无条件走全树（162 节点约 1µs/节点），一个叶子 `setState` 也要
 * 访问所有兄弟。判据是**访问计数**，不是耗时：干净树建好后只脏一个叶子，
 * 一趟 settle 的访问数应等于"根到叶子的链长"，与兄弟数无关。
 */
final class SettlePruneTest extends SmokeTestCase
{
    /** 每棵 Counting 包装节点被 settlePass 访问一次就 +1 */
    public static int $visits = 0;

    protected function setUp(): void
    {
        parent::setUp();
        self::$visits = 0;
    }

    public function testSettleVisitsOnlyDirtyPath(): void
    {
        Leaf::$states = [];
        $leaves = [];
        for ($i = 0; $i < 50; $i++) {
            $leaves[] = Counting::make(Leaf::make($i));
        }

        $root = Counting::make(Column::make()->children($leaves));
        $element = $root->createElement();
        $element->mount(null, smokeContext());

        $element->settle();          // 首帧：全部挂载 ⇒ 全树访问一次


        self::$visits = 0;           // 只数"干净树 + 一个叶子脏"这一趟


        $leafState = Leaf::$states[7];
        $leafState->bump();


        $element->settle();


        check(
            'settle · 只脏一个叶子 ⇒ 访问数 = 根到叶的链长（2 个 Counting 包装），不随 50 个兄弟增长',
            self::$visits === 2,
            '实际访问 ' . self::$visits . ' 个节点'
        );

        $this->flushChecks();
    }
}

/** @internal 计数用：每被 settlePass 访问一次就 +1 */
final class CountingElement extends StatelessElement
{
    public function settlePass(): void
    {
        if ($this->subtreeDirty()) {
            ++SettlePruneTest::$visits;
        }
        parent::settlePass();
    }
}

/** @internal */
final class Counting extends StatelessWidget
{
    public function __construct(private readonly Widget $kid)
    {
        parent::__construct();
    }

    public static function make(Widget $kid): self
    {
        return new self($kid);
    }

    public function build(BuildContext $context): Widget
    {
        return $this->kid;
    }

    public function createElement(): Element
    {
        return new CountingElement($this);
    }
}

/** @internal 可被外部标脏的叶子 */
final class Leaf extends StatefulWidget
{
    /** @var list<LeafState> */
    public static array $states = [];

    public function __construct(private readonly int $index)
    {
        parent::__construct();
    }

    public static function make(int $index): self
    {
        return new self($index);
    }

    public function createState(): State
    {
        return new LeafState();
    }
}

/** @internal */
final class LeafState extends State
{
    /** 复用同一实例：判决只看遍历，不掺 update() 的额外置位 */
    private ?Text $text = null;

    public function initState(): void
    {
        Leaf::$states[] = $this;
    }

    public function bump(): void
    {
        $this->markDirty();
    }

    public function build(BuildContext $context): Widget
    {
        return $this->text ??= Text::make('leaf');
    }
}
