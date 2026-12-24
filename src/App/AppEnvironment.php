<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Errors;
use Drift\Platform\Clipboard;
use Drift\Widget\Element;
use Drift\Widget\Environment;
use Drift\Widget\Modal;
use Drift\Widget\Snackbar;
use Drift\Widget\Widget;

/**
 * {@see Environment} 的唯一实现：应用侧能力的收口点。
 *
 * ## 三类来源
 *
 * | 能力 | 来源 | 为什么在那儿 |
 * |---|---|---|
 * | 浮层 / 定时器 | 本窗 `OverlayManager` / `PumpHost` | 窗口私有：跨窗共享会把 A 窗的通知弹到 B 窗 |
 * | 对话框 | `AppScope` 的端口槽 | 一个进程一份（`Win32Dialog` 的 owner 每次现取，不绑窗口） |
 * | 剪贴板 | `Application::clipboard()` 覆写点（默认读 `AppScope`） | 编辑命令环也走这里：两个消费者必须看到同一端口 |
 * | 外部地址打开 | `AppScope` 的端口槽 | 与对话框同档：一个进程一份；协议策略留在本门面 |
 * | 窗口拖动 | 组合根 `windowDrag()` 注册的闭包 | 平台实现只有组合根能提，这里只持不透明闭包 |
 *
 * ## 不持有 Application
 *
 * 门面只暴露能力，不暴露 `frame()` / `attach()` / `input` —— Store 与控件拿到它
 * 也摸不到帧循环。剪贴板拿的是覆写点的闭包而非宿主本身：应用仍可覆写端口，
 * 但门面不会顺带拿到帧内方法。
 *
 * ## 为什么 `windowDrag` 是可变槽（本类唯一非 readonly 字段）
 *
 * 组合根在**建窗之后**才知道拖动怎么实现（要 `WindowHost` 与窗口句柄，两者都在
 * `WindowSet::open()` 的回调里）。而 `AppEnvironment` 在 `Application` 构造时就建好
 * —— 早于建窗。所以能力是**后注册、先可用**：注册前 `supportsWindowDrag()` 是
 * `false`，`build()` 期据此决定画不画自绘按钮，正好对上"无边框窗 -> 顶条要按钮"。
 *
 * @api
 */
final class AppEnvironment implements Environment
{
    /** 组合根注册的窗口拖动；`null` = 有原生标题栏 */
    private ?\Closure $windowDrag = null;

    /** 缺端口时只报一次 —— 一遍一遍刷 Diagnostic 会把 ring 里别的线索挤掉 */
    private bool $dialogMissingReported = false;

    private bool $clipboardMissingReported = false;

    private bool $launcherMissingReported = false;

    private bool $trayMissingReported = false;

    private bool $notifierMissingReported = false;

    private bool $trayMenuMissingReported = false;

    private bool $notifyRejectedReported = false;

    /**
     * 托盘菜单项的下一个身份号（从 1 起，0 留给原生菜单的"取消"）。
     * 单调递增而不是按下标：壳回灌带 id，菜单重构 / 过滤不会错位到别的回调。
     */
    private int $nextTrayMenuId = 1;

    public function __construct(
        private readonly OverlayManager $overlay,
        private readonly PumpHost $pumps,
        private readonly AppScope $scope,
        /** @var \Closure(): ?\Drift\Platform\Clipboard 与编辑命令环共用的覆写点 */
        private readonly \Closure $clipboardProvider,
    ) {
    }

    /** 组合根在 `attach()` 之前调；`null` 也能传（清掉已注册的，多窗口关掉无边框时用不到但不该崩） */
    public function setWindowDrag(?\Closure $drag): void
    {
        $this->windowDrag = $drag;
    }

    // ── 浮层 ────────────────────────────────────────────────────────────

    public function showSnackbar(Snackbar $snackbar): void
    {
        $this->overlay->showSnackbar($snackbar);
    }

    public function dismissSnackbar(): void
    {
        $this->overlay->dismissSnackbar();
    }

