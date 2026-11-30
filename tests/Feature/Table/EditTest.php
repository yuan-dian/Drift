<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Input\KeyChord;
use Drift\Input\PointerEvent;
use Drift\Layout\RenderBox;

/**
 * 编辑会话的生命周期：进 / 提交 / 丢弃 / 失效。
 *
 * ★ 全部走真实路由（`FocusManager::dispatchKey()` → `TableState::handleFocusKey()`），
 *   不直接调 `beginEdit()`：那样验不出"焦点不在表上时不该进编辑"，也验不出
 *   "不可编辑的列必须把 Enter 放行"。
 * ★ 提交报的是 **row key** 不是行下标 —— 所以必须有一条"编辑中行序变了"的用例，
 *   否则"按下标写回"这个 bug 在静态数据上永远不显形。
 *
 * | 动作 | `editLog` | 编辑态 |
 * |---|---|---|
 * | 不可编辑列 Enter | 空 | 不进（键放行）|
 * | 可编辑列 Enter | 空 | 进 |
 * | 打字 + Enter | `[key, 'name', 新值]` | 退出，光标下移 |
 * | 打字 + Esc | 空 | 退出（草稿丢弃）|
 * | 不改直接 Enter | 空（同值不是改动）| 退出 |
 * | 打字 + 失焦 / 滚动 | 有 | 退出 |
 * | 编辑中行序变了 + Enter | 报**原 row key** | 退出 |
 * | 编辑中的行被删 | 空 | 会话自动结束 |
 * | 点编辑格内（单击 / 拖选）| 空 | 仍在编辑，插入符 / 文字选区跟着指针 |
 * | 点同一行另一格 / 表头 | 有 | 退出（表头先提交再排序）|
 */
final class EditTest extends SmokeTestCase
{
    /** ② 不可编辑的列：Enter 必须**放行**（吞掉就抢走了应用的自定义语义） */
    public function testEnterOnNonEditableColumnPassesThrough(): void
    {
        $s = EditSession::open();

        // 光标初始在 (0,0) = id 列（不可编辑）
        $ate = $s->chord(KeyChord::enter());

        check(
            'Table · 编辑：不可编辑列上 Enter ⇒ **不吃键**、不进编辑',
            $ate === false && !$s->isEditing(),
            'ate=' . ($ate ? 'y' : 'n') . ' editing=' . ($s->isEditing() ? 'y' : 'n'),
        );

        $this->flushChecks();
    }

    /** ③ 可编辑列：Enter 进编辑；编辑盒与静态文字的**左缘完全一致**（文字不跳） */
    public function testEnterEntersEditAndEditorAlignsWithText(): void
    {
        $s = EditSession::open();

        $s->chord(KeyChord::right());
        $ate = $s->chord(KeyChord::enter());
        $x = $s->editBoxX();

        check(
            'Table · 编辑：可编辑列上 Enter ⇒ 进编辑（光标格 (0,1)）',
            $ate && $s->isEditing() && $s->editingCell() === ['row' => 0, 'col' => 1],
            'ate=' . ($ate ? 'y' : 'n') . ' cell=' . \json_encode($s->editingCell()),
        );
        check(
            'Table · 编辑：编辑格画的是 `RenderTextField`，左缘 = 列起点 100 + 列内边距 8'
                . '（零内边距 ⇒ 进入编辑时文字一个像素都不动）',
            $x !== null && \abs($x - 108.0) < 0.01,
            'x=' . ($x === null ? 'null' : \sprintf('%.2f', $x)),
        );

        // ★★ 插入符**必须有宽度**：`caretRect()` 的宽就是 `caretWidth`，传 0 的后果是
        //   "进入编辑后看不见插入符" —— 不报错、不写日志，整图 diff 都是 0（2026-10-27
        //   真机取证才发现首版传了 `0.0`）。判据落在**可见性**上，不落在参数上。
        $caret = $s->caret();
        check(
            'Table · 编辑：插入符有宽度（> 0）—— 宽度为 0 等于"看不见插入符"，且不报错',
            $caret !== null && $caret->width > 0.0,
            'w=' . ($caret === null ? 'null' : \sprintf('%.2f', $caret->width)),
        );

        $this->flushChecks();
    }

