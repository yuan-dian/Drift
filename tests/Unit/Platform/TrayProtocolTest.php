<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\App\AppScope;
use Drift\App\Application;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Errors;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\TrayActivatedEvent;
use Drift\Input\TrayActivation;
use Drift\Input\TrayMenuItemActivatedEvent;
use Drift\Platform\Win32\Win32Platform;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 托盘激活的**跨语言协议**判据。
 *
 * ★ 不把 action 当普通字符串测：它是 C++ `toArray()` 与 `TrayActivation` 之间的 wire
 *   协议，两边各写一份字面量。这里同时守两头 —— 对账测试保证两侧集合相等，
 *   回灌测试保证未知值不会静默当 click。少任何一条，协议漂移都静默。
 */
final class TrayProtocolTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        winLoopReset();
    }

    public function testCppWireActionsMatchEnum(): void
    {
        $cc = (string) file_get_contents(
            dirname(__DIR__, 3) . '/cpp-src/win32/drift_win32.cc'
        );
        $start = strpos($cc, 'case kEvTray:');
        $end = strpos($cc, 'default:', $start === false ? 0 : $start);
        check('协议 · C++ 里找得到 kEvTray 分支', $start !== false && $end !== false);
        if ($start === false || $end === false) {
            $this->flushChecks();

            return;
        }

        $branch = substr($cc, $start, $end - $start);
        preg_match_all('/out\.set\("action",\s*"([^"]+)"\)/', $branch, $m);
        $wire = $m[1];
        $enum = array_map(static fn (TrayActivation $c): string => $c->value, TrayActivation::cases());
        sort($wire);
        sort($enum);
        check(
            '协议 · C++ action 字面量集合 == TrayActivation::cases()（漂移即红）',
            $wire === $enum,
            'cc=[' . implode(',', $wire) . '] enum=[' . implode(',', $enum) . ']',
        );

        $this->flushChecks();
    }

    public function testTranslateMapsEveryWireAction(): void
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('协议', 320, 240);
        $input = $platform->input($handle);

        foreach (['click', 'double-click', 'context'] as $wire) {
            winPumpScript([['type' => 'tray', 'hwnd' => $handle, 'action' => $wire]]);
            $platform->waitEvents(-1.0);   // 等：把桥事件暂存进 pending
            check("回灌 · 泵到一条 tray 事件（{$wire}）", $platform->pumpEvents() === 1);
            $event = $input->poll();
            check(
                "回灌 · {$wire} ⇒ TrayActivatedEvent(TrayActivation::$wire)",
                $event instanceof TrayActivatedEvent
                    && $event->action === TrayActivation::from($wire),
            );
        }

        $this->flushChecks();
    }

    public function testUnknownOrMissingWireActionIsReportedNotTreatedAsClick(): void
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('协议', 320, 240);
        $input = $platform->input($handle);

        foreach ([
            [['action' => 'triple-click'], 'triple-click'],
            [[], '缺失'],
        ] as [$extra, $needle]) {
            Errors::reset();
            winPumpScript([['type' => 'tray', 'hwnd' => $handle] + $extra]);
            $platform->waitEvents(-1.0);
            check('回灌 · 未知/缺失 action 被丢弃（' . $needle . '）', $platform->pumpEvents() === 0);
            check('回灌 · 不产生事件（不静默当 click）', $input->poll() === null);
            $diags = Errors::recentDiagnostics();
            check(
                '回灌 · 留一条 Diagnostic（' . $needle . '）',
                count($diags) === 1
                    && str_contains((string) json_encode($diags, JSON_UNESCAPED_UNICODE), $needle),
                'diag=' . json_encode($diags, JSON_UNESCAPED_UNICODE),
            );
        }

        $this->flushChecks();
    }

    public function testSystemEventReachesApplicationHook(): void
    {
        $app = new TrayHookApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));
        check('钩子 · 未派发前无动作', $app->seen === null);

        check(
            '钩子 · TrayActivatedEvent 被 handleSystemEvent 认领',
            $app->handleSystemEvent(new TrayActivatedEvent(TrayActivation::Context)) === true,
        );
        check('钩子 · 强类型 action 原样到达覆写', $app->seen === TrayActivation::Context);

        $this->flushChecks();
    }

    public function testCppTrayMenuBranchMatchesPhpTranslate(): void
    {
        $root = dirname(__DIR__, 3);
        $cc = (string) file_get_contents($root . '/cpp-src/win32/drift_win32.cc');
        $start = strpos($cc, 'case kEvTrayMenu:');
        $end = strpos($cc, 'default:', $start === false ? 0 : $start);
        check('协议 · C++ 里找得到 kEvTrayMenu 分支', $start !== false && $end !== false);
        if ($start === false || $end === false) {
            $this->flushChecks();

            return;
        }

        $branch = substr($cc, $start, $end - $start);
        preg_match('/out\.set\("type",\s*"([^"]+)"\)/', $branch, $m);
        $wire = $m[1] ?? '';
        check(
            '协议 · kEvTrayMenu 输出 type 与 id 两个字段',
            $wire !== '' && str_contains($branch, 'out.set("id"'),
            'branch=' . trim($branch),
        );

        $php = (string) file_get_contents($root . '/src/Platform/Win32/Win32Platform.php');
        check(
            '协议 · PHP 翻译点认的 type 与 C++ 输出一致（漂移即红）',
            $wire !== '' && str_contains($php, "if (\$type === '" . $wire . "')"),
            'wire=' . $wire,
        );

        $this->flushChecks();
    }

    public function testTranslateMapsTrayMenuId(): void
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('协议', 320, 240);
        $input = $platform->input($handle);

        winPumpScript([['type' => 'tray-menu', 'hwnd' => $handle, 'id' => 2]]);
        $platform->waitEvents(-1.0);
        check('回灌 · 泵到一条 tray-menu 事件', $platform->pumpEvents() === 1);
        $event = $input->poll();
        check(
            '回灌 · tray-menu id=2 ⇒ TrayMenuItemActivatedEvent(id=2)',
            $event instanceof TrayMenuItemActivatedEvent && $event->id === 2,
            'event=' . ($event === null ? 'null' : $event::class),
        );

        $this->flushChecks();
    }

    public function testInvalidTrayMenuIdIsReportedAndDropped(): void
    {
        $platform = new Win32Platform();
        $handle = $platform->window()->createWindow('协议', 320, 240);
        $input = $platform->input($handle);

        foreach ([[], ['id' => -1], ['id' => 'x']] as $payload) {
            Errors::reset();
            winPumpScript([['type' => 'tray-menu', 'hwnd' => $handle] + $payload]);
            $platform->waitEvents(-1.0);
            check('回灌 · 非法 id 被丢弃（' . json_encode($payload) . '）', $platform->pumpEvents() === 0);
            check('回灌 · 非法 id 不产生事件', $input->poll() === null);
            $diags = Errors::recentDiagnostics();
            check(
                '回灌 · 非法 id 留一条 Diagnostic（' . json_encode($payload) . '）',
                count($diags) === 1 && str_contains($diags[0] ?? '', '托盘菜单事件缺少合法 id'),
                'diag=' . json_encode($diags),
            );
        }

        $this->flushChecks();
    }

    public function testTrayMenuItemEventInvokesRegisteredHandler(): void
    {
        $hits = [];
        $scope = AppScope::make()->setTrayMenuHandlers([
            1 => null,
            2 => static function () use (&$hits): void {
                $hits[] = 'mute';
            },
        ]);
        $app = new TrayHookApplication([], $scope);
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));

        check(
            '回调 · TrayMenuItemActivatedEvent 被 handleSystemEvent 认领',
            $app->handleSystemEvent(new TrayMenuItemActivatedEvent(2)) === true,
        );
        check('回调 · id 命中登记的回调', $hits === ['mute'], 'hits=' . json_encode($hits));

        // 表内 null = 没绑回调（含分隔线）：点击无动作，不是不同步
        Errors::reset();
        check(
            '回调 · 无回调项被认领但不报错',
            $app->handleSystemEvent(new TrayMenuItemActivatedEvent(1)) === true
                && Errors::recentDiagnostics() === []
                && $hits === ['mute'],
        );

        Errors::reset();
        $app->handleSystemEvent(new TrayMenuItemActivatedEvent(5));
        $diags = Errors::recentDiagnostics();
        check(
            '回调 · 未登记的 id 留一条 Diagnostic（不静默吞）',
            count($diags) === 1 && str_contains($diags[0] ?? '', '托盘菜单 id 未登记'),
            'diag=' . json_encode($diags),
        );

        $this->flushChecks();
    }

    public function testTraySinkIsHiddenTopLevelForMenuOwner(): void
    {
        $cc = (string) file_get_contents(dirname(__DIR__, 3) . '/cpp-src/win32/tray.cc');
        preg_match('/CreateWindowExW\((.*?)\);/s', $cc, $m);
        $call = $m[1] ?? '';
        check(
            '壳 · 托盘 helper 窗是隐藏顶层 tool window（才能作菜单 owner）',
            str_starts_with(trim($call), 'WS_EX_TOOLWINDOW,'),
            'call=' . trim($call),
        );
        check(
            '壳 · 托盘 helper 窗不是 HWND_MESSAGE（消息专用窗设不上前台）',
            $call !== '' && !str_contains($call, 'HWND_MESSAGE'),
        );
        check(
            '壳 · 弹菜单前先 SetForegroundWindow 且用 TPM_RETURNCMD',
            str_contains($cc, 'SetForegroundWindow(owner)')
                && str_contains($cc, 'TPM_RETURNCMD | TPM_RIGHTBUTTON'),
        );

        $this->flushChecks();
    }

    public function testTrayCallbackUsesVersion4AndHandlesTaskbarCreated(): void
    {
        $cc = (string) file_get_contents(dirname(__DIR__, 3) . '/cpp-src/win32/tray.cc');
        // 去注释后再查：只在注释里写了名字不算过
        $code = (string) preg_replace('#/\*.*?\*/#s', '', $cc);
        $code = (string) preg_replace('#//[^\n]*#', '', $code);

        foreach ([
            'NIM_SETVERSION' => 'NIM_ADD 后必须切版本',
            'NOTIFYICON_VERSION_4' => 'v4 回调协议（双击 / 键盘激活语义）',
            'NIF_SHOWTIP' => 'v4 下保留标准 tooltip',
            'TaskbarCreated' => 'Explorer 重启后重加图标',
            'NIN_SELECT' => '左键单击',
            'NIN_KEYSELECT' => '键盘激活',
            'WM_LBUTTONDBLCLK' => '双击',
            'WM_CONTEXTMENU' => '右键 / 键盘上下文菜单',
            'SM_CXICON' => '气泡大图标（NIIF_LARGE_ICON 要 32px）',
        ] as $token => $why) {
            check('壳 · tray.cc 代码含 ' . $token . '（' . $why . '）', str_contains($code, $token));
        }

        $this->flushChecks();
    }

    /**
     * 托盘回调由 explorer **同步发来**（`InSendMessage`）：WndProc 在 `GetMessageW` /
     * `PeekMessageW` 内部执行，泵还阻塞在取消息上、不会自己回头查队列 ⇒ 入队后必须投闹钟。
     */
    public function testTrayEnqueueWakesBlockedPump(): void
    {
        $cc = (string) file_get_contents(dirname(__DIR__, 3) . '/cpp-src/win32/drift_win32.cc');
        $code = (string) preg_replace('#/\*.*?\*/#s', '', $cc);
        $code = (string) preg_replace('#//[^\n]*#', '', $code);

        foreach (['enqueueTrayActivation', 'enqueueTrayMenu'] as $fn) {
            $start = strpos($code, 'void ' . $fn . '(');
            $end = $start === false ? false : strpos($code, "\n}", $start);
            $body = ($start === false || $end === false) ? '' : substr($code, $start, $end - $start);
            check(
                '壳 · ' . $fn . ' 入队后叫醒泵（托盘回调是同步消息，泵不会自己醒）',
                str_contains($body, 'wakePump('),
                'body=' . trim($body),
            );
        }

        $this->flushChecks();
    }

    /**
     * 菜单身份的**全链路**对账：三端都要把 id 原样挂到原生控件、点击后原样送回。
     *
     * ★ 只查"字段存在"挡不住 `cmd - 1` / `tag = i` 这类变形回归 —— 那正是
     *   显式 id 协议要消灭的失效形态。所以每端锚定函数体，正向查 id、负向查下标。
     */
    public function testMenuIdentitySurvivesMountAndDispatchOnEveryBridge(): void
    {
        $root = dirname(__DIR__, 3);
        $contracts = [
            'Win32 挂载' => [
                'cpp-src/win32/tray.cc', 'void showTrayMenu(int x, int y)',
                ['AppendMenuW(menu, flags, (UINT_PTR)item.id,'], ['(UINT_PTR)(i', 'i + 1'],
            ],
            'Win32 回传' => [
                'cpp-src/win32/tray.cc', 'void showTrayMenu(int x, int y)',
                ['enqueueTrayMenu(cmd)'], ['cmd - 1', 'cmd-1'],
            ],
            'macOS 挂载' => [
                'cpp-src/macos/drift_macos.mm', 'static NSMenu *buildTrayMenu()',
                ['entry.tag = (NSInteger)item.id;'], ['entry.tag = (NSInteger)i;', 'tag = i;'],
            ],
            'macOS 回传' => [
                'cpp-src/macos/drift_macos.mm', "- (void)traySelect:(NSMenuItem *)sender\n{",
                ['pushTrayMenu((int)sender.tag)'], ['sender.tag - 1', 'sender.tag-1'],
            ],
            'X11 挂载' => [
                'src/Platform/X11/X11Tray.php', 'public static function menuSpec(',
                ["'menu:'", "\$item['id']"], [],
            ],
            'X11 回传' => [
                'cpp-src/x11/drift_x11.cc', 'static bool popTrayLine(Array &out)',
                ['line.c_str() + 5', 'out.set("id", (Int)id)'], [],
            ],
        ];

        foreach ($contracts as $label => [$file, $fn, $has, $hasNot]) {
            $src = (string) file_get_contents($root . '/' . $file);
            $code = (string) preg_replace('#/\*.*?\*/#s', '', $src);
            $code = (string) preg_replace('#//[^\n]*#', '', $code);
            $code = \str_replace("\r\n", "\n", $code);   // CRLF 不让多行锚点失配
            $start = strpos($code, $fn);
            $end = $start === false ? false : strpos($code, "\n}", $start);
            $body = ($start === false || $end === false) ? '' : substr($code, $start, $end - $start);

            check($label . ' · 定位到函数体', $body !== '', 'fn=' . $fn);
            foreach ($has as $needle) {
                check($label . ' · 身份载荷用 id 原值（' . $needle . '）', str_contains($body, $needle));
            }
            foreach ($hasNot as $bad) {
                check($label . ' · 不含下标变形 ' . $bad, !str_contains($body, $bad));
            }
        }

        $this->flushChecks();
    }
}

/** 记录钩子收到的 action；不推帧，attach 后 root 即建立。 */
final class TrayHookApplication extends Application
{
    public ?TrayActivation $seen = null;

    public function buildRoot(): Widget
    {
        return Text::make('托盘');
    }

    protected function onTrayActivated(TrayActivation $action): void
    {
        $this->seen = $action;
    }
}
