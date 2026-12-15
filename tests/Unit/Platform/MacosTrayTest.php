<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Input\TrayActivatedEvent;
use Drift\Input\TrayActivation;
use Drift\Input\TrayMenuItemActivatedEvent;
use Drift\Platform\Macos\MacosPlatform;
use Drift\Platform\Macos\MacosTray;
use Drift\Platform\WakeReason;

/**
 * macOS 托盘的端口与 wire 对账。
 *
 * ★ 本机没有 AppKit，真机行为由 macOS 门验；这里守住**能静态守住的一半**：
 *   四键 IR 在桥里逐字段落地、事件字段与 PHP 翻译点同形、端口转发不丢下标。
 */
final class MacosTrayTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        macosFakeReset();
        Errors::reset();
    }

    public function testBridgeUsesSharedFourKeyMenuWire(): void
    {
        $root = dirname(__DIR__, 3);
        $mm = (string) file_get_contents($root . '/cpp-src/macos/drift_macos.mm');
        $code = (string) preg_replace('#/\*.*?\*/#s', '', $mm);
        $code = (string) preg_replace('#//[^\n]*#', '', $code);

        foreach (['id', 'label', 'enabled', 'checked', 'separator'] as $key) {
            check(
                '桥 · macOS set_menu 读取五键 IR 的 ' . $key,
                str_contains($code, 'a.get("' . $key . '")'),
            );
        }
        preg_match_all('/pushTrayActivation\("([^"]+)"\)/', $code, $m);
        $wire = array_values(array_unique($m[1]));
        $enum = array_map(static fn (TrayActivation $c): string => $c->value, TrayActivation::cases());
        sort($wire);
        sort($enum);
        check(
            '协议 · macOS action 字面量集合 == TrayActivation::cases()（漂移即红）',
            $wire === $enum,
            'mac=[' . implode(',', $wire) . '] enum=[' . implode(',', $enum) . ']',
        );
        check(
            '桥 · 原生 NSMenu 落实 disabled / checked / separator',
            str_contains($code, 'NSMenuItem')
                && str_contains($code, 'menu.autoenablesItems = NO;')
                && str_contains($code, 'NSControlStateValueOn')
                && str_contains($code, '[NSMenuItem separatorItem]'),
        );
        check(
            '桥 · install 从保存的四键数据重建菜单（remove 后重装仍在）',
            substr_count($code, 'g_trayMenu = buildTrayMenu();') >= 2,
        );
        check(
            '桥 · 右键也走原生菜单，空菜单回 context',
            str_contains($code, 'popUpStatusItemMenu:g_trayMenu')
                && str_contains($code, 'pushTrayActivation("context")'),
        );
        check(
            '协议 · macOS tray 输出 action、tray-menu 输出 id',
            str_contains($code, 'out.set("action", String(event.action.c_str()))')
                && str_contains($code, 'out.set("id", (Int)event.id)'),
        );
        check(
            '泵 · 吞掉右键 NSEvent 后循环顶仍查事件队列',
            preg_match(
                '/for \(;;\)\s*\{.*?if \(!g_events\.empty\(\)\)\s*\{\s*return popEvent\(\);/s',
                $code,
            ) === 1,
        );

        $php = (string) file_get_contents($root . '/src/Platform/Macos/MacosPlatform.php');
        check(
            '协议 · PHP 翻译点认 tray / tray-menu 两个 type',
            str_contains($php, "if (\$type === 'tray')")
                && str_contains($php, "if (\$type === 'tray-menu')"),
        );

        $this->flushChecks();
    }

    public function testPortForwardsSharedWireAndKeepsIndex(): void
    {
        $tray = new MacosTray();
        $items = [
            ['id' => 1, 'label' => '显示', 'enabled' => true, 'checked' => false, 'separator' => false],
            ['id' => 2, 'label' => '', 'enabled' => false, 'checked' => false, 'separator' => true],
        ];

        check('端口 · install 透传参数', $tray->install('提示', 'info') === true);
        check('端口 · setMenu 透传五键原数组（id 不改）', $tray->setMenu($items) === true);
        $tray->remove();

        $calls = macosTrayCalls();
        check(
            '端口 · 桥调用按 install / set-menu / remove 顺序留下',
            count($calls) === 3
                && $calls[0] === ['install', '提示', 'info']
                && $calls[1] === ['set-menu', $items]
                && $calls[2] === ['remove'],
            'calls=' . json_encode($calls, JSON_UNESCAPED_UNICODE),
        );

        $GLOBALS['DRIFT_FAKE_MACOS_TRAY_OK'] = false;
        check('端口 · 系统拒绝 install 时如实返回 false', $tray->install('提示') === false);
        check('端口 · 系统拒绝 setMenu 时如实返回 false', $tray->setMenu([]) === false);

        $this->flushChecks();
    }

    public function testPlatformReturnsTrayAndTranslatesSameEventsAsWin32(): void
    {
        $platform = new MacosPlatform();
        check('平台 · 桥存在时 tray() 给真端口', $platform->tray() instanceof MacosTray);

        $handle = $platform->window()->createWindow('托盘协议', 320, 240);
        $input = $platform->input($handle);
        macosFakeEvents([
            ['type' => 'tray', 'hwnd' => $handle, 'action' => 'double-click'],
            ['type' => 'tray-menu', 'hwnd' => $handle, 'id' => 2],
        ]);

        check('回灌 · 第一条/tray 事件被消费', $platform->waitEvents(-1.0) === WakeReason::Message);
        check('回灌 · 泵出一条', $platform->pumpEvents() === 1);
        $first = $input->poll();
        check(
            '回灌 · macOS double-click ⇒ TrayActivatedEvent',
            $first instanceof TrayActivatedEvent && $first->action === TrayActivation::DoubleClick,
        );

        check('回灌 · 第二条/tray-menu 事件被消费', $platform->waitEvents(-1.0) === WakeReason::Message);
        check('回灌 · 泵出一条', $platform->pumpEvents() === 1);
        $second = $input->poll();
        check(
            '回灌 · macOS id=2 ⇒ TrayMenuItemActivatedEvent(2)',
            $second instanceof TrayMenuItemActivatedEvent && $second->id === 2,
        );

        $this->flushChecks();
    }
}