    /** ④⑤ 键入 ⇒ 草稿变；Enter ⇒ 提交并退出、光标下移、格子画新值 */
    public function testTypingThenEnterCommits(): void
    {
        $s = EditSession::open();

        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());
        $s->type('X');

        $widget = $s->editWidget();
        check(
            'Table · 编辑：键入写进草稿（编辑盒文本 = "甲X"，插入符在末尾）',
            $widget !== null && $widget->text() === '甲X'
                && $widget->caretOffset() === \strlen('甲X'),
            $widget === null ? 'null' : $widget->text() . ' @' . $widget->caretOffset(),
        );

        $s->chord(KeyChord::enter());

        check(
            'Table · 编辑：Enter ⇒ 提交 [行 key 1, 列 name, "甲X"]，退出编辑，光标下移',
            $s->app->editLog === [[1, 'name', '甲X']]
                && !$s->isEditing()
                && $s->focusedCell() === ['row' => 1, 'col' => 1],
            'log=' . \json_encode($s->app->editLog) . ' cell=' . \json_encode($s->focusedCell()),
        );
        check(
            'Table · 编辑：提交后格子画的是**新值**（甲X），编辑盒已消失',
            $s->hasText('甲X') && $s->editBox() === null,
            'text=' . ($s->hasText('甲X') ? 'y' : 'n')
                . ' box=' . ($s->editBox() === null ? 'null' : '有'),
        );