    /** 当前是否有通知在显示（devtools / 测试读法，不进 `Environment` 契约） */
    public function hasSnackbar(): bool
    {
        return $this->overlay->hasSnackbar();
    }

    /** 排队等待的通知条数（同上） */
    public function snackbarQueueLength(): int
    {
        return $this->overlay->snackbarQueueLength();
    }

    public function showModal(Modal $modal): void
    {
        $this->overlay->showModal($modal);
    }

    public function closeModal(): void
    {
        $this->overlay->closeModal();
    }

    public function showMenu(
        Widget $panel,
        ?Element $anchor = null,
        ?float $atX = null,
        ?float $atY = null,
    ): void {
        $this->overlay->showMenu($panel, $anchor, $atX, $atY);
    }

    public function closeMenu(): void
    {
        $this->overlay->closeMenu();
    }

    // ── 定时器 ──────────────────────────────────────────────────────────

    /** @param \Closure(): void $callback */
    public function after(int $milliseconds, \Closure $callback): int
    {
        return $this->pumps->after($milliseconds, $callback);
    }

    public function cancelAfter(int $id): void
    {
        $this->pumps->cancelAfter($id);
    }

    // ── 平台端口 ────────────────────────────────────────────────────────

    public function openFile(string $title, array $filters = []): ?string
    {
        $dialog = $this->dialog();

        return $dialog?->openFile($title, $filters);
    }

    public function openFiles(string $title, array $filters = []): array
    {
        return $this->dialog()?->openFiles($title, $filters) ?? [];
    }

    public function saveFile(string $title, string $defaultName = '', array $filters = []): ?string
    {
        return $this->dialog()?->saveFile($title, $defaultName, $filters);
    }

    public function alert(string $title, string $body): void
    {
        $this->dialog()?->alert($title, $body);
    }

    public function confirm(string $title, string $body): bool
    {
        return $this->dialog()?->confirm($title, $body) ?? false;
    }

    public function clipboardText(): ?string
    {
        $clipboard = $this->clipboard();

        return $clipboard?->has(Clipboard::TEXT) === true ? $clipboard->read(Clipboard::TEXT) : null;
    }

    public function setClipboardText(string $text): void
    {
        $this->clipboard()?->write([Clipboard::TEXT => $text]);
    }

    public function hasClipboardText(): bool
    {
        return $this->clipboard()?->has(Clipboard::TEXT) ?? false;
    }

    public function clipboardFormats(): array
    {
        return $this->clipboard()?->formats() ?? [];
    }

    public function clipboardRead(string $format): ?string
    {
        $clipboard = $this->clipboard();
        if ($clipboard === null || !$clipboard->has($format)) {
            return null;
        }

        return $clipboard->read($format);
    }

    public function setClipboard(array $formats): bool
    {
        return $this->clipboard()?->write($formats) ?? false;
    }

    public function canOpenUrl(): bool
    {
        return $this->scope->launcher() !== null;
    }

    public function openUrl(string $url): bool
    {
        // 协议是应用策略，不是平台职责；平台实现保持薄桥。
        if (!self::isHttpUrl($url)) {
            Errors::report('Environment::openUrl 只接受 http(s) 地址：' . $url, Errors::DIAGNOSTIC);

            return false;
        }

        return $this->launcher()?->openUrl($url) ?? false;
    }

    public function installTray(string $tooltip, string $icon = 'app'): bool
    {
        return $this->tray()?->install($tooltip, $icon) ?? false;
    }

    public function removeTray(): void
    {
        // 没装过 / 平台没托盘都是静默无操作（doc：无事发生）
        $this->scope->tray()?->remove();
    }

    public function notify(string $title, string $body, string $icon = 'info'): bool
    {
        $notifier = $this->notifier();
        if ($notifier === null) {
            return false;
        }
        if ($notifier->notify($title, $body, $icon)) {
            return true;
        }
        if (!$this->notifyRejectedReported) {
            $this->notifyRejectedReported = true;
            Errors::report('系统未受理：Environment::notify 返回 false', Errors::DIAGNOSTIC);
        }

        return false;
    }

