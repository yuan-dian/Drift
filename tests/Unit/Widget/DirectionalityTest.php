<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Geometry\AlignmentDirectional;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\EdgeInsetsDirectional;
use Drift\Geometry\Size;
use Drift\Geometry\TextDirection;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderFlex;
use Drift\Layout\RenderProxy;
use Drift\Layout\RenderText;
use Drift\Layout\RenderWrap;
use Drift\Widget\Column;
use Drift\Widget\Directionality;
use Drift\Widget\Element;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\IconName;
use Drift\Widget\Padding;
use Drift\Widget\Row;
use Drift\Widget\SizedBox;
use Drift\Widget\Spacer;
use Drift\Widget\Stack;
use Drift\Widget\Text;
use Drift\Widget\Wrap;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;
use Drift\Layout\RenderTextField;
use Drift\Widget\StatefulElement;
use Drift\Widget\TextField;
use Drift\Widget\TextFieldState;
use PHPUnit\Framework\TestCase;

final class DirectionalityTest extends TestCase
{
    private function context(TextDirection $direction): \Drift\Widget\BuildContext
    {
        return smokeContext()->withEnv(EnvironmentValues::of(new Directionality($direction)));
    }

    /** @return Element */
    private function mount(\Drift\Widget\Widget $widget, TextDirection $direction): Element
    {
        $root = Directionality::scope($direction, $widget)->createElement();
        $root->mount(null, smokeContext());

        return $root;
    }

    private function findBox(Element $root, string $class): RenderBox
    {
        $element = $root->findElement(static fn (Element $e): bool => $e->renderObject() instanceof $class);
        self::assertNotNull($element, '找不到 ' . $class);

        $box = $element->renderObject();
        self::assertNotNull($box);

        return $box;
    }

    public function testContextDirectionDefaultsToLtrAndFollowsScope(): void
    {
        self::assertSame(TextDirection::Ltr, smokeContext()->textDirection());
        self::assertSame(TextDirection::Rtl, $this->context(TextDirection::Rtl)->textDirection());
        self::assertSame(TextDirection::Rtl, Directionality::rtl()->direction);
        self::assertSame(TextDirection::Ltr, Directionality::ltr()->direction);
    }

    public function testTextUsesContextDirectionUnlessExplicit(): void
    {
        $rtl = $this->context(TextDirection::Rtl);

        $box = Text::make('abc')->createRenderObject($rtl);
        self::assertInstanceOf(RenderText::class, $box);
        self::assertSame(TextDirection::Rtl, $box->style()->direction);

        $explicit = Text::make('abc')->direction(TextDirection::Ltr)->createRenderObject($rtl);
        self::assertInstanceOf(RenderText::class, $explicit);
        self::assertSame(TextDirection::Ltr, $explicit->style()->direction);
    }

    public function testDirectionalPaddingAndAlignResolveAtSyncBox(): void
    {
        $padding = Padding::make(Spacer::make())
            ->padding(EdgeInsetsDirectional::only(start: 10.0, top: 1.0, end: 20.0, bottom: 2.0))
            ->alignContent(AlignmentDirectional::topStart());

        $rtlRoot = $this->mount($padding, TextDirection::Rtl);
        $rtlBox = $this->findBox($rtlRoot, RenderProxy::class);
        $rtlMods = $rtlBox->mods();
        self::assertNotNull($rtlMods);
        $insets = $rtlMods->insets();
        self::assertSame([20.0, 1.0, 10.0, 2.0], [$insets->left, $insets->top, $insets->right, $insets->bottom]);
        self::assertSame(1.0, $rtlMods->alignment()?->x);
        self::assertSame(-1.0, $rtlMods->alignment()?->y);

        $ltrRoot = $this->mount($padding, TextDirection::Ltr);
        $ltrBox = $this->findBox($ltrRoot, RenderProxy::class);
        $ltrMods = $ltrBox->mods();
        self::assertNotNull($ltrMods);
        $ltrInsets = $ltrMods->insets();
        self::assertSame([10.0, 1.0, 20.0, 2.0], [$ltrInsets->left, $ltrInsets->top, $ltrInsets->right, $ltrInsets->bottom]);
        self::assertSame(-1.0, $ltrMods->alignment()?->x);
    }

