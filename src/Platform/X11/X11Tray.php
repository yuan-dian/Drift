<?php
declare(strict_types=1);

namespace Drift\Platform\X11;

use Drift\Platform\Tray;

use function drift_x11_tray_unwatch;
use function drift_x11_tray_watch;

/**
 * X11 托盘端口：用 yad --notification 承接 StatusIcon 宿主。
 *
 * ★ X11 的"托盘"是宿主协议（旧的 XEmbed / 新的 StatusNotifierItem），不是 Xlib
 *   自带能力。这里把协议交给 yad，与 zenity 对话框同一类工具：进程独立、不占
 *   宿主 X connection，宿主缺失时 install() 明确返回 false，调用方可重试/降级。
 *
 * ★ 单图标是 Tray 端口的既定语义；install() 更新时先移除旧进程，避免两个图标。
 *   remove() 幂等，未装过不是错误。
 *
 * @internal 平台实现；应用只认 Drift\Platform\Tray
 */
final class X11Tray implements Tray
{
    /** 内置图标名 → freedesktop 图标名；不收外部路径（随 exe 走的约定见 Tray 端口） */
    private const array ICONS = [
        'app' => 'application-x-executable',
        'info' => 'dialog-information',
        'warn' => 'dialog-warning',
        'error' => 'dialog-error',
    ];

    /** yad 菜单项分隔符；用控制字符避开源文案里的 `|` / `!` */
    private const MENU_SEP = "\x1e";

    /** yad 菜单字段分隔符（name!action!icon） */
    private const FIELD_SEP = "\x1f";

    /** @var resource|null */
    private $process = null;

    /** @var resource|null yad stdin：菜单更新靠 `menu:` 命令，不能提前关 */
    private $stdin = null;

    private string $fifo = '';

    private string $tooltip = '';

    private string $icon = 'app';

    /** @var list<array{id: int, label: string, enabled: bool, checked: bool, separator: bool}> */
    private array $menuItems = [];

    private static int $sequence = 0;

    /** 内置图标名 → freedesktop 图标名；通知与托盘共用同一份映射 */
    public static function iconName(string $icon): string
    {
        return self::ICONS[$icon] ?? self::ICONS['app'];
    }

    public static function available(): bool
    {
        return self::helper() !== null;
    }

    public function install(string $tooltip, string $icon = 'app'): bool
    {
        $helper = self::helper();
        if ($helper === null) {
            return false;
        }

        $this->tooltip = $tooltip;
        $this->icon = $icon;
        $this->remove();
        $this->fifo = \sys_get_temp_dir() . '/drift-x11-tray-' . \getmypid() . '-' . (++self::$sequence);
        if (!drift_x11_tray_watch($this->fifo)) {
            $this->fifo = '';

            return false;
        }

        $argv = [
            $helper,
            '--notification',
            '--image=' . self::iconName($icon),
            '--text=' . $tooltip,
            '--no-markup',
            '--listen',
            '--no-middle',
            '--separator=' . self::MENU_SEP,
            '--item-separator=' . self::FIELD_SEP,
            '--command=' . self::clickAction($this->fifo),
        ];
        if ($this->menuItems !== []) {
            $argv[] = '--menu=' . self::menuSpec($this->menuItems, $this->fifo);
        }
        $command = \implode(' ', \array_map('escapeshellarg', $argv));
        $pipes = [];
        $process = @\proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!\is_resource($process)) {
            drift_x11_tray_unwatch();
            $this->fifo = '';

            return false;
        }

        // yad 是前台进程；若宿主不存在它会在几十毫秒内退出。立刻回读一次，
        // 把"装上了但图标其实没起来"变成 install() 的 false，不留给调用方猜。
        \usleep(60000);
        $status = \proc_get_status($process);
        if (!$status['running']) {
            \fclose($pipes[0]);
            \proc_close($process);
            drift_x11_tray_unwatch();
            $this->fifo = '';

            return false;
        }
        $this->process = $process;
        $this->stdin = $pipes[0];

