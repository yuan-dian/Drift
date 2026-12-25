<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Layout;

use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Layout\RenderObject;
use Drift\Rendering\Color;
use Drift\Widget\Button;
use Drift\Widget\Slider;

/**
 * 视觉写点失效审计：公开 setter 改字段后必须让重绘/重排被登记。
 *
 * 手工协议最容易漏的是"新写点忘了标脏"；这里用源码扫描守表，豁免项必须写理由。
 */
final class VisualWritePointTest extends SmokeTestCase
{
    /** 方法体里出现任一即视为已登记失效 */
    private const INVALIDATES = [
        'markPaintChanged', 'markNeedsLayout', 'bumpPaintEpoch', 'noteFullDamage',
        'invalidateEnclosingLayer', 'setInteraction', 'applyCompose', 'applyTransform',
        'setOffset', 'applyScrollOffsets', 'setMods(',
    ];

    /** 不直接标脏的公开写点：只允许配置/挂载期用途，理由必填 */
    private const EXEMPT = [
        'RenderBox::setFlexIntent' => '布局意图，由 setMods() 几何维标脏',
        'RenderBox::setStackIntent' => '布局意图，由 setMods() 几何维标脏',
        'RenderBox::setRepaintBoundary' => '层缓存开关，由 setMods() 视觉维标脏',
        'RenderObject::setCursor' => '只改光标形状，不影响像素',
        'RenderDock::setSlot' => '挂载期挂子，随后必走布局',
        'RenderProxyBox::setChild' => '挂载期挂子，随后必走布局',
        'RenderProxyBox::clearChild' => '挂载期换子，随后必走布局',
        'RenderTable::setHeader' => '挂载期挂子，随后必走布局',
        'RenderTable::setBody' => '挂载期挂子，随后必走布局',
        'RenderFlex::clearChildren' => '挂载期换子（MultiChildElement.adopt）',
        'RenderStack::clearChildren' => '挂载期换子（MultiChildElement.adopt）',
        'RenderWrap::clearChildren' => '挂载期换子（MultiChildElement.adopt）',
        'RenderSplitView::clearChildren' => '挂载期换子（MultiChildElement.adopt）',
        'RenderSegmentedControl::clearChildren' => '挂载期换子（MultiChildElement.adopt）',
    ];

    public function testInteractionChangeMarksPaintOnlyWhenChanged(): void
    {
        $element = Slider::make()->range(0.0, 100.0)->value(50.0)
            ->onChanged(static function (float $v): void {})
            ->createElement();
        $element->mount(null, smokeContext());
        $box = $element->renderObject();
        if (!$box instanceof RenderObject) {
            self::fail('Slider 没造出 RenderSlider');
        }

        $pipeline = $element->pipelineOf();
        $pipeline->clearPendingPaint();
        $epoch = $pipeline->paintEpoch();

        $box->setInteraction(Color::fromRgb(1, 2, 3), Color::fromRgb(4, 5, 6));
        check(
            'setInteraction · 改色 ⇒ 标重绘',
            $pipeline->pendingPaint() && $pipeline->paintEpoch() > $epoch,
            'pendingPaint=' . \var_export($pipeline->pendingPaint(), true),
        );

        $pipeline->clearPendingPaint();
        $box->setInteraction(Color::fromRgb(1, 2, 3), Color::fromRgb(4, 5, 6));
        check(
            'setInteraction · 同值 ⇒ 不重复标脏',
            !$pipeline->pendingPaint() && $pipeline->paintEpoch() === $epoch + 1,
            'pendingPaint=' . \var_export($pipeline->pendingPaint(), true),
        );

        $this->flushChecks();
    }

    public function testConstructorInteractionDoesNotTouchDetachedPipeline(): void
    {
        $detached = Pipeline::detached();
        $epoch = $detached->paintEpoch();
        $requests = $detached->frameRequestCount();

        Button::make('x')->createRenderObject(smokeContext());
        Slider::make()->range(0.0, 100.0)->value(1.0)
            ->onChanged(static function (float $v): void {})
            ->createRenderObject(smokeContext());

        check(
            '构造期 setInteraction · 不污染游离管线（还没绑管线不标脏）',
            $detached->paintEpoch() === $epoch && $detached->frameRequestCount() === $requests,
            \sprintf('epoch %d→%d requests %d→%d', $epoch, $detached->paintEpoch(), $requests, $detached->frameRequestCount()),
        );

        $this->flushChecks();
    }

    public function testEveryPublicVisualSetterInvalidatesOrIsRegistered(): void
    {
        $root = \dirname(__DIR__, 3);
        $files = \array_merge(
            (array) \glob($root . '/src/Layout/Render*.php'),
            (array) \glob($root . '/src/Layout/Traits/*.php'),
        );

        $seen = [];
        $missing = [];
        foreach ($files as $file) {
            $short = \basename($file, '.php');
            $class = \str_contains($file, '/Traits/')
                ? 'Drift\\Layout\\Traits\\' . $short
                : 'Drift\\Layout\\' . $short;
            if (!\class_exists($class) && !\trait_exists($class)) {
                continue;
            }
            $ref = new \ReflectionClass($class);
            foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                if (\preg_match('/^(set[A-Z]|clear[A-Z]|reconfigure$)/', $method->getName()) !== 1) {
                    continue;
                }
                $key = $short . '::' . $method->getName();
                $seen[$key] = true;

                if (\array_key_exists($key, self::EXEMPT)) {
                    continue;
                }
                $lines = (array) \file((string) $method->getFileName());
                $body = \implode('', \array_slice(
                    $lines,
                    $method->getStartLine() - 1,
                    $method->getEndLine() - $method->getStartLine() + 1,
                ));
                $body = (string) \preg_replace('/\/\*.*?\*\/|\/\/[^\n]*/s', '', $body);
                $hit = false;
                foreach (self::INVALIDATES as $token) {
                    if (\str_contains($body, $token)) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    $missing[] = $key;
                }
            }
        }

        check(
            '写点审计 · 扫到公开写点（防止 glob 失效导致恒绿）',
            \count($seen) >= 20,
            'count=' . \count($seen),
        );
        check(
            '写点审计 · 每个公开写点都登记了失效或豁免理由',
            $missing === [],
            \implode(', ', $missing),
        );

        $stale = [];
        foreach (\array_keys(self::EXEMPT) as $key) {
            if (!isset($seen[$key])) {
                $stale[] = $key;
            }
        }
        check(
            '写点审计 · 豁免表没有过期项',
            $stale === [],
            \implode(', ', $stale),
        );

        $this->flushChecks();
    }
}