        $this->flushChecks();
    }

    /** ⑥ Esc ⇒ 丢弃草稿、不回调、格子回旧值 */
    public function testEscapeDiscardsDraft(): void
    {
        $s = EditSession::open();

        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());
        $s->type('Z');
        $s->chord(KeyChord::escape());

        check(
            'Table · 编辑：Esc ⇒ 退出编辑、**不回调**、格子回到旧值（甲）',
            $s->app->editLog === [] && !$s->isEditing() && $s->hasText('甲'),
            'log=' . \json_encode($s->app->editLog)
                . ' editing=' . ($s->isEditing() ? 'y' : 'n'),
        );

        $this->flushChecks();
    }

    /** ⑦ 没改就提交 ⇒ 不回调（G2：宁可少报，同值不是"改动"） */
    public function testUnchangedCommitDoesNotNotify(): void
    {
        $s = EditSession::open();

        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());
        $s->chord(KeyChord::enter());

        check(
            'Table · 编辑：没改就 Enter ⇒ 不回调（同值不是"改动"）',
            $s->app->editLog === [] && !$s->isEditing(),
            'log=' . \json_encode($s->app->editLog),
        );

        $this->flushChecks();
    }

    /** ⑧ 失焦 ⇒ 提交（`FocusManager` 的落点就是 `didChangeFocus(false)`） */
    public function testBlurCommits(): void
    {
        $s = EditSession::open();

        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());
        $s->type('W');

        $s->state?->didChangeFocus(false);
        $s->tick();

        check(
            'Table · 编辑：失焦 ⇒ 提交（焦点走人等于"点到别处"，草稿不能悬着）',
            $s->app->editLog === [[1, 'name', '甲W']] && !$s->isEditing(),
            'log=' . \json_encode($s->app->editLog),
        );

        $this->flushChecks();
    }

    /** ⑨ 用户滚动 ⇒ 提交（否则编辑中的行可能滚出窗口，用户对着看不见的格子打字） */
    public function testScrollCommits(): void
    {
        $s = EditSession::open();

        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());
        $s->type('V');

        $s->state?->scrollBy(40.0);
        $s->tick();

        check(
            'Table · 编辑：用户滚动 ⇒ 提交',
            $s->app->editLog === [[1, 'name', '甲V']] && !$s->isEditing(),
            'log=' . \json_encode($s->app->editLog),
        );

        $this->flushChecks();
    }

    /** ⑩ 编辑期间**行序变了** ⇒ 提交仍落在原来那条数据上（会话认 key 不认下标） */
    public function testCommitSurvivesRowReorder(): void
    {
        $s = EditSession::open();

        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());
        $s->type('S');

        // 反序（模拟排序换了行序）：id 1 从第 0 行跑到第 2 行
        $s->app->store->setRows(\array_reverse($s->app->store->rows->get()));
        $s->tick();

        $s->chord(KeyChord::enter());

        $after = $s->app->store->rows->get();
        check(
            'Table · 编辑：编辑中行序变了 ⇒ 提交仍写回**原来那条数据**（key=1，不是第 0 行）',
            $s->app->editLog === [[1, 'name', '甲S']]
                && ($after[2]['name'] ?? null) === '甲S'
                && ($after[0]['name'] ?? null) === '丙',
            'log=' . \json_encode($s->app->editLog) . ' rows=' . \json_encode($after),
        );

        $this->flushChecks();
    }

    /** ⑪ 编辑中的行被删掉 ⇒ 会话当场结束（不能对着空气改字） */
    public function testDeletingRowEndsSession(): void
    {
        $s = EditSession::open();

        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());

        $s->app->store->setRows([]);
        $s->tick();

        check(
            'Table · 编辑：编辑中的行被删 ⇒ 会话自动结束（不崩、不回调）',
            !$s->isEditing() && $s->app->editLog === [],
            'editing=' . ($s->isEditing() ? 'y' : 'n') . ' log=' . \json_encode($s->app->editLog),
        );

        $this->flushChecks();
    }

    /**
     * ⑫ `Ctrl+Backspace` / `Ctrl+Delete` 在表格**编辑中**也要通到草稿。
     *
     * ★ 键位表是共用的（`TextKeymap`），但表格有一条输入框没有的路：`editKey()` 的
     *   **收口键**（Esc / Enter / F2 / ↑ / ↓）判在 `TextKeymap` **之前**。谁哪天照
     *   Excel 补一条"空草稿时 Backspace 退出编辑"，`Ctrl+Backspace` 就会连带被吞 ——
     *   而 `TextKeymapTest` 直接调 `apply()`，看不见这一层。
     */
    public function testWordDeleteWorksInsideCellEditing(): void
    {
        $s = EditSession::open([['id' => 1, 'name' => 'hello world']]);

        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());

        $entered = $s->editWidget();
        check(
            'Table · 编辑中：草稿是整串',
            $s->isEditing() && $entered !== null && $entered->text() === 'hello world',
            $entered === null ? 'null' : $entered->text(),
        );

        $ate = $s->chord(KeyChord::ctrl('Backspace'));
        $back = $s->editWidget();
        check(
            'Table · 编辑中：Ctrl+Backspace 删到词首（空格留着、插入符在 6）',
            $ate && $back !== null && $back->text() === 'hello ' && $back->caretOffset() === 6,
            ($ate ? 'ate' : 'passed') . ' '
                . ($back === null ? 'null' : $back->text() . ' @' . $back->caretOffset()),
        );

        $s->chord(KeyChord::home());
        $s->chord(KeyChord::ctrl('Delete'));
        $forward = $s->editWidget();
        check(
            'Table · 编辑中：Ctrl+Delete 删到词尾（剩一个空格，且没跳出编辑）',
            $forward !== null && $forward->text() === ' ' && $s->isEditing(),
            $forward === null ? 'null' : \json_encode($forward->text()),
        );

        $this->flushChecks();
    }

    /**
     * ⑬ 编辑格内的按下归**文本**：插入符落到指针处。
     *
     * ★ 行容器 `ownsPress: true` 会抢走按下 ⇒ `TextEditingBridge::beginTextSelection()`
     *   那条泛化路径根本到不了表格；不自己接的话"单击格内 = 什么都不发生"（只有
     *   双击进编辑那一次能定点）。判据落在偏移上，不落在"点了以后还是编辑态"。
     */
    public function testClickInsideEditingCellMovesCaret(): void
    {
        $s = EditSession::open([['id' => 1, 'name' => 'hello world']]);
        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());

        $before = $s->editWidget()?->caretOffset();
        [$x, $y] = self::editorPoint($s);
        $s->tap($x + 2.0, $y, 2000.0);

        $after = $s->editWidget()?->caretOffset();
        check(
            'Table · 编辑：单击编辑格左缘 ⇒ 插入符从末尾(11)落到指针处(0)',
            $before === \strlen('hello world') && $after === 0 && $s->isEditing(),
            'before=' . ($before ?? 'null') . ' after=' . ($after ?? 'null'),
        );

        $this->flushChecks();
    }

    /** ⑭ 编辑格内拖选 ⇒ 草稿有文字选区（不是"框选格子"），且不退出编辑 */
    public function testDragInsideEditingCellSelectsText(): void
    {
        $s = EditSession::open([['id' => 1, 'name' => 'hello world']]);
        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());

        [$x, $y] = self::editorPoint($s);
        $s->app->dispatchInput(PointerEvent::down($x + 2.0, $y), 3000.0);
        $s->app->dispatchInput(PointerEvent::move($x + 40.0, $y), 3020.0);
        $s->app->dispatchInput(PointerEvent::up($x + 40.0, $y), 3040.0);
        $s->tick();

        $selected = $s->state?->selectedText() ?? '';
        check(
            'Table · 编辑：格内拖选 ⇒ 选中文本是前缀（"hello world" 的 head），仍在编辑',
            $s->isEditing() && $selected !== ''
                && \str_starts_with('hello world', $selected),
            'sel=' . \json_encode($selected) . ' editing=' . ($s->isEditing() ? 'y' : 'n'),
        );

        $this->flushChecks();
    }

    /**
     * ⑮ 同一行点**另一格** ⇒ 提交。
     *
     * ★ 旧规则是"换行才提交"，理由是拿不到"点在格内还是格外"的判据。现在格内的
     *   按下被文本手势接走，走到行手势就一定是格外 ⇒ 留着会话会同时画两个"当前格"
     *   （焦点框在新格、编辑盒在旧格），接着打字改的却是旧格。
     */
    public function testClickAnotherCellInSameRowCommits(): void
    {
        $s = EditSession::open();
        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());
        $s->type('Q');

        [$x, $y] = self::editorPoint($s);
        $s->tap($x - 50.0, $y, 4000.0);   // 同一行左侧的 id 列

        check(
            'Table · 编辑：同一行点另一格 ⇒ 提交（光标已在新格、编辑盒消失）',
            $s->app->editLog === [[1, 'name', '甲Q']]
                && !$s->isEditing()
                && $s->editBox() === null
                && $s->focusedCell() === ['row' => 0, 'col' => 0],
            'log=' . \json_encode($s->app->editLog)
                . ' editing=' . ($s->isEditing() ? 'y' : 'n')
                . ' cell=' . \json_encode($s->focusedCell()),
        );

        $this->flushChecks();
    }

    /** ⑯ 点可排序表头 ⇒ **先提交再排序**（否则会话跟着被排序挪走的行飘） */
    public function testHeaderTapCommitsBeforeSorting(): void
    {
        $s = EditSession::open();
        $s->chord(KeyChord::right());
        $s->chord(KeyChord::enter());
        $s->type('T');

        [$x, $y] = self::editorPoint($s);
        $s->tap($x - 50.0, $y - 40.0, 5000.0);   // id 列的表头（行区之上）

        check(
            'Table · 编辑：点表头 ⇒ 先提交再上报排序',
            $s->app->editLog === [[1, 'name', '甲T']]
                && $s->app->sortLog === [0]
                && !$s->isEditing(),
            'log=' . \json_encode($s->app->editLog)
                . ' sort=' . \json_encode($s->app->sortLog)
                . ' editing=' . ($s->isEditing() ? 'y' : 'n'),
        );

        $this->flushChecks();
    }

    /** 编辑盒的根坐标（左缘 + 垂直中线）—— 指针落点用它，别手抄列宽 */
    private static function editorPoint(EditSession $s): array
    {
        $box = $s->editBox();
        self::assertNotNull($box);
        [$x, $y] = RenderBox::absoluteOrigin($box);

        return [$x, $y + ($box->size()?->height ?? 20.0) / 2.0];
    }
}
