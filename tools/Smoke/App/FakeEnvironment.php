<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\App;

use Drift\Widget\Element;
use Drift\Widget\Environment;
use Drift\Widget\Modal;
use Drift\Widget\Snackbar;
use Drift\Widget\Widget;

/**
 * `Environment` 的**记录型**替身：每一条能力都留下可断言的痕迹。
 *
 * ★ 端口方法转发给 {@see FakeDialog}，而不是另写一份返回值表 —— 「取消」与
 *   「选了文件」是两条分支，用例要先设 `nextPath` 再点按钮；分成两套夹具会让
 *   "我设的是哪个"变成问题。
 * ★ 定时器是**手动交付**（`run($i)`）：测试里不能有自己转起来的东西，否则
 *   轮询节奏的断言变成"恰好在这一帧跑到了"。
 * ★ 空实现不抛异常：抛了就没法测"平台缺端口时业务怎么退化"。
 *
 * @internal 测试 / 冒烟夹具
 */
final class FakeEnvironment implements Environment
{
    /** @var list<array{0: int, 1: \Closure}> 按排期顺序（`run()` 交付） */
    public array $ticks = [];

    /** @var list<Snackbar> */
    public array $notified = [];

    /** @var list<Modal> */
    public array $modals = [];

    /** @var list<array{0: Widget, 1: ?Element, 2: ?float, 3: ?float}> */
    public array $menus = [];

    /** @var list<string> 被撤掉的定时器 id */
    public array $cancelled = [];

    public string $clipboard = '';

    /** @var array<string, string> 非纯文本格式（`text/html` 等；`clipboard` 是纯文本镜像） */
    public array $clipboardFormats = [];

    /** `text/plain` 是否**存在**（内容可为空串；直接赋值 `$clipboard = 'x'` 仍按非空视作存在） */
    private bool $textPresent = false;

    /** @var list<string> 交给系统的地址 */
    public array $openedUrls = [];

    public bool $urlSupported = true;

    public bool $urlResult = true;

    /** @var list<array{0: string, 1: string}> `[tooltip, icon]` */
    public array $trayInstalls = [];

    public int $trayRemovals = 0;

    public bool $trayResult = true;

    /** @var list<list<\Drift\Widget\TrayMenuItem>> 每次 `setTrayMenu()` 的快照（按下标对应回调） */
    public array $trayMenus = [];

    public bool $trayMenuResult = true;

    /** @var list<array{0: string, 1: string, 2: string}> `[title, body, icon]` */
    public array $notifications = [];

    public bool $notifyResult = true;

    /** 无边框窗：`true` ⇒ 顶条画自绘按钮。默认 `false`（有原生标题栏） */
    public bool $windowDragSupported = false;

    public int $windowDragStarts = 0;

    public function __construct(public readonly FakeDialog $dialog = new FakeDialog())
    {
    }

    // ── 浮层 ────────────────────────────────────────────────────────────

    public function showSnackbar(Snackbar $snackbar): void
    {
        $this->notified[] = $snackbar;
    }

    public function dismissSnackbar(): void
    {
        $this->notified = [];
    }

    public function showModal(Modal $modal): void
    {
        $this->modals[] = $modal;
    }

    public function closeModal(): void
    {
        $this->modals = [];
    }

    public function showMenu(
        Widget $panel,
        ?Element $anchor = null,
        ?float $atX = null,
        ?float $atY = null,
    ): void {
        $this->menus[] = [$panel, $anchor, $atX, $atY];
    }

    public function closeMenu(): void
    {
        $this->menus = [];
    }

    // ── 定时器 ──────────────────────────────────────────────────────────

    public function after(int $milliseconds, \Closure $callback): int
    {
        $this->ticks[] = [$milliseconds, $callback];

        return \count($this->ticks);
    }

    public function cancelAfter(int $id): void
    {
        $this->cancelled[] = (string) $id;
    }

