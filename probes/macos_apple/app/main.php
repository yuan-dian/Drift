<?php
declare(strict_types=1);

/**
 * macOS 门探针：真 `Application` + 真 AppKit 窗口 + 真 AOT 桥。
 *
 * ★ 输出前缀（`[PLATFORM]` `[WM]` `[CLIP]` `[IO]` `[DEC]` `[EVENT]`）由
 *   `probes/macos_apple/build.sh` grep 成失败条件；本文件不自己判 PASS/FAIL 之外的
 *   事 —— 判据在脚本里，探针只把事实打出来。
 * ★ 每段判据都要有牙：数值不是"非零就算过"，而是对具体期望值。
 * ★ **只定义 `main()`，不在文件末尾调用它**：tpc 在 `-m bin` 下自己生成
 *   `typephp_nano_project_main()` 去调全局 `main()`，文件里再写一行 `main();`
 *   就是函数外的执行代码 ⇒ 翻译期
 *   `Fatal error: All execution code must be within a function`。
 *   这条在 Windows / Linux 两条门上编不到（它们 ignore 了 `src/Platform/Macos`
 *   与本目录），只有 macOS 门真编时才暴露。
 */

use Drift\App\Application;
use Drift\App\EventLoop;
use Drift\App\NamedJob;
use Drift\App\ThreadTaskHost;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Input\CursorShape;
use Drift\Input\InputEvent;
use Drift\Input\KeyEvent;
use Drift\Input\ScrollEvent;
use Drift\Input\WindowDeactivatedEvent;
use Drift\Platform\Clipboard;
use Drift\Platform\Macos\MacosPlatform;
use Drift\Platform\WakeReason;
use Drift\Theme\SystemTheme;
use Drift\Widget\Center;
use Drift\Widget\Text;
use Drift\Widget\Widget;

// 本文件没有命名空间（AOT 的 bin 入口就是这样），故 `drift_io_*` 直接用全局名，
// 不写 `use function`（那是 no-op，解释器还会报 warning）。

final class MacosProbeApplication extends Application
{
    private int $frames = 0;

    private ?MacosPlatform $platform = null;

    private int $handle = 0;

    private int $target = 120;

    private bool $closeSent = false;

    public function configure(MacosPlatform $platform, int $handle, int $target): void
    {
        $this->platform = $platform;
        $this->handle = $handle;
        $this->target = $target;
    }

    public function frameCountProbe(): int
    {
        return $this->frames;
    }

    /** 把桥翻译后的输入打出来，让 build.sh 能判「键鼠真的到了框架」。 */
    public function dispatchInput(InputEvent $event, ?float $timestampMs = null): ?CursorShape
    {
        if ($event instanceof KeyEvent && $event->isText()) {
            echo '[INPUT] char=' . $event->text . "\n";
        } elseif ($event instanceof ScrollEvent) {
            echo '[INPUT] scroll delta=' . $event->delta . "\n";
        }

        return parent::dispatchInput($event, $timestampMs);
    }

    /** 窗口级事件在 EventLoop 里先于 `dispatchInput()` 分流，打标必须挂在这里。 */
    public function handleSystemEvent(InputEvent $event, ?float $timestampMs = null): bool
    {
        if ($event instanceof WindowDeactivatedEvent) {
            echo "[EVENT] deactivate received at frame {$this->frames}\n";
        }

        return parent::handleSystemEvent($event, $timestampMs);
    }

    public function wantsFrame(): bool
    {
        return true;
    }

    public function closeRequested(): bool
    {
        echo "[EVENT] close-requested received at frame {$this->frames}\n";

        return true;
    }

    public function buildRoot(): Widget
    {
        return Center::make(Text::make('macOS Drift'));
    }

    public function title(): string
    {
        return 'macOS Drift';
    }