    public function testRowRtlMirrorsMainAxis(): void
    {
        $row = Row::make()->children([
            SizedBox::make()->width(20.0)->height(10.0),
            SizedBox::make()->width(30.0)->height(10.0),
        ]);

        $rtlRoot = $this->mount($row, TextDirection::Rtl);
        $rtlBox = $this->findBox($rtlRoot, RenderFlex::class);
        $rtlBox->layout(BoxConstraints::tight(new Size(100.0, 40.0)));
        $rtlChildren = childBoxes($rtlBox);
        self::assertCount(2, $rtlChildren);
        self::assertSame(80.0, $rtlChildren[0]->offsetX());
        self::assertSame(50.0, $rtlChildren[1]->offsetX());

        $end = Row::make()->main(\Drift\Geometry\MainAlign::End)->children([
            SizedBox::make()->width(20.0)->height(10.0),
            SizedBox::make()->width(30.0)->height(10.0),
        ]);
        $endRoot = $this->mount($end, TextDirection::Rtl);
        $endBox = $this->findBox($endRoot, RenderFlex::class);
        $endBox->layout(BoxConstraints::tight(new Size(100.0, 40.0)));
        $endChildren = childBoxes($endBox);
        self::assertSame(30.0, $endChildren[0]->offsetX());
        self::assertSame(0.0, $endChildren[1]->offsetX());
    }

    public function testColumnRtlMirrorsCrossAxis(): void
    {
        $column = Column::make()->children([
            SizedBox::make()->width(20.0)->height(10.0),
        ]);

        $rtlRoot = $this->mount($column, TextDirection::Rtl);
        $rtlBox = $this->findBox($rtlRoot, RenderFlex::class);
        $rtlBox->layout(BoxConstraints::tight(new Size(100.0, 40.0)));
        self::assertSame(80.0, childBoxes($rtlBox)[0]->offsetX());

        $ltrRoot = $this->mount($column, TextDirection::Ltr);
        $ltrBox = $this->findBox($ltrRoot, RenderFlex::class);
        $ltrBox->layout(BoxConstraints::tight(new Size(100.0, 40.0)));
        self::assertSame(0.0, childBoxes($ltrBox)[0]->offsetX());
    }

    public function testWrapRtlMirrorsHorizontalRuns(): void
    {
        $wrap = Wrap::make([
            SizedBox::make()->width(20.0)->height(10.0),
            SizedBox::make()->width(30.0)->height(10.0),
        ], 5.0);

        $rtlRoot = $this->mount($wrap, TextDirection::Rtl);
        $rtlBox = $this->findBox($rtlRoot, RenderWrap::class);
        $rtlBox->layout(BoxConstraints::tight(new Size(100.0, 40.0)));
        $children = childBoxes($rtlBox);
        self::assertSame(80.0, $children[0]->offsetX());
        self::assertSame(45.0, $children[1]->offsetX());
    }

    public function testWrapRtlMirrorsVerticalRunsAndCrossAlignment(): void
    {
        $wrap = Wrap::make([
            SizedBox::make()->width(10.0)->height(10.0),
            SizedBox::make()->width(20.0)->height(10.0),
            SizedBox::make()->width(20.0)->height(30.0),
        ], 5.0)->runSpacing(5.0)->direction(Axis::Vertical);

        $rtlRoot = $this->mount($wrap, TextDirection::Rtl);
        $rtlBox = $this->findBox($rtlRoot, RenderWrap::class);
        $rtlBox->layout(BoxConstraints::tight(new Size(100.0, 40.0)));
        $children = childBoxes($rtlBox);
        self::assertSame(90.0, $children[0]->offsetX(), '第一列在最右，窄子项右缘对齐');
        self::assertSame(80.0, $children[1]->offsetX());
        self::assertSame(55.0, $children[2]->offsetX(), '第二列在第一列左侧（含 runSpacing）');
        self::assertSame(0.0, $children[0]->offsetY());
        self::assertSame(15.0, $children[1]->offsetY(), '同列内主轴仍自上而下');
    }

