<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Input\KeyChord;
use Drift\Input\KeyEvent;

/**
 * 插入符几何只认**编辑格**，不认"表内第一个输入框"。
 *
 * ★ 判据落在可见后果上：IME 候选窗用的是 `caretRect()`，取错盒 ⇒ 候选窗贴到
 *   另一列上（不报错、不写日志、整图 diff 也只有候选窗那一块）。
 */
final class EditorCaretTargetTest extends SmokeTestCase
{
    public function testCaretRectBelongsToEditingCellNotFirstTextField(): void
    {
        $app = new EditorCaretPage();
        $app->attach(new SurfaceProbe(), Fixtures::tight());
        $app->focus()?->focusNext();
        $app->frame(16.0, Fixtures::tight());

        $focus = $app->focus();
        $focus?->dispatchKey(KeyEvent::down(KeyChord::right()));
        $focus?->dispatchKey(KeyEvent::down(KeyChord::enter()));
        // Home 把插入符推到文本首 → 插入符 x 恒等于"列左缘 + 内边距"，与字形宽度无关
        $focus?->dispatchKey(KeyEvent::down(KeyChord::home()));
        $app->frame(17.0, Fixtures::tight());

        $state = Fixtures::stateOf($app->root());
        check(
            'Table · 编辑：插入符落在编辑格（姓名列 left 100 + 内边距 8），不是第一列的输入框',
            $state?->isEditing() === true
                && $state->editingCell() === ['row' => 0, 'col' => 1],
            'editing=' . ($state?->isEditing() === true ? 'y' : 'n')
                . ' cell=' . \json_encode($state?->editingCell()),
        );

        $caret = $state?->caretRect();
        check(
            'Table · 编辑：`caretRect()` 取的是编辑盒（x≈108），不是别的列里的输入框',
            $caret !== null && \abs($caret->left - 108.0) < 0.01,
            'x=' . ($caret === null ? 'null' : \sprintf('%.2f', $caret->left)),
        );

        $this->flushChecks();
    }
}