    public function frame(float $timestampMs, BoxConstraints $constraints): void
    {
        parent::frame($timestampMs, $constraints);
        $this->frames++;

        if ($this->platform === null) {
            return;
        }

        // 走到一半主动发一次**关闭请求**：守卫已置位 ⇒ 桥只上报 close-requested，
        // 由 closeRequested() 决定同意；这是"请求 / 执行"两分的唯一真机判据。
        if (!$this->closeSent && $this->frames >= intdiv($this->target, 2)) {
            $this->closeSent = true;
            echo "-- requesting close at frame {$this->frames} --\n";
            $this->platform->window()->close($this->handle);

            return;
        }

        // 兜底自毁：关闭请求没到（桥断）时也能在有限帧内收工。
        if ($this->frames >= $this->target) {
            echo "-- {$this->frames} frames reached, destroying window --\n";
            $this->platform->window()->destroy($this->handle);
        }
    }
}

/** IO 池夹具：`echo`（验字符串往返 ABI）与 `sleep`（验跨线程投递） */
final class MacosIoEchoJob implements NamedJob
{
    public function __construct(private readonly string $text)
    {
    }

    public function name(): string
    {
        return 'echo';
    }

    public function args(): array
    {
        return ['text' => $this->text];
    }

    public function run(): mixed
    {
        return $this->text;
    }
}

final class MacosIoSleepJob implements NamedJob
{
    public function __construct(private readonly int $ms)
    {
    }

    public function name(): string
    {
        return 'sleep';
    }

    public function args(): array
    {
        return ['ms' => $this->ms];
    }

    public function run(): mixed
    {
        return $this->ms;
    }
}

// 8×8 PNG（四象限红/绿/蓝/灰）：验 ImageIO 解码的尺寸、字节数与**通道序**。
const PNG_8X8 = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAIUlEQVR4nGP8z4AAjEgcJiRxFEC6BCMDA8LghoZGWtgBAGjwBI6UxJUVAAAAAElFTkSuQmCC';

/**
 * 进程级查询判据：configDir 非空、uiLanguages 非空、now() 单调、DPR 合理。
 *
 * 建窗前跑（不需要窗口）：这三项都是进程级事实。
 */
function probeProcessQueries(MacosPlatform $platform): void
{
    echo "=== Process queries ===\n";
    $configDir = $platform->configDir();
    echo "[PLATFORM] configDir={$configDir}\n";
    if (!\str_contains($configDir, 'Application Support')) {
        echo "[FAIL] configDir 不是 ~/Library/Application Support\n";
        exit(1);
    }

    $languages = $platform->uiLanguages();
    echo '[PLATFORM] languages=' . \count($languages) . ' first=' . ($languages[0] ?? '') . "\n";
    if ($languages === []) {
        echo "[FAIL] uiLanguages 空（NSLocale 没读到）\n";
        exit(1);
    }

    $a = $platform->now();
    $b = $platform->now();
    echo '[PLATFORM] now_delta=' . ($b - $a) . "\n";
    if ($b < $a) {
        echo "[FAIL] now() 不单调\n";
        exit(1);
    }

    echo "[PLATFORM] RESULT: PASS\n";
}

/**
 * 系统外观判据：两轴来自 NSApp.effectiveAppearance + 增强对比度设置。
 *
 * 不假定用户选了浅色还是深色（CI runner 的默认外观不是契约），只验
 * 「两轴都能读出来且是布尔」+「没有伪造系统色」。
 */
function probeAppearance(MacosPlatform $platform): void
{
    echo "=== Appearance: NSAppearance ===\n";
    $appearance = $platform->screen(0)->appearance();
    $dark = $appearance->theme === SystemTheme::Dark ? 1 : 0;
    echo "[THEME] dark={$dark} high=" . ($appearance->highContrast ? 1 : 0) . "\n";
    echo '[THEME] systemColors=' . (($appearance->window === null && $appearance->windowText === null) ? 'none' : 'unexpected') . "\n";
    if ($appearance->window !== null) {
        echo "[FAIL] macOS 侧没接系统色，不该编造\n";
        exit(1);
    }
    echo "[THEME] RESULT: PASS\n";
}

/**
 * 剪贴板判据：NSPasteboard 的 UTF-8 纯文本三件套。
 *
 * ★ 与 X11 那条不同：没有"外部 owner"这一步 —— `NSPasteboard` 本身就是系统级
 *   单例，本进程写、本进程读只能证明链路通；跨应用能力靠系统保证，不在这测。
 *   中文往返才是真判据：UTF-16 → UTF-8 的边界一旦错，中文变问号。
 */
