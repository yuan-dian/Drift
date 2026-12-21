<?php
declare(strict_types=1);

namespace Drift\Platform\Win32;

use Drift\Platform\Dialog;
use Drift\Platform\DialogFilters;
use Drift\Platform\ModalTiming;

use function drift_win_alert;
use function drift_win_confirm;
use function drift_win_open_file;
use function drift_win_open_files;
use function drift_win_save_file;

/**
 * Win32 对话框端口（§5.1 壳服务）—— `Dialog` 的第一个实现（A5-①）。
 *
 * ★★ **四个方法都是模态的**：调用即阻塞，直到用户关掉对话框为止。模态期间
 *   系统跑自己的内层消息循环，框架**一帧都跑不到**（`Application::frame()`
 *   不被调用）⇒ 界面在这段时间不重绘。这是原生对话框的固有语义（文档里
 *   写了两遍，因为是唯一一处"框架明知会卡住还要照做"的地方），不是缺陷；
 *   代价的边界是：**别在动画 / 滚动的回调里调它**。
 *
 * ★ **owner 每次现取**（`$this->host->handle()`）而不是构造时缓存：组合根
 *   完全可能在建窗之前就把端口递出去（`$app->buildRoot()` 先于 `createWindow()`
 *   不是错误），缓存下来的会是 `0`。0 = 没有 owner，`MB_TASKMODAL` 只挡本进程，
 *   弹框会跑到别的程序窗口后面去。
 *
 * ★ **`filterText()` 是纯函数**（不碰桥、不碰 Win32）—— 筛选串的编码是这个类
 *   唯一有分支的逻辑，它必须能被单测（`tests/Unit/Platform/Win32DialogTest.php`）。
 *   C 侧只做"分隔符 → 双 NUL"这一道机械转换，见 `buildFilterWide()`。
 *
 * @internal 平台实现；应用只认 `Drift\Platform\Dialog`
 */
final class Win32Dialog implements Dialog
{
    use ModalTiming;

    public function __construct(private readonly Win32WindowHost $host)
    {
    }

    public function openFile(string $title, array $filters = []): ?string
    {
        $path = $this->modal(
            fn (): string => drift_win_open_file($this->owner(), $title, self::filterText($filters), ''),
        );

        return $path === '' ? null : $path;
    }

    /**
     * 多选。空串 = 取消（与 `openFile()` 同一条"两态"契约）。
     *
     * ★ 壳侧返回的是 `\n` 连接的一串（见 `drift_win_open_files` 的 stub 文档）——
     *   这里只做"拆行 + 丢掉空行"。**不在这里 `array_filter` 去重**：用户真的
     *   可能两次选到同一个文件（第二次选时对话框会保留上次的选择），去重是
     *   **业务**决定，不是端口的。
     */
    public function openFiles(string $title, array $filters = []): array
    {
        $joined = $this->modal(
            fn (): string => drift_win_open_files($this->owner(), $title, self::filterText($filters)),
        );

        return self::splitPathList($joined);
    }

    /**
     * 壳返回的 `\n` 连接串 → 路径表。**空串 ⇒ 空表（取消）**。
     *
     * ★ 纯函数（不碰桥、不碰 Win32）—— 与 `filterText()` 同一个理由：这是本类
     *   唯一有分支的解析逻辑，必须能被单测。壳侧的拼接（`php_drift_win_open_files`）
     *   与本方法是一对，改一边就得改另一边。
     *
     * ★ 只丢空行与行尾 `\r`，**不去重、不排序、不规范化分隔符**：
     *   - 去重会让"用户两次选到同一个文件"变成一次（那是业务决定）；
     *   - 排序会打乱"对话框里的顺序"（用户看到什么顺序就该收到什么顺序）；
     *   - 分隔符规范化（`/` → `\`）是 `Paths` 的事，不是端口的。
     */
    public static function splitPathList(string $joined): array
    {
        return DialogFilters::splitPathList($joined);
    }

    public function saveFile(string $title, string $defaultName = '', array $filters = []): ?string
    {
        $path = $this->modal(
            fn (): string => drift_win_save_file($this->owner(), $title, self::filterText($filters), $defaultName),
        );

        return $path === '' ? null : $path;
    }

    public function alert(string $title, string $body): void
    {
        $this->modal(function () use ($title, $body): void {
            drift_win_alert($this->owner(), $title, $body);
        });
    }

    public function confirm(string $title, string $body): bool
    {
        return $this->modal(fn (): bool => drift_win_confirm($this->owner(), $title, $body));
    }

    /** 当前主窗口句柄；未建窗 ⇒ `0`（"没有 owner"，不是错误） */
    private function owner(): int
    {
        $handle = $this->host->handle();

        return $handle === null ? 0 : $handle;
    }

    /**
     * 筛选列表 → 桥的中间形态：**每行 `显示名\t通配符`，行间 `\n`**。
     *
     * ★ 为什么不是直接拼双 NUL：NUL 穿过 ABI 之后在调试器里全是一样的点，
     *   出了错看不出来；`\t` / `\n` 可读、可断言，双 NUL 由 C 侧最后一步拼。
     *
     * ★ **坏项跳过而不是 Fatal**：筛选表是文案，为它中止整个应用与 §1.2 的
     *   中止序列不成比例（少一条筛选，用户还能选"所有文件"）。
     *
     * ★ **空表 ⇒ 一行"所有文件"**：`lpstrFilter = NULL` 时 Win32 对话框
     *   **不显示筛选行**，用户会以为对话框坏了。兜底文案住 PHP 侧，
     *   C 侧不放中文字面量（用户可见文案统一从 PHP 传入）。
     *
     * @param array<array-key, mixed> $filters
     */
    public static function filterText(array $filters): string
    {
        return DialogFilters::format($filters);
    }
}
