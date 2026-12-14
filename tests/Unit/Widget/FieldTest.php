<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderText;
use Drift\Widget\Field;
use Drift\Widget\SizedBox;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * `Field`：标签占位、错误抢占提示行、零额外层。
 *
 * ★ 「零额外层」不是洁癖：`TextField` 每次按键都重建，没标签的字段多套一层
 *   `Column` 就是每个输入框每帧多一次布局节点。判据用**同一实例**表达它。
 * ★ 错误抢占用**上屏文本**判（语义树读的是真画出来的字），不读 `Field` 字段 ——
 *   读字段等于读实现。
 */
final class FieldTest extends SmokeTestCase
{
    private static function boxOf(Widget $widget): RenderBox
    {
        $el = $widget->createElement();
        $el->mount(null, smokeContext());
        $box = $el->effectiveBox();
        $box->layout(new BoxConstraints(0.0, 320.0, 0.0, 240.0));

        return $box;
    }

    /** @return list<string> 渲染树里所有文本（先布局，文本才成形） */
    private static function textsOf(Widget $widget): array
    {
        $out = [];
        self::collect(self::boxOf($widget), $out);

        return $out;
    }

    /** @param list<string> $out */
    private static function collect(RenderBox $box, array &$out): void
    {
        if ($box instanceof RenderText) {
            $out[] = $box->content();
        }

        $box->visitChildren(static function (RenderBox $child) use (&$out): void {
            self::collect($child, $out);
        });
    }

    /** 没标签没提示 ⇒ 原样返回控件，不套 Column */
    public function testBareFieldIsTheControlItself(): void
    {
        $control = SizedBox::make()->size(100.0, 30.0);

        check('Field · 无标签时零额外层', Field::layout($control) === $control);

        $this->flushChecks();
    }

    /** 标签真占高度（不是画在控件上面叠着） */
    public function testLabelOccupiesHeight(): void
    {
        $bare = self::boxOf(Field::make(SizedBox::make()->size(100.0, 30.0)));
        $labeled = self::boxOf(
            Field::make(SizedBox::make()->size(100.0, 30.0))->label('城市'),
        );

        $bareH = $bare->size()->height;
        $labeledH = $labeled->size()->height;

        check('Field · 标签把高度撑开', $labeledH > $bareH + 10.0, 'bare=' . $bareH . ' labeled=' . $labeledH);
        check('Field · 标签上屏', \in_array('城市', self::textsOf(
            Field::make(Text::make('控件'))->label('城市'),
        ), true));

        $this->flushChecks();
    }

    /** 同一块地只放一句话：有错时辅助说明不出现 */
    public function testErrorTakesOverNoteSlot(): void
    {
        $texts = self::textsOf(
            Field::make(Text::make('控件'))->note('8-20 个字符')->error('必填'),
        );

        check('Field · 有错时显示错误文案', \in_array('必填', $texts, true), \implode('|', $texts));
        check('Field · 有错时辅助说明让位', !\in_array('8-20 个字符', $texts, true), \implode('|', $texts));

        $this->flushChecks();
    }

    /** 错误清空 ⇒ 辅助说明回来 */
    public function testNoteReturnsWhenErrorClears(): void
    {
        $texts = self::textsOf(
            Field::make(Text::make('控件'))->note('8-20 个字符')->error(''),
        );

        check('Field · 无错时显示辅助说明', \in_array('8-20 个字符', $texts, true), \implode('|', $texts));

        $this->flushChecks();
    }

    /** 计数上屏（且与提示同行） */
    public function testCounterRenders(): void
    {
        $texts = self::textsOf(
            Field::make(Text::make('控件'))->counter('12/20'),
        );

        check('Field · 计数上屏', \in_array('12/20', $texts, true), \implode('|', $texts));

        $this->flushChecks();
    }

    /** 只有计数没有提示：也要画出来（否则计数丢了） */
    public function testCounterWithoutNote(): void
    {
        $box = self::boxOf(Field::make(SizedBox::make()->size(100.0, 30.0))->counter('3/9'));

        check('Field · 只有计数也占一行', $box->size()->height > 30.0, 'h=' . $box->size()->height);
        check('Field · 只有计数时上屏', \in_array('3/9', self::textsOf(
            Field::make(SizedBox::make()->size(100.0, 30.0))->counter('3/9'),
        ), true));

        $this->flushChecks();
    }

    /** 空串与 null 同义：`label('')` / `counter('')` 都不该占位 */
    public function testEmptyStringsDrawNothing(): void
    {
        $control = SizedBox::make()->size(100.0, 30.0);

        check('Field · label 空串 ⇒ 零额外层', Field::layout($control, '') === $control);

        $box = self::boxOf(Field::make(SizedBox::make()->size(100.0, 30.0))->counter(''));

        check('Field · counter 空串 ⇒ 不占行', $box->size()->height === 30.0, 'h=' . $box->size()->height);

        $this->flushChecks();
    }
}