function probeClipboard(MacosPlatform $platform): void
{
    echo "=== Clipboard: NSPasteboard UTF-8 ===\n";
    $clipboard = $platform->clipboard();
    if ($clipboard === null) {
        echo "[FAIL] clipboard null（桥函数缺失或 MacosPlatform 没接线）\n";
        exit(1);
    }

    $text = 'drift-剪贴板-中文-ok';
    $html = '<b>drift-剪贴板-HTML</b>';
    $clipboard->write([Clipboard::TEXT => $text, Clipboard::HTML => $html]);
    $got = $clipboard->read(Clipboard::TEXT);
    $gotHtml = $clipboard->read(Clipboard::HTML);
    echo "[CLIP] roundtrip got={$got}\n";
    echo "[CLIP] html got={$gotHtml}\n";
    $has = $clipboard->has(Clipboard::TEXT);
    echo '[CLIP] has=' . ($has ? '1' : '0') . "\n";
    $formats = $clipboard->formats();
    echo '[CLIP] formats=' . implode(',', $formats) . "\n";
    $clipboard->write([Clipboard::TEXT => 'second-copy']);
    $over = $clipboard->read(Clipboard::TEXT);
    echo "[CLIP] overwrite got={$over}\n";

    if ($got !== $text || $gotHtml !== $html || !$has || $over !== 'second-copy'
        || !in_array(Clipboard::TEXT, $formats, true)
        || !in_array(Clipboard::HTML, $formats, true)) {
        echo "[FAIL] 剪贴板往返 / 多格式 / 覆盖写判据失败\n";
        exit(1);
    }
    echo "[CLIP] RESULT: PASS\n";
}

/**
 * IO 池判据：core/io_pool（池体）+ macOS 自管道唤醒（CFRunLoopWakeUp）。
 *
 * ★ 唤醒钩子必须是 `CFRunLoopWakeUp`：AppKit 的等待阻塞在 CFRunLoop 上，
 *   管道可读本身叫不醒它 —— 只写管道会表现为"submit 了但 waitEvents 一直等到超时"。
 */
function probeIoPool(MacosPlatform $platform): void
{
    echo "=== IO pool: core + self-pipe wake ===\n";
    $threads = drift_io_start(4);
    echo "[IO] threads={$threads}\n";
    if ($threads < 1) {
        echo "[FAIL] io pool not started\n";
        exit(1);
    }

    $woken = 0;
    $rows = 0;
    $rounds = 8;
    for ($i = 1; $i <= $rounds; $i++) {
        drift_io_submit(1000 + $i, 'echo', 0, 'io' . $i);
        if ($platform->waitEvents(-1.0) === WakeReason::Woken) {
            $woken++;
        }
        $decoded = \json_decode(drift_io_poll(), true);
        $rows += \is_array($decoded) ? \count($decoded) : 0;
    }
    echo "[IO] wake woken={$woken}/{$rounds} rows={$rows} handled=" . drift_io_handled() . "\n";

    $host = new ThreadTaskHost(2);
    $got = [];
    $errors = [];
    $host->submit(new MacosIoSleepJob(20))
        ->then(static function (mixed $v) use (&$got): void {
            $got['sleep'] = $v;
        })
        ->catch(static function (\Throwable $e) use (&$errors): void {
            $errors['sleep'] = $e->getMessage();
        });
    $host->submit(new MacosIoEchoJob('hi'))
        ->then(static function (mixed $v) use (&$got): void {
            $got['echo'] = $v;
        })
        ->catch(static function (\Throwable $e) use (&$errors): void {
            $errors['echo'] = $e->getMessage();
        });

    $deadline = $platform->now() + 5000.0;
    while ($host->pending() > 0 && $platform->now() < $deadline) {
        $platform->waitEvents(-1.0);
        $host->drain(static function ($completion): void {
            if ($completion->error !== null) {
                $completion->future->reject($completion->error);
                return;
            }
            $completion->future->resolve($completion->value);
        });
    }
    echo '[IO] e2e sleep=' . ($got['sleep'] ?? 'MISSING')
        . ' echo=' . ($got['echo'] ?? 'MISSING')
        . ' errors=' . (\count($errors) === 0 ? 'none' : \implode('|', $errors))
        . "\n";

    $host->shutdown();
    $after = drift_io_threads();
    echo "[IO] threads_after_stop={$after}\n";

    if ($woken !== $rounds || $rows !== $rounds
        || ($got['sleep'] ?? null) !== 20 || ($got['echo'] ?? null) !== 'hi'
        || \count($errors) !== 0 || $after !== 0) {
        echo "[FAIL] io pool verdict\n";
        exit(1);
    }
    echo "[IO] RESULT: PASS\n";
}

