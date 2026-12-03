<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Widget\BuildContext;
use Drift\Widget\Column;
use Drift\Widget\Offstage;
use Drift\Widget\State;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * "有效在树里"是节点的生命周期状态，不是从父的 children 里现查出来的关系。
 * 后者在 mount 期间必然查不到自己，于是子 StatefulWidget 的 onActivate 静默不跑。
 */
final class ActiveTreeTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ProbeState::$all = [];
    }

    public function testChildActivatesOnMount(): void
    {
        $root = Column::make()->children([Probe::make()]);
        $root->createElement()->mount(null, smokeContext());

        check(
            '子 StatefulWidget 挂载即可见 ⇒ onActivate 跑一次',
            \count(ProbeState::$all) === 1 && ProbeState::$all[0]->activations === 1,
            'activations=' . (\count(ProbeState::$all) > 0 ? ProbeState::$all[0]->activations : 'none'),
        );

        $this->flushChecks();
    }

    public function testOffstageParkedSubtreeLeavesAndReentersVisibleTree(): void
    {
        $probe = Probe::make();
        $parked = Column::make()->children([$probe]);
        $root = Column::make()->children([Offstage::make($parked, false)]);
        $element = $root->createElement();
        $element->mount(null, smokeContext());
        $element->settle();

        $state = ProbeState::$all[0];
        $child = $state->element();
        check('隐藏页的后代不激活', $state->activations === 0, 'act=' . $state->activations);
        check('隐藏页的后代不在有效树里', $child !== null && !$child->isActive());

        $element->update(Column::make()->children([Offstage::make($parked, true)]));
        $element->settle();

        check('转可见只激活一次', $state->activations === 1, 'act=' . $state->activations);
        check('转可见进有效树', $child !== null && $child->isActive());

        $this->flushChecks();
    }

    public function testDeepNewSubtreeActivates(): void
    {
        $root = Column::make()->children([Column::make()->children([Probe::make()])]);
        $root->createElement()->mount(null, smokeContext());

        check(
            '深层新挂子树里的 State 也激活一次',
            \count(ProbeState::$all) === 1 && ProbeState::$all[0]->activations === 1,
            'activations=' . (\count(ProbeState::$all) > 0 ? ProbeState::$all[0]->activations : 'none'),
        );

        $this->flushChecks();
    }
}

/** @internal */
final class Probe extends StatefulWidget
{
    public static function make(): self
    {
        return new self();
    }

    public function createState(): State
    {
        return new ProbeState();
    }
}

/** @internal */
final class ProbeState extends State
{
    /** @var list<ProbeState> */
    public static array $all = [];
    public int $activations = 0;
    private ?Text $text = null;

    public function initState(): void
    {
        self::$all[] = $this;
    }

    public function onActivate(): void
    {
        ++$this->activations;
    }

    public function build(BuildContext $context): Widget
    {
        return $this->text ??= Text::make('probe');
    }
}