        return true;
    }

    public function remove(): void
    {
        if (\is_resource($this->stdin)) {
            \fclose($this->stdin);
            $this->stdin = null;
        }
        if ($this->fifo !== '') {
            drift_x11_tray_unwatch();
            $this->fifo = '';
        }
        if (!\is_resource($this->process)) {
            return;
        }
        $process = $this->process;
        $this->process = null;

        \proc_terminate($process, 15);  // SIGTERM：让助手自己收尾
        for ($i = 0; $i < 25; ++$i) {
            if (!\proc_get_status($process)['running']) {
                break;
            }
            \usleep(20000);
        }
        if (\proc_get_status($process)['running']) {
            \proc_terminate($process, 9);  // 不追杀就留僵尸/孤儿图标
        }
        \proc_close($process);
    }

    /**
     * 设置右键菜单。空数组 = 清除（右键回到无菜单状态）。
     *
     * ★ yad 的菜单只有 name/action/icon，没有勾选/禁用位；标量 IR 不缩水：
     *   `checked` 渲染为 `✓ ` 前缀、`enabled=false` 渲染为 ` (禁用)` 后缀且不绑动作。
     *   这是渲染降级，不是应用 API 分支（成熟框架在 Linux 也要重设菜单才生效）。
     */
    public function setMenu(array $items): bool
    {
        // yad 的 stdin `menu:` 遇到空值直接忽略（handle_stdin: if (value && *value)），
        // 所以清空菜单不能写空串，只能让助手按保存的 tooltip/icon 重起一份无菜单的。
        if ($items === []) {
            if ($this->menuItems === []) {
                return true;
            }
            $this->menuItems = [];

            return \is_resource($this->stdin)
                ? $this->install($this->tooltip, $this->icon)
                : true;
        }

        if (\is_resource($this->stdin)) {
            $payload = 'menu:' . self::menuSpec($items, $this->fifo) . "\n";
            $written = @\fwrite($this->stdin, $payload);
            if ($written !== \strlen($payload)) {
                return false;   // 写失败 / 短写时旧菜单与回调表都不动
            }
            \fflush($this->stdin);
        }
        $this->menuItems = $items;

        return true;
    }

    /**
     * yad 菜单串（纯函数，测试直接断言）。
     *
     * @param list<array{id: int, label: string, enabled: bool, checked: bool, separator: bool}> $items
     */
    public static function menuSpec(array $items, string $fifo): string
    {
        $parts = [];
        foreach ($items as $item) {
            if ($item['separator'] ?? false) {
                $parts[] = '';   // yad：空 name = 分隔线
                continue;
            }
            $label = \str_replace([self::MENU_SEP, self::FIELD_SEP, "\r", "\n"], ' ', (string) ($item['label'] ?? ''));
            // yad 把 name 交给 gtk_label_new_with_mnemonic()：字面下划线要写两次。
            $label = \str_replace('_', '__', $label);
            $labelParts = [$label];
            if ($item['checked'] ?? false) {
                $labelParts[0] = '✓ ' . $label;
            }
            if (!($item['enabled'] ?? true)) {
                $labelParts[] = ' (禁用)';
            }
            $label = \implode('', $labelParts);
            $action = ($item['enabled'] ?? true)
                ? self::fifoWrite('menu:' . (int) $item['id'] . '\\n', $fifo)
                : 'true';
            $parts[] = $label . self::FIELD_SEP . $action;
        }

        return \implode(self::MENU_SEP, $parts);
    }

    /** 左键 activation 写同一条 FIFO；Linux 不承诺区分单击 / 双击。 */
    public static function clickAction(string $fifo): string
    {
        return self::fifoWrite('click\\n', $fifo);
    }

    /**
     * 助手动作必须是 shell 命令行：yad 用 g_spawn_command_line_async() 执行，
     * 不解释 `>` 重定向，得显式请 /bin/sh 跑这段重定向。
     */
    private static function fifoWrite(string $line, string $fifo): string
    {
        $script = 'printf ' . \escapeshellarg($line) . ' > ' . \escapeshellarg($fifo);

        return 'sh -c ' . \escapeshellarg($script);
    }

    private static function helper(): ?string
    {
        return Tool::find('yad', 'DRIFT_X11_TRAY_BIN');
    }
}