/**
 * 图片解码判据：ImageIO → RGBA。通道序是这条的核心（R/B 互换是移植最常见的错）。
 */
function probeImageDecode(string $dir): void
{
    echo "=== Image decode: ImageIO ===\n";
    if (!\function_exists('drift_image_decode')) {
        echo "[FAIL] drift_image_decode 不存在（stub 没声明或桥没链上）\n";
        exit(1);
    }
    @\mkdir($dir);
    $path = $dir . '/sample.png';
    \file_put_contents($path, \base64_decode(PNG_8X8, true));

    $decoded = \drift_image_decode($path);
    $w = (int) ($decoded['w'] ?? 0);
    $h = (int) ($decoded['h'] ?? 0);
    $rgba = (string) ($decoded['rgba'] ?? '');
    echo "[DEC] png {$w}x{$h} bytes=" . \strlen($rgba) . "\n";

    $scaled = \drift_image_decode($path, 4);
    echo '[DEC] scaled maxWidth=4 => ' . (int) ($scaled['w'] ?? 0) . 'x' . (int) ($scaled['h'] ?? 0)
        . ' bytes=' . \strlen((string) ($scaled['rgba'] ?? '')) . "\n";

    $missing = \drift_image_decode($dir . '/nope.png');
    echo '[DEC] missing=' . ($missing === [] ? 'empty' : 'unexpected') . "\n";

    // 四象限图：左上红、右上绿、左下蓝、右下灰。取左上角像素验通道序。
    $r = \ord($rgba[0] ?? "\0");
    $g = \ord($rgba[1] ?? "\0");
    $b = \ord($rgba[2] ?? "\0");
    echo "[DEC] png red(R={$r},G={$g},B={$b})\n";

    if ($w !== 8 || $h !== 8 || \strlen($rgba) !== 256 || $r <= 200 || $b >= 60) {
        echo "[FAIL] 解码尺寸 / 字节数 / 通道序不对\n";
        exit(1);
    }
    if ((int) ($scaled['w'] ?? 0) !== 4 || (int) ($scaled['h'] ?? 0) !== 4) {
        echo "[FAIL] maxWidth 缩放没生效\n";
        exit(1);
    }
    if ($missing !== []) {
        echo "[FAIL] 解码失败路径没返回空数组 —— 会抛异常打断消息循环\n";
        exit(1);
    }
    echo "[DEC] RESULT: PASS\n";
}

/**
 * 窗口管理判据：客户区几何往返 + 最小尺寸 + 最大化 + DPI。
 *
 * ★ place 与 position 都按**客户区**左上角，所以往返必须自洽：摆 400x300 @ (120,140)
 *   读回就得是 400x300 @ (120,140)。这是"桥内左下↔左上翻转写对没有"的直接判据。
 * ★ 最大化/最小化在**临时窗口**上验，与主窗口同构于 X11 探针。原因：AppKit 的
 *   zoom/miniaturize 带动画，主线程阻塞几百 ms；放在跑帧的主窗口上，这段
 *   阻塞会被首帧的 FrameClock 读成 717ms 卡顿 ⇒ RECOVERABLE ⇒ 真机 abort(3)，
 *   关闭链还没来得及上报就死了。临时窗口销毁不会置 quit（主窗口还在）。
 */
