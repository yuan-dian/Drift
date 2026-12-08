<?php
declare(strict_types=1);

namespace Drift\Testing;

use Drift\App\Frame;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicMetricsProvider;
use Drift\Text\DeterministicShaper;
use Drift\Theme\ThemeData;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\Widget;

/**
 * 控件树的测试驱动器：建树 → pump → 查。
 *
 * `pump()` 走完整 `Frame::run()`，不是只 `settle()`。Bind / LayoutBuilder
 * 的展开挂在帧的约束回路上，只 mount+settle 拿到的是空壳。
 *
 * 不绑定任何断言库：找节点交给 `Finder`，断言交给调用方的测试框架。
 *
 * @api experimental
 */
final class Harness
{
    private Element $root;

    private Frame $frame;

    private BoxConstraints $constraints;

    private RecordingSurface $surface;

    private function __construct(
        Element $root,
        RecordingSurface $surface,
        private readonly BuildContext $context,
        float $width,
        float $height,
    ) {
        $this->root = $root;
        $this->surface = $surface;
        $this->frame = new Frame($surface);
        $this->constraints = BoxConstraints::tight(new Size($width, $height));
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
        $element = $root->createElement();
        $element->mount(null, $ctx);

        $surface = new RecordingSurface();
        $surface->resize((int) $width, (int) $height, 1.0);

        return new self($element, $surface, $ctx, $width, $height);
    }

    /** 推进一帧；返回自身便于链用 */
    public function pump(float $timestampMs = 16.0): self
    {
        $this->frame->run($this->root, $this->constraints, $timestampMs);

        return $this;
    }

    public function root(): Element
    {
        return $this->root;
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
        return $finder->all($this->root);
    }

    public function first(Finder $finder): ?Element
    {
        return $finder->first($this->root);
    }
}
