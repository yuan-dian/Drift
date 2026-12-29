<?php
declare(strict_types=1);

namespace Drift\Testing;

use Drift\App\Application;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Input\PointerEvent;
use Drift\Input\ScrollEvent;
use Drift\Input\SemanticsNode;
use Drift\Input\SemanticsRole;
use Drift\Input\SemanticsTree;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Theme\ThemeData;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\Semantics\SemanticsBuilder;
use Drift\Widget\Widget;

/**
 * 控件树的测试驱动器：挂载 → 驱动 → 查语义 → 断言。
 *
 * 内部跑真实 `Application`：输入、焦点、浮层、手势、定时器与语义树走与真窗
 * 同一条路径，不复制装配。`make()` 即挂载并跑首帧（`Application::attach()` 语义），
 * 之后用 `pump()` / `advance()` 推进。
 *
 * 不绑定断言库：`Expectation` 的断言方法返回 bool，交给调用方的测试框架。
 *
 * @api experimental
 */
final class Harness
{
    private float $now = 0.0;

    private function __construct(
        private readonly Application $app,
        private readonly RecordingSurface $surface,
        private readonly BuildContext $context,
        private readonly BoxConstraints $constraints,
    ) {
    }

    public static function make(
        Widget $root,
        float $width = 320.0,
        float $height = 240.0,
        ?ThemeData $theme = null,
    ): self {
        $ctx = new BuildContext(
            $width,
            $height,
            $theme ?? ThemeData::light(),
            new DeterministicMetricsProvider(
                DeterministicFontManager::standard()->collection(),
                new DeterministicShaper(),
            ),
        );

        $surface = new RecordingSurface();
        $surface->resize((int) $width, (int) $height, 1.0);

        $constraints = BoxConstraints::tight(new Size($width, $height));
        $app = new HarnessApplication($root);
        $app->attach($surface, $constraints, $ctx, 0.0);

        return new self($app, $surface, $ctx, $constraints);
    }

    /** 推进一帧；缺省时间戳 = 当前时钟 + 16ms */
    public function pump(?float $timestampMs = null): self
    {
        $this->now = $timestampMs ?? $this->now + 16.0;
        $this->app->frame($this->now, $this->constraints);

        return $this;
    }

    /** 推进测试时钟并跑一帧（定时器 / 长按 / 双击窗口 / 动画按注入时间走） */
    public function advance(float $ms): self
    {
        $this->now += $ms;
        $this->app->frame($this->now, $this->constraints);

        return $this;
    }

    /** 当前测试时钟（毫秒，注入给下一次输入） */
    public function now(): float
    {
        return $this->now;
    }

    public function root(): Element
    {
        $root = $this->app->root();
        if ($root === null) {
            throw new \LogicException('Harness 尚未挂载根树');
        }

        return $root;
    }

    public function context(): BuildContext
    {
        return $this->context;
    }

    public function surface(): RecordingSurface
    {
        return $this->surface;
    }

    /** @return list<Element> */
    public function find(Finder $finder): array
    {
        return $finder->all($this->root());
    }

    public function first(Finder $finder): ?Element
    {
        return $finder->first($this->root());
    }

    /** 现建一棵语义树（与 UIA 推送同一口径，不挂 sink、不进每帧） */
    public function semantics(): SemanticsTree
    {
        return $this->app->semanticsTree();
    }

    /** 按角色（+ 可访问名）取第一个语义节点；没有返回 null */
    public function node(SemanticsRole $role, ?string $name = null): ?SemanticsNode
    {
        $nodes = $this->nodes($role, $name);

        return $nodes === [] ? null : $nodes[0];
    }

    /** @return list<SemanticsNode> */
    public function nodes(SemanticsRole $role, ?string $name = null): array
    {
        $out = [];
        foreach ($this->semantics()->nodes as $node) {
            if ($node->role !== $role->value) {
                continue;
            }
            if ($name !== null && $node->name !== $name) {
                continue;
            }
            $out[] = $node;
        }

        return $out;
    }

    /** 按角色 + 可访问名生成断言视图（方法返回 bool，交给调用方断言库） */
    public function expect(SemanticsRole $role, ?string $name = null): Expectation
    {
        return new Expectation($this->nodes($role, $name));
    }

    /**
     * 未命名交互控件审计（委托 `Application::a11yAudit()`）。
     *
     * @return list<array{id:int, role:string, name:string}>
     */
    public function a11yAudit(): array
    {
        return $this->app->a11yAudit();
    }