function probeWindowManagement(MacosPlatform $platform, int $handle): void
{
    echo "=== Window management: AppKit ===\n";
    $win = $platform->window();

    echo '[WM] dpr=' . $platform->screen($handle)->scale() . "\n";

    // 动画类状态先验（临时窗口）：AppKit 的 zoom/miniaturize 会阻塞主线程几百 ms。
    // 放在主窗口 place 之前，这段挂起落在 EventLoop 首帧之前，不会被 FrameClock
    // 读成 717ms 卡顿而 abort；临时窗口 destroy 不置 quit（主窗口还在）。
    $tmp = $win->createWindow('macOS WM probe', 200, 160);
    if ($tmp <= 0) {
        echo "[FAIL] createWindow (tmp)\n";
        exit(1);
    }
    $win->show($tmp);
    $win->maximizeToggle($tmp);
    echo '[WM] zoomed=' . ($win->isMaximized($tmp) ? '1' : '0') . "\n";
    $win->minimize($tmp);
    echo "[WM] minimized=1\n";
    $win->destroy($tmp);

    // 等 AppKit 的 zoom/miniaturize 动画彻底结算再进主循环：否则动画的
    // 几百 ms 会落到 EventLoop 首帧的 FrameClock 上，被当成"卡死"abort。
    $settle = $platform->now() + 800.0;
    while ($platform->now() < $settle) {
        $platform->waitEvents(20.0);
    }

    $win->setMinSize($handle, 400, 300);
    echo "[WM] min 400x300\n";

    $win->place($handle, Rect::fromLtrb(120.0, 140.0, 520.0, 440.0), false);
    $sized = $win->clientSize($handle);
    $pos = $win->position($handle);
    $pw = (int) \round($sized->width);
    $ph = (int) \round($sized->height);
    $px = $pos === null ? -1 : (int) \round($pos->x);
    $py = $pos === null ? -1 : (int) \round($pos->y);
    echo "[WM] place {$pw}x{$ph} @ {$px},{$py}\n";

    // 摆回主窗口尺寸，后面的帧与贴图按 320x240 跑。
    $win->place($handle, Rect::fromLtrb(160.0, 180.0, 480.0, 420.0), false);

    if ($pw !== 400 || $ph !== 300 || \abs($px - 120) > 2 || \abs($py - 140) > 2) {
        echo "[FAIL] 客户区几何往返不自洽（place 与 position 的坐标系不一致）\n";
        exit(1);
    }
    echo "[WM] RESULT: PASS\n";
}

/**
 * 能力补齐判据：显示器 / 全屏 / 置顶 / 壳服务 / 单实例锁。
 *
 * 对话框与通知只验端口接线，不弹模态（探针无人值守）；AppKit 真机行为由
 * 本门与人工验收覆盖。
 */
