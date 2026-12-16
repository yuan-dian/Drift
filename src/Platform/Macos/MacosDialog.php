<?php
declare(strict_types=1);

namespace Drift\Platform\Macos;

use Drift\Platform\Dialog;
use Drift\Platform\DialogFilters;

use function drift_macos_alert;
use function drift_macos_confirm;
use function drift_macos_open_file;
use function drift_macos_open_files;
use function drift_macos_save_file;
use function drift_macos_ui_languages;

/**
 * macOS 对话框端口：同步 `NSOpenPanel` / `NSSavePanel` / `NSAlert`。
 *
 * ★ 用 `runModal` 而不是 sheet：sheet 要窗口生命周期配合且异步；原生模态
 *   内层循环期间框架不跑帧，由 `consumeModalBlockedMs()` 把这段时间剔除。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\Dialog`
 */
final class MacosDialog implements Dialog
{
    private float $blockedMs = 0.0;

    public function __construct(private readonly MacosWindowHost $host)
    {
    }

    /** @internal 只归 MacosPlatform::consumeModalBlockedMs() 汇总 */
    public function consumeModalBlockedMs(): float
    {
        $blocked = $this->blockedMs;
        $this->blockedMs = 0.0;

        return $blocked;
    }

    public function openFile(string $title, array $filters = []): ?string
    {
        $path = $this->modal(fn (): string => drift_macos_open_file(
            $this->owner(),
            $title,
            self::extensions($filters),
            '',
        ));

        return $path === '' ? null : $path;
    }

    public function openFiles(string $title, array $filters = []): array
    {
        $joined = $this->modal(fn (): string => drift_macos_open_files(
            $this->owner(),
            $title,
            self::extensions($filters),
        ));

        return DialogFilters::splitPathList($joined);
    }

    public function saveFile(string $title, string $defaultName = '', array $filters = []): ?string
    {
        $path = $this->modal(fn (): string => drift_macos_save_file(
            $this->owner(),
            $title,
            self::extensions($filters),
            $defaultName,
        ));

        return $path === '' ? null : $path;
    }

    public function alert(string $title, string $body): void
    {
        $labels = self::systemButtonLabels();
        $this->modal(function () use ($title, $body, $labels): void {
            drift_macos_alert($this->owner(), $title, $body, $labels['ok']);
        });
    }

    public function confirm(string $title, string $body): bool
    {
        $labels = self::systemButtonLabels();

        return $this->modal(fn (): bool => drift_macos_confirm(
            $this->owner(),
            $title,
            $body,
            $labels['yes'],
            $labels['no'],
        ));
    }

    /**
     * 系统首选语言 → 原生按钮文案。
     *
     * ★ 平台层拿不到应用 locale（组合根注入的平台不认识应用），而 Win32 的
     *   `MessageBox` 与 GTK 的 zenity 都由系统本地化按钮 —— 这里同样按系统语言选，
     *   别让中文系统上的确认框只出现英文。`zh*` 用中文，其余回落英文默认。
     *
     * @internal 只归 MacosDialog / MacosPlatform::fatalBox() 使用
     * @return array{ok:string, yes:string, no:string}
     */
    public static function systemButtonLabels(): array
    {
        $languages = \function_exists('drift_macos_ui_languages') ? drift_macos_ui_languages() : [];
        $first = \is_array($languages) ? \strtolower((string) ($languages[0] ?? '')) : '';
        if (\str_starts_with($first, 'zh')) {
            return ['ok' => '好', 'yes' => '是', 'no' => '否'];
        }

        return ['ok' => 'OK', 'yes' => 'Yes', 'no' => 'No'];
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function modal(callable $call): mixed
    {
        $startedNs = \hrtime(true);
        try {
            return $call();
        } finally {
            $this->blockedMs += (float) (\hrtime(true) - $startedNs) / 1e6;
        }
    }

    /** 桥收扩展名列表（`\n` 分隔，空串 = 不过滤）；通配解析归 DialogFilters 一处。 */
    private static function extensions(array $filters): string
    {
        return \implode("\n", DialogFilters::extensions(DialogFilters::format($filters)));
    }

    private function owner(): int
    {
        $handle = $this->host->handle();

        return $handle === null ? 0 : $handle;
    }
}