    /**
     * 点击语义节点中心（move → down → up，与鼠标同形），随后跑一帧。
     *
     * ★ 不推进时钟：连续 `click()` 同刻会被 `TapTracker` 链成多击（声明了 `onDoubleTap`
     *   的控件走双击）；两次独立单击先 `advance(> 连击窗口)`，双击用 `doubleClick()`。
     */
    public function click(SemanticsRole $role, ?string $name = null): bool
    {
        $center = $this->center($role, $name);
        if ($center === null) {
            return false;
        }
        [$x, $y] = $center;
        $this->app->dispatchInput(PointerEvent::move($x, $y), $this->now);
        $this->app->dispatchInput(PointerEvent::down($x, $y), $this->now);
        $this->app->dispatchInput(PointerEvent::up($x, $y), $this->now);
        $this->app->frame($this->now, $this->constraints);

        return true;
    }

    /** 双击语义节点中心（同刻两次 down/up ⇒ `TapTracker` 标 `clickCount=2`），随后跑一帧 */
    public function doubleClick(SemanticsRole $role, ?string $name = null): bool
    {
        $center = $this->center($role, $name);
        if ($center === null) {
            return false;
        }
        [$x, $y] = $center;
        $this->app->dispatchInput(PointerEvent::move($x, $y), $this->now);
        for ($i = 0; $i < 2; $i++) {
            $this->app->dispatchInput(PointerEvent::down($x, $y), $this->now);
            $this->app->dispatchInput(PointerEvent::up($x, $y), $this->now);
        }
        $this->app->frame($this->now, $this->constraints);

        return true;
    }

    /** @return ?array{0: float, 1: float} 语义节点中心；不存在或无面积返回 null */
    private function center(SemanticsRole $role, ?string $name): ?array
    {
        $node = $this->node($role, $name);
        if ($node === null || $node->w <= 0 || $node->h <= 0) {
            return null;
        }

        return [$node->x + $node->w / 2.0, $node->y + $node->h / 2.0];
    }

    /** 走读屏动作路径（`Invoke`）激活节点，随后跑一帧 */
    public function activate(SemanticsRole $role, ?string $name = null): bool
    {
        $node = $this->node($role, $name);
        if ($node === null) {
            return false;
        }

        $ok = $this->app->invokeSemanticsNode($node->id);
        $this->app->frame($this->now, $this->constraints);

        return $ok;
    }

    /** 把焦点放到语义节点对应的控件上，随后跑一帧 */
    public function focus(SemanticsRole $role, ?string $name = null): bool
    {
        $node = $this->node($role, $name);
        if ($node === null) {
            return false;
        }

        $element = SemanticsBuilder::elementById($this->app->treeRoots(), $node->id);
        if ($element === null) {
            return false;
        }

        $this->app->requestFocus($element);
        $this->app->frame($this->now, $this->constraints);

        return true;
    }

    /** 按下一个键（走完整键路由：Esc / 焦点链 / 加速键 / 激活），随后跑一帧 */
    public function press(KeyChord $chord): self
    {
        $this->app->dispatchInput(KeyEvent::down($chord), $this->now);
        $this->app->frame($this->now, $this->constraints);

        return $this;
    }

    /** 向当前焦点控件输入文本（逐字符 `KeyEvent::character`），随后跑一帧 */
    public function typeText(string $text): self
    {
        foreach (\mb_str_split($text, 1, 'UTF-8') as $char) {
            $this->app->dispatchInput(KeyEvent::character($char), $this->now);
        }
        $this->app->frame($this->now, $this->constraints);

        return $this;
    }

    /** 在 (x, y) 发一次滚轮，随后跑一帧 */
    public function scroll(float $x, float $y, float $delta, ?Axis $axis = null): self
    {
        $this->app->dispatchInput(ScrollEvent::make($x, $y, $delta, $axis), $this->now);
        $this->app->frame($this->now, $this->constraints);

        return $this;
    }

    /** 低层指针按下（不自动跑帧：便于一帧内连发 down → move → up） */
    public function pointerDown(float $x, float $y, int $button = 0): self
    {
        $this->app->dispatchInput(PointerEvent::down($x, $y, $button), $this->now);

        return $this;
    }

    /** 低层指针移动（不自动跑帧） */
    public function pointerMove(float $x, float $y): self
    {
        $this->app->dispatchInput(PointerEvent::move($x, $y), $this->now);

        return $this;
    }

    /** 低层指针抬起，随后跑一帧 */
    public function pointerUp(float $x, float $y, int $button = 0): self
    {
        $this->app->dispatchInput(PointerEvent::up($x, $y, $button), $this->now);
        $this->app->frame($this->now, $this->constraints);

        return $this;
    }
}