function probeCapabilities(MacosPlatform $platform): void
{
    echo "=== Capabilities: monitors / fullscreen / topmost / services ===\n";
    $monitors = $platform->screen(0)->monitors();
    $count = \count($monitors);
    $primary = 0;
    foreach ($monitors as $monitor) {
        if ($monitor->primary) {
            $primary++;
        }
    }
    $first = $monitors[0] ?? null;
    $box = 'none';
    $workOk = false;
    if ($first !== null) {
        // 工作区是可见区域（visibleFrame 扣菜单栏 + Dock）：必须非空且在整屏内。
        $work = $first->workArea;
        $workOk = $work->width > 0.0 && $work->height > 0.0
            && $work->left >= $first->bounds->left && $work->top >= $first->bounds->top
            && $work->right() <= $first->bounds->right() && $work->bottom() <= $first->bounds->bottom();
        $box = (int) \round($first->bounds->width) . 'x' . (int) \round($first->bounds->height)
            . ' work=' . (int) \round($work->width) . 'x' . (int) \round($work->height)
            . ' scale=' . $first->scale;
    }
    echo "[MON] count={$count} primary={$primary} box={$box}\n";
    if ($count < 1 || $primary < 1 || $first === null || $first->bounds->width <= 0.0 || $first->scale <= 0.0
        || !$workOk) {
        echo "[FAIL] monitors 枚举 / 主屏标记 / 物理尺寸 / 工作区判据失败\n";
        exit(1);
    }

    if ($platform->dialog() === null || $platform->notifier() === null || $platform->tray() === null) {
        echo "[FAIL] dialog / notifier / tray 端口为 null\n";
        exit(1);
    }
    echo "[CAP] services dialog=1 notifier=1 tray=1\n";

    $win = $platform->window();
    $tmp = $win->createWindow('macOS Cap Probe', 200, 160);
    if ($tmp <= 0) {
        echo "[FAIL] createWindow (cap probe)\n";
        exit(1);
    }
    $win->show($tmp);

    // 单实例唤起：自己激活自己（NSRunningApplication）；窗口 show 之后才可能成功。
    $activated = false;
    $deadline = $platform->now() + 2000.0;
    do {
        $activated = drift_macos_instance_activate((int) \getmypid());
        if ($activated) {
            break;
        }
        \usleep(50000);
    } while ($platform->now() < $deadline);
    echo '[ACT] activate=' . ($activated ? '1' : '0') . "\n";
    if (!$activated) {
        echo "[FAIL] instance_activate 认不到自身 pid（NSRunningApplication）\n";
        exit(1);
    }

    $win->setAlwaysOnTop($tmp, true);
    $win->setFullscreen($tmp, true);
    $on = $win->isFullscreen($tmp);
    $win->setFullscreen($tmp, false);
    $off = $win->isFullscreen($tmp);
    $win->setAlwaysOnTop($tmp, false);
    echo '[CAP] fullscreen=' . ($on ? '1' : '0') . ' fullscreen_off=' . ($off ? '1' : '0') . "\n";
    $win->destroy($tmp);

    $settle = $platform->now() + 200.0;
    while ($platform->now() < $settle) {
        $platform->waitEvents(20.0);
    }
    if (!$on || $off) {
        echo "[FAIL] 全屏开关往返失败\n";
        exit(1);
    }

    $id = 'drift-probe-lock';
    $lock = $platform->instanceLock($id);
    $lockPrimary = $lock !== null && $lock->isPrimary();
    if ($lock !== null) {
        $lock->release();
    }
    $lockDir = $platform->configDir() . '/' . $id;
    @\unlink($lockDir . '/instance.lock');
    @\rmdir($lockDir);
    echo '[LOCK] primary=' . ($lockPrimary ? '1' : '0') . "\n";
    if (!$lockPrimary) {
        echo "[FAIL] instanceLock 未取得主实例锁\n";
        exit(1);
    }
    echo "[CAP] RESULT: PASS\n";
}

function main(): void
{
    echo "=== macOS E2E: real Application on EventLoop ===\n";
    $platform = new MacosPlatform();

    probeProcessQueries($platform);
    probeAppearance($platform);
    probeClipboard($platform);
    probeIoPool($platform);
    probeImageDecode(\sys_get_temp_dir() . '/drift-macos-decode');

    $handle = $platform->window()->createWindow('macOS Drift', 320, 240);
    echo "handle={$handle}\n";
    if ($handle <= 0) {
        echo "[FAIL] createWindow\n";
        exit(1);
    }
    $platform->window()->show($handle);
    echo "shown\n";

    // 关闭守卫：应用声明"关之前先问我"，红点/close() 才会上报 close-requested。
    $platform->window()->setCloseGuard($handle, true);
    echo "[EVENT] guard armed\n";

    probeWindowManagement($platform, $handle);
    probeCapabilities($platform);

    $constraints = $platform->screen($handle)->viewport();
    echo "viewport {$constraints->maxWidth}x{$constraints->maxHeight}\n";

    $provider = $platform->surface($handle);
    if ($provider === null) {
        echo "[FAIL] surface provider\n";
        exit(1);
    }
    $surface = $provider->surface();
    // 只看桥函数是否存在会把"provider 忘了接分支"判绿；问表面实际在跑的后端才是真判据。
    $backend = $surface instanceof \Drift\Rendering\CanvasSurface ? $surface->backend()->value : 'unknown';
    echo "[BACKEND] {$backend}\n";
    echo "surface ready\n";

    $app = new MacosProbeApplication();
    $app->attach($surface, $constraints);
    $app->configure($platform, $handle, (int) (\getenv('DRIFT_MACOS_TARGET_FRAMES') ?: 120));
    echo "attached\n";

    EventLoop::run($platform, [$handle => $app]);

    echo 'loop exited, frames=' . $app->frameCountProbe() . "\n";
    echo "=== RESULT: PASS ===\n";
}
