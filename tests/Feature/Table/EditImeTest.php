<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Input\ImeEvent;
use Drift\Input\KeyChord;
use Drift\Layout\RenderTextField;

/**
 * 表格内联编辑的 IME 组字：草稿里组字、提交后按普通输入落格。
 *
 * 表格不走 `EditableTextState`（`TableState` 自己实现 `EditableText`），
 * 所以 `applyIme` / 失焦提交 / 组字中按键收口要单独钉。
 */
final class EditImeTest extends SmokeTestCase
{
    private function enterEditingCell(): EditSession
    {
        $session = EditSession::open();
        $session->chord(KeyChord::right());
        $session->chord(KeyChord::enter());
        self::assertTrue($session->isEditing());

        return $session;
    }

    public function testPreeditStagesInCellDraftAndCommitLandsOnEnter(): void
    {
        $session = $this->enterEditingCell();
        $session->app->dispatchInput(ImeEvent::preedit('ni'));
        $session->tick();

        $widget = $session->editWidget();
        check(
            'Table · IME：预编辑串进草稿但未提交（编辑格文本 = "甲ni"）',
            $widget !== null && $widget->text() === '甲ni',
            $widget === null ? 'null' : $widget->text(),
        );
        check('Table · IME：预编辑不触发提交', $session->app->editLog === [], json_encode($session->app->editLog, JSON_UNESCAPED_UNICODE));

        $box = $session->editBox();
        check(
            'Table · IME：组字区间传到编辑盒（画下划线）',
            $box instanceof RenderTextField
                && self::privateValue($box, 'composingStart') === 3
                && self::privateValue($box, 'composingEnd') === 5,
            $box === null ? 'null' : json_encode([
                self::privateValue($box, 'composingStart'),
                self::privateValue($box, 'composingEnd'),
            ]),
        );

        $session->app->dispatchInput(ImeEvent::commit('你'));
        $session->tick();
        check(
            'Table · IME：提交把组字替换成最终串（"甲你"）',
            $session->editWidget()?->text() === '甲你',
            (string) $session->editWidget()?->text(),
        );
        check(
            'Table · IME：提交后插入符跟到文本末尾（组字区间起点不算）',
            $session->editWidget()?->caretOffset() === \strlen('甲你')
                && self::privateValue($session->editBox(), 'caretOffset') === \strlen('甲你'),
            'draft=' . $session->editWidget()?->caretOffset()
                . ' render=' . self::privateValue($session->editBox(), 'caretOffset'),
        );

        $session->chord(KeyChord::enter());
        check(
            'Table · IME：Enter 提交会话写回应用',
            $session->app->editLog === [[1, 'name', '甲你']] && !$session->isEditing(),
            json_encode($session->app->editLog, JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    public function testCaretTracksThroughRealisticPinyinSequence(): void
    {
        $session = $this->enterEditingCell();
        $session->type('1111');
        check('Table · IME：普通输入后插入符在末尾', $session->editWidget()?->caretOffset() === \strlen('甲1111'));

        $session->app->dispatchInput(ImeEvent::preedit('he', 2));
        $session->tick();
        $session->app->dispatchInput(ImeEvent::preedit('hehe', 4));
        $session->tick();
        $session->app->dispatchInput(ImeEvent::preedit('呵呵', 6));
        $session->tick();
        check(
            'Table · IME：多次预编辑更新后插入符在组字串末尾',
            $session->editWidget()?->text() === '甲1111呵呵'
                && $session->editWidget()?->caretOffset() === \strlen('甲1111呵呵'),
            'text=' . $session->editWidget()?->text() . ' caret=' . $session->editWidget()?->caretOffset(),
        );

        $session->app->dispatchInput(ImeEvent::commit('呵呵'));
        $session->tick();
        $box = $session->editBox();
        self::assertInstanceOf(RenderTextField::class, $box);
        check(
            'Table · IME：上屏后插入符仍跟到末尾（不多不少）',
            $session->editWidget()?->text() === '甲1111呵呵'
                && $session->editWidget()?->caretOffset() === \strlen('甲1111呵呵')
                && self::privateValue($box, 'caretOffset') === \strlen('甲1111呵呵'),
            'text=' . $session->editWidget()?->text() . ' caret=' . $session->editWidget()?->caretOffset()
                . ' render=' . self::privateValue($box, 'caretOffset'),
        );
        check(
            'Table · IME：竖线画在末尾（命中往返 == 草稿插入符）',
            $box->offsetAt($box->caretRect()->left - $box->inputChrome()->insets->left) === \strlen('甲1111呵呵'),
            'caretX=' . $box->caretRect()->left . ' hit=' . $box->offsetAt($box->caretRect()->left - $box->inputChrome()->insets->left),
        );

        $this->flushChecks();
    }

    public function testEnterDuringCompositionCommitsPreeditBeforeCommittingEdit(): void
    {
        $session = $this->enterEditingCell();
        $session->app->dispatchInput(ImeEvent::preedit('ni'));
        $session->tick();
        $session->chord(KeyChord::enter());

        check(
            'Table · IME：组字中按 Enter 先提交预编辑串再提交会话（不丢字）',
            $session->app->editLog === [[1, 'name', '甲ni']] && !$session->isEditing(),
            json_encode($session->app->editLog, JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    public function testEscapeCancelsCompositionBeforeLeavingEdit(): void
    {
        $session = $this->enterEditingCell();
        $session->app->dispatchInput(ImeEvent::preedit('ni'));
        $session->tick();
        $session->chord(KeyChord::escape());

        check(
            'Table · IME：Esc 先取消组字，仍留在编辑态',
            $session->isEditing()
                && $session->editWidget()?->text() === '甲'
                && $session->app->editLog === [],
            json_encode($session->app->editLog, JSON_UNESCAPED_UNICODE)
                . ' editing=' . ($session->isEditing() ? '1' : '0')
                . ' text=' . (string) $session->editWidget()?->text(),
        );

        $session->chord(KeyChord::escape());
        check(
            'Table · IME：组字已取消时再按 Esc 才退出编辑',
            !$session->isEditing() && $session->app->editLog === [],
        );
        $this->flushChecks();
    }

    private static function privateValue(object $object, string $property): mixed
    {
        $prop = new \ReflectionProperty($object, $property);

        return $prop->getValue($object);
    }
}
