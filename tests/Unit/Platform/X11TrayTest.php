<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Input\TrayActivatedEvent;
use Drift\Input\TrayActivation;
use Drift\Input\TrayMenuItemActivatedEvent;
use Drift\Platform\WakeReason;
use Drift\Platform\X11\X11Platform;
use Drift\Platform\X11\X11Tray;

/**
 * Linux/X11 托盘：四键 IR → yad 菜单串 → FIFO 事件 → 框架事件。
 *
 * ★ 本机没有 yad / X host，真机由 Linux 门验；这里守住协议与纯函数形状。
 */
final class X11TrayTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        x11FakeReset();
        Errors::reset();
    }

    public function testMenuSpecKeepsFiveKeySemanticsAcrossYadLimits(): void
    {
        $items = [
            ['id' => 10, 'label' => '显示', 'enabled' => true, 'checked' => false, 'separator' => false],
            ['id' => 11, 'label' => '静音', 'enabled' => true, 'checked' => true, 'separator' => false],
            ['id' => 12, 'label' => '', 'enabled' => false, 'checked' => false, 'separator' => true],
            ['id' => 13, 'label' => "退出\x1eA\x1fB", 'enabled' => false, 'checked' => false, 'separator' => false],
            ['id' => 14, 'label' => 'File_Open', 'enabled' => true, 'checked' => false, 'separator' => false],
        ];
        $parts = explode("\x1e", X11Tray::menuSpec($items, '/tmp/drift-fifo'));

        check('IR · 五项描述产出五段（分隔线占一段）', count($parts) === 5);
        check('IR · 普通项带自带 id 的 menu:10 动作', str_contains($parts[0] ?? '', 'menu:10\\n'));
        check('IR · 菜单动作经 sh -c 执行（yad 不解释重定向）', str_contains($parts[0] ?? '', 'sh -c '));
        check('IR · checked 渲染为可见前缀', str_starts_with($parts[1] ?? '', '✓ 静音'));
        check('IR · 分隔线是空 name（yad 协议）', ($parts[2] ?? null) === '');
        check(
            'IR · disabled 可见且不绑动作',
            str_contains($parts[3] ?? '', ' (禁用)')
                && !str_contains($parts[3] ?? '', 'menu:13'),
        );
        $disabledLabel = explode("\x1f", $parts[3] ?? '', 2)[0] ?? '';
        check(
            'IR · 标签里的控制分隔符被清掉（协议不被文案打断）',
            $disabledLabel === '退出 A B (禁用)',
        );
        check('IR · GTK 助记符下划线按字面量转义', str_contains($parts[4] ?? '', 'File__Open'));
        check(
            'IR · 左键 activation 也写同一 FIFO',
            str_contains(X11Tray::clickAction('/tmp/drift-fifo'), 'sh -c ')
                && str_contains(X11Tray::clickAction('/tmp/drift-fifo'), 'click\\n')
                && str_contains(X11Tray::clickAction('/tmp/drift-fifo'), '/tmp/drift-fifo'),
        );
        check('IR · 空数组产出空串（清除菜单）', X11Tray::menuSpec([], '/tmp/drift-fifo') === '');
        $php = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Platform/X11/X11Tray.php');
        check(
            '协议 · 清空菜单重装助手（yad 忽略空 menu: 值）',
            str_contains($php, 'if ($items === [])')
                && str_contains($php, '$this->install($this->tooltip, $this->icon)'),
        );
        check(
            '壳 · tooltip 按纯文本交给 yad（不解析 Pango markup）',
            str_contains($php, "'--no-markup'"),
        );

        $this->flushChecks();
    }

    public function testBridgeWakesPumpFromTrayFifo(): void
    {
        $root = dirname(__DIR__, 3);
        $cc = (string) file_get_contents($root . '/cpp-src/x11/drift_x11.cc');

        check(
            '壳 · 托盘 FIFO 建在桥里并并入 select',
            str_contains($cc, 'mkfifo(')
                && str_contains($cc, 'FD_SET(g_trayFd, &fds)')
                && str_contains($cc, 'php_drift_x11_tray_watch('),
        );
        check(
            '协议 · FIFO 行 click / menu:N 翻译成统一事件',
            str_contains($cc, 'line == "click"')
                && str_contains($cc, 'String("tray-menu")')
                && str_contains($cc, 'String("tray")'),
        );
        check(
            '壳 · 保持写端，避免无 writer 时 select 空转',
            str_contains($cc, 'O_WRONLY | O_NONBLOCK'),
        );
        check(
            '壳 · wait 把 0 超时夹到 1ms 下限（无 vsync 不全速空转）',
            str_contains($cc, 'if (waitMs >= 0.0 && waitMs < 1.0)')
                && str_contains($cc, 'const double deadlineMs')
                && str_contains($cc, 'double ms = remainingMs;'),
        );

        $this->flushChecks();
    }

    public function testPlatformTranslatesTrayEventsLikeOtherPlatforms(): void
    {
        $platform = new X11Platform();
        $handle = $platform->window()->createWindow('托盘协议', 320, 240);
        $input = $platform->input($handle);
        x11FakeEvents([
            ['type' => 'tray', 'hwnd' => $handle, 'action' => 'click'],
            ['type' => 'tray-menu', 'hwnd' => $handle, 'id' => 2],
        ]);

        check('回灌 · 第一条/tray 被消费', $platform->waitEvents(-1.0) === WakeReason::Message);
        check('回灌 · 泵出一条', $platform->pumpEvents() === 1);
        $first = $input->poll();
        check(
            '回灌 · Linux click ⇒ TrayActivatedEvent',
            $first instanceof TrayActivatedEvent && $first->action === TrayActivation::Click,
        );

        check('回灌 · 第二条/tray-menu 被消费', $platform->waitEvents(-1.0) === WakeReason::Message);
        check('回灌 · 泵出一条', $platform->pumpEvents() === 1);
        $second = $input->poll();
        check(
            '回灌 · Linux id=2 ⇒ TrayMenuItemActivatedEvent(2)',
            $second instanceof TrayMenuItemActivatedEvent && $second->id === 2,
        );

        $this->flushChecks();
    }
}