    public function testWrapReusesBoxWhenConfigurationUnchanged(): void
    {
        $ctx = $this->context(TextDirection::Ltr);
        $wrap = Wrap::make([SizedBox::make()->width(20.0)], 4.0);
        $root = $wrap->createElement();
        $root->mount(null, $ctx);
        $box = $root->renderObject();
        self::assertNotNull($box);

        self::assertTrue($wrap->updateRenderObject($box, $ctx), '配置全同 ⇒ 复用盒');
        self::assertFalse(
            Wrap::make([SizedBox::make()->width(20.0)], 8.0)->updateRenderObject($box, $ctx),
            '间距变了 ⇒ 换盒',
        );
        self::assertFalse(
            $wrap->updateRenderObject($box, $this->context(TextDirection::Rtl)),
            '方向变了 ⇒ 换盒',
        );
    }

    public function testStackAlignmentSupportsDirectional(): void
    {
        $stack = Stack::make()->alignment(AlignmentDirectional::topStart())->children([
            SizedBox::make()->width(20.0)->height(10.0),
        ]);

        $rtlRoot = $this->mount($stack, TextDirection::Rtl);
        $rtlBox = $this->findBox($rtlRoot, \Drift\Layout\RenderStack::class);
        $rtlBox->layout(BoxConstraints::tight(new Size(100.0, 40.0)));
        $child = childBoxes($rtlBox)[0];
        self::assertSame(80.0, $child->offsetX());
        self::assertSame(0.0, $child->offsetY());
    }

    public function testIconMirrorsArrowsInRtl(): void
    {
        self::assertSame(IconName::ArrowRight, IconName::ArrowLeft->mirrored(TextDirection::Rtl));
        self::assertSame(IconName::ArrowLeft, IconName::ArrowRight->mirrored(TextDirection::Rtl));
        self::assertSame(IconName::ArrowLeft, IconName::ArrowLeft->mirrored(TextDirection::Ltr));
        self::assertSame(IconName::Search, IconName::Search->mirrored(TextDirection::Rtl));
    }

    public function testTextFieldUsesContextDirectionAndSwapsArrows(): void
    {
        $root = $this->mount(TextField::make()->value('אבג'), TextDirection::Rtl);
        $stateElement = $root->findElement(static fn (Element $e): bool => $e instanceof StatefulElement && $e->state() instanceof TextFieldState);
        self::assertNotNull($stateElement);
        self::assertInstanceOf(StatefulElement::class, $stateElement);
        $state = $stateElement->state();
        self::assertInstanceOf(TextFieldState::class, $state);

        $state->moveCaret(0);
        $state->handleKey(KeyEvent::down(KeyChord::left()));
        self::assertSame(2, $state->caretOffset(), 'RTL 下左键向逻辑前进方向移动');
        $state->handleKey(KeyEvent::down(KeyChord::right()));
        self::assertSame(0, $state->caretOffset(), 'RTL 下右键向逻辑后退方向移动');

        $box = $this->findBox($root, RenderTextField::class);
        self::assertSame(TextDirection::Rtl, $box->style()->direction);
        $box->layout(BoxConstraints::loose(new Size(300.0, 40.0)));
        // RTL 单行：最左端对应逻辑末尾
        self::assertSame(strlen('אבג'), $box->offsetAt($box->inputChrome()->insets->left));
    }
}