    public function count(): int
    {
        return \count($this->ticks);
    }

    /** 交付第 `$index` 拍（真实世界由本窗帧泵在到点时交付） */
    public function run(int $index): void
    {
        if (!isset($this->ticks[$index])) {
            throw new \RuntimeException('没有第 ' . $index . ' 拍可跑 —— 排期本身就没发生');
        }

        ($this->ticks[$index][1])();
    }

    // ── 平台端口 ────────────────────────────────────────────────────────

    public function openFile(string $title, array $filters = []): ?string
    {
        return $this->dialog->openFile($title, $filters);
    }

    public function openFiles(string $title, array $filters = []): array
    {
        return $this->dialog->openFiles($title, $filters);
    }

    public function saveFile(string $title, string $defaultName = '', array $filters = []): ?string
    {
        return $this->dialog->saveFile($title, $defaultName, $filters);
    }

    public function alert(string $title, string $body): void
    {
        $this->dialog->alert($title, $body);
    }

    public function confirm(string $title, string $body): bool
    {
        return $this->dialog->confirm($title, $body);
    }

    public function clipboardText(): ?string
    {
        return $this->clipboard === '' && !$this->textPresent ? null : $this->clipboard;
    }

    public function setClipboardText(string $text): void
    {
        $this->clipboard = $text;
        $this->clipboardFormats = [];
        $this->textPresent = true;
    }

    public function hasClipboardText(): bool
    {
        return $this->textPresent || $this->clipboard !== '';
    }

    public function clipboardFormats(): array
    {
        $out = [];
        if ($this->textPresent || $this->clipboard !== '') {
            $out[] = \Drift\Platform\Clipboard::TEXT;
        }
        foreach ($this->clipboardFormats as $mime => $body) {
            if (\is_string($mime) && \is_string($body)) {
                $out[] = $mime;
            }
        }

        return $out;
    }

    public function clipboardRead(string $format): ?string
    {
        $mime = \strtolower($format);
        if ($mime === \Drift\Platform\Clipboard::TEXT) {
            return $this->clipboardText();
        }

        return \array_key_exists($mime, $this->clipboardFormats) ? $this->clipboardFormats[$mime] : null;
    }

    public function setClipboard(array $formats): bool
    {
        $text = '';
        $extra = [];
        $wrote = false;
        $textWritten = false;
        foreach ($formats as $mime => $body) {
            if (!\is_string($mime) || !\is_string($body)) {
                continue;
            }
            $normalized = \strtolower($mime);
            if ($normalized === \Drift\Platform\Clipboard::TEXT) {
                $text = $body;
                $textWritten = true;
            } else {
                $extra[$normalized] = $body;
            }
            $wrote = true;
        }
        if (!$wrote) {
            return false;
        }
        $this->clipboard = $text;
        $this->clipboardFormats = $extra;
        $this->textPresent = $textWritten;

        return true;
    }

    public function canOpenUrl(): bool
    {
        return $this->urlSupported;
    }

    public function openUrl(string $url): bool
    {
        $this->openedUrls[] = $url;

        return $this->urlResult;
    }

    public function installTray(string $tooltip, string $icon = 'app'): bool
    {
        $this->trayInstalls[] = [$tooltip, $icon];

        return $this->trayResult;
    }

    public function removeTray(): void
    {
        $this->trayRemovals++;
    }

    public function notify(string $title, string $body, string $icon = 'info'): bool
    {
        $this->notifications[] = [$title, $body, $icon];

        return $this->notifyResult;
    }

    public function setTrayMenu(array $items): bool
    {
        $this->trayMenus[] = $items;

        return $this->trayMenuResult;
    }

    // ── 窗口 ────────────────────────────────────────────────────────────

    public function supportsWindowDrag(): bool
    {
        return $this->windowDragSupported;
    }

    public function startWindowDrag(): void
    {
        $this->windowDragStarts++;
    }
}