    public function setTrayMenu(array $items): bool
    {
        $tray = $this->tray();
        if ($tray === null) {
            return false;
        }

        $wire = [];
        $handlers = [];
        foreach ($items as $item) {
            $id = $this->nextTrayMenuId++;
            $wire[] = [
                'id' => $id,
                'label' => $item->labelValue(),
                'enabled' => $item->enabledValue(),
                'checked' => $item->checkedValue(),
                'separator' => $item->separatorValue(),
            ];
            $handlers[$id] = $item->handlerValue();
        }

        // 失败时菜单没变 ⇒ 回调表也不动（否则壳里还是旧菜单、回灌 id 落到新闭包上）
        if (!$tray->setMenu($wire)) {
            if (!$this->trayMenuMissingReported) {
                $this->trayMenuMissingReported = true;
                Errors::report(
                    '本平台托盘不支持右键菜单：Environment::setTrayMenu 返回 false',
                    Errors::DIAGNOSTIC,
                );
            }

            return false;
        }

        $this->scope->setTrayMenuHandlers($handlers);

        return true;
    }

    // ── 窗口 ────────────────────────────────────────────────────────────

    public function supportsWindowDrag(): bool
    {
        return $this->windowDrag !== null;
    }

    public function startWindowDrag(): void
    {
        if ($this->windowDrag !== null) {
            ($this->windowDrag)();
        }
    }

    // ── 内部 ────────────────────────────────────────────────────────────

    private function dialog(): ?\Drift\Platform\Dialog
    {
        $dialog = $this->scope->dialog();

        if ($dialog === null && !$this->dialogMissingReported) {
            $this->dialogMissingReported = true;
            Errors::report(
                '本平台没有对话框实现：Environment::openFile/openFiles/saveFile/alert/confirm 全部返回空值',
                Errors::DIAGNOSTIC,
            );
        }

        return $dialog;
    }

    private function clipboard(): ?\Drift\Platform\Clipboard
    {
        $clipboard = ($this->clipboardProvider)();

        if ($clipboard === null && !$this->clipboardMissingReported) {
            $this->clipboardMissingReported = true;
            Errors::report(
                '本平台没有剪贴板实现：Environment 剪贴板投影返回空值（clipboardText=null / clipboardFormats=[] / setClipboard=false）',
                Errors::DIAGNOSTIC,
            );
        }

        return $clipboard;
    }

    private function launcher(): ?\Drift\Platform\Launcher
    {
        $launcher = $this->scope->launcher();

        if ($launcher === null && !$this->launcherMissingReported) {
            $this->launcherMissingReported = true;
            Errors::report(
                '本平台没有外部地址打开实现：Environment::openUrl 返回 false',
                Errors::DIAGNOSTIC,
            );
        }

        return $launcher;
    }

    private function tray(): ?\Drift\Platform\Tray
    {
        $tray = $this->scope->tray();

        if ($tray === null && !$this->trayMissingReported) {
            $this->trayMissingReported = true;
            Errors::report(
                '本平台没有托盘实现：托盘相关调用返回 false',
                Errors::DIAGNOSTIC,
            );
        }

        return $tray;
    }

    private function notifier(): ?\Drift\Platform\Notifier
    {
        $notifier = $this->scope->notifier();

        if ($notifier === null && !$this->notifierMissingReported) {
            $this->notifierMissingReported = true;
            Errors::report(
                '本平台没有系统通知实现：Environment::notify 返回 false',
                Errors::DIAGNOSTIC,
            );
        }

        return $notifier;
    }

    private static function isHttpUrl(string $url): bool
    {
        // scheme 大小写不敏感（RFC 3986 §3.1）；`http:///x` 这种空主机也要挡住。
        foreach (['http://', 'https://'] as $prefix) {
            if (\strtolower(\substr($url, 0, \strlen($prefix))) !== $prefix) {
                continue;
            }

            $rest = \substr($url, \strlen($prefix));

            return $rest !== '' && !\str_starts_with($rest, '/');
        }

        return false;
    }
}
