<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Input\ImeEvent;
use Drift\Input\ImePhase;
use Drift\Platform\Macos\MacosPlatform;
use Drift\Platform\WakeReason;
use Drift\Platform\Win32\Win32Platform;
use Drift\Platform\X11\X11Platform;

/**
 * IME 组字协议：三端桥 → wire（`type=ime`）→ `ImeEvent`，以及三端桥的接线锚点。
 *
 * 真机由各端人工门验；这里守住「字段名、相位、偏移口径与回调接线」不会静默漂移。
 */
final class ImeProtocolTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Errors::reset();
    }

    private function assertPreeditEvent(?object $event, string $text, int $caret, int $selection): void
    {
        check(
            '回灌 · preedit 翻译为 ImeEvent（文本 / 光标 / 选区）',
            $event instanceof ImeEvent
                && $event->phase === ImePhase::Preedit
                && $event->text === $text
                && $event->caret === $caret
                && $event->selectionLength === $selection,
            $event === null ? 'null' : get_class($event) . ' ' . json_encode(
                [$event->phase->value, $event->text, $event->caret, $event->selectionLength],
                JSON_UNESCAPED_UNICODE,
            ),
        );
    }

    public function testWin32TranslatesImeWireEvents(): void
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('ime', 320, 240);
        $input = $platform->input($handle);

        winPumpScript([
            ['type' => 'ime', 'hwnd' => $handle, 'phase' => 'preedit', 'text' => 'ni', 'caret' => 1, 'selection' => 0],
            ['type' => 'ime', 'hwnd' => $handle, 'phase' => 'commit', 'text' => '你好', 'caret' => 0, 'selection' => 0],
        ]);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $this->assertPreeditEvent($input->poll(), 'ni', 1, 0);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $commit = $input->poll();
        check(
            '回灌 · Win32 commit ⇒ ImeEvent::Commit(你好)',
            $commit instanceof ImeEvent && $commit->phase === ImePhase::Commit && $commit->text === '你好',
        );

        $this->flushChecks();
    }

    public function testMacosTranslatesImeWireEvents(): void
    {
        $platform = new MacosPlatform();
        $handle = $platform->window()->createWindow('ime', 320, 240);
        $input = $platform->input($handle);
        macosFakeEvents([
            ['type' => 'ime', 'hwnd' => $handle, 'phase' => 'preedit', 'text' => 'ni', 'caret' => 2, 'selection' => 1],
            ['type' => 'ime', 'hwnd' => $handle, 'phase' => 'commit', 'text' => '你', 'caret' => 0, 'selection' => 0],
        ]);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $this->assertPreeditEvent($input->poll(), 'ni', 2, 1);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $commit = $input->poll();
        check(
            '回灌 · macOS commit ⇒ ImeEvent::Commit(你)',
            $commit instanceof ImeEvent && $commit->phase === ImePhase::Commit && $commit->text === '你',
        );

        $this->flushChecks();
    }

    public function testX11TranslatesImeWireEvents(): void
    {
        $platform = new X11Platform();
        $handle = $platform->window()->createWindow('ime', 320, 240);
        $input = $platform->input($handle);
        x11FakeEvents([
            ['type' => 'ime', 'hwnd' => $handle, 'phase' => 'preedit', 'text' => '', 'caret' => 0, 'selection' => 0],
            ['type' => 'ime', 'hwnd' => $handle, 'phase' => 'commit', 'text' => '你', 'caret' => 0, 'selection' => 0],
        ]);

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $clear = $input->poll();
        check(
            '回灌 · X11 空 preedit ⇒ ImeEvent（取消组字）',
            $clear instanceof ImeEvent && $clear->phase === ImePhase::Preedit && $clear->text === '',
        );

        $platform->waitEvents(-1.0);
        $platform->pumpEvents();
        $commit = $input->poll();
        check(
            '回灌 · X11 commit ⇒ ImeEvent::Commit(你)',
            $commit instanceof ImeEvent && $commit->phase === ImePhase::Commit && $commit->text === '你',
        );

        $this->flushChecks();
    }

    public function testUnknownPhaseIsReportedNotTreatedAsPreedit(): void
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('ime', 320, 240);
        $input = $platform->input($handle);

        winPumpScript([
            ['type' => 'ime', 'hwnd' => $handle, 'phase' => 'bogus', 'text' => 'x'],
        ]);
        $platform->waitEvents(-1.0);
        check('回灌 · 未知 phase 被丢弃', $platform->pumpEvents() === 0);
        check('回灌 · 不产生事件', $input->poll() === null);
        $diags = Errors::recentDiagnostics();
        check(
            '回灌 · 留一条 Diagnostic 指名 phase',
            count($diags) === 1
                && str_contains((string) json_encode($diags, JSON_UNESCAPED_UNICODE), 'IME phase'),
            json_encode($diags, JSON_UNESCAPED_UNICODE),
        );

        $this->flushChecks();
    }

    public function testMacosImeCaretFeedsBridgeInPoints(): void
    {
        $platform = new MacosPlatform();
        $handle = $platform->window()->createWindow('ime', 320, 240);
        macosFakeReset();
        $platform->imeCaret($handle, [12.5, 20.0, 18.0]);
        $platform->imeCaret($handle, null);

        $calls = macosImeCaretCalls();
        check(
            '桥 · imeCaret 以逻辑点透传并支持收掉',
            $calls === [
                [$handle, true, 12.5, 20.0, 18.0],
                [$handle, false, 0.0, 0.0, 0.0],
            ],
            json_encode($calls),
        );

        $this->flushChecks();
    }

    public function testBridgeSourceAnchorsMatchWire(): void
    {
        $root = dirname(__DIR__, 3);
        $win32 = (string) file_get_contents($root . '/cpp-src/win32/drift_win32.cc');
        $macos = (string) file_get_contents($root . '/cpp-src/macos/drift_macos.mm');
        $x11 = (string) file_get_contents($root . '/cpp-src/x11/drift_x11.cc');

        check(
            '桥 · Win32 取 GCS_COMPSTR + GCS_CURSORPOS 并输出 ime wire',
            str_contains($win32, 'GCS_COMPSTR')
                && str_contains($win32, 'GCS_CURSORPOS')
                && str_contains($win32, 'kEvIme')
                && str_contains($win32, 'out.set("type", "ime")'),
        );
        check(
            '桥 · Win32 输入法锚点 caret 透明（组字起点不再多画一根竖线）',
            str_contains($win32, 'CreateBitmap(2, 2, 1, 1')
                && str_contains($win32, 'CreateCaret(hwnd, anchor, 0, 0)')
                && !str_contains($win32, 'CreateCaret(hwnd, nullptr, 1,'),
        );
        check(
            '桥 · Win32 IME 坐标分流（SetCaretPos 逻辑 / ClientToScreen 设备）',
            str_contains($win32, 'LONG lx = (LONG)((double)win.imeX / imeScale);')
                && str_contains($win32, 'POINT pt = {(LONG)win.imeX, (LONG)win.imeY};')
                && str_contains($win32, 'pos->cLineHeight = (LONG)win.imeH;'),
        );
        check(
            '桥 · macOS 实现 NSTextInputClient 并输出 ime wire',
            str_contains($macos, '<NSTextInputClient>')
                && str_contains($macos, 'interpretKeyEvents:')
                && str_contains($macos, 'setMarkedText:')
                && str_contains($macos, 'firstRectForCharacterRange:')
                && str_contains($macos, 'pushImeEvent')
                && str_contains($macos, 'php_drift_macos_ime_set_caret')
                && str_contains($macos, 'event.type == "ime"'),
        );
        check(
            '桥 · macOS 组字中可打印键不抢发 key，选区按 selEnd 映射',
            str_contains($macos, 'isPrintableKeyName(name)')
                && str_contains($macos, 'const int caret = utf8ByteOffset(text, selEnd);'),
        );
        check(
            '桥 · X11 注册 XIM 预编辑回调并输出 ime wire',
            str_contains($x11, 'XIM_PREEDIT_CALLBACKS')
                && str_contains($x11, 'XNPreeditDrawCallback')
                && str_contains($x11, 'imePreeditDraw')
                && str_contains($x11, 'imePreeditDone')
                && str_contains($x11, '"ime"'),
        );

        $this->flushChecks();
    }
}
