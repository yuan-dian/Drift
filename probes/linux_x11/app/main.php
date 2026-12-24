<?php
declare(strict_types=1);

use Drift\App\Application;
use Drift\App\EventLoop;
use Drift\App\Job;
use Drift\App\NamedJob;
use Drift\App\ThreadTaskHost;
use Drift\Geometry\Axis;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Rect;
use Drift\Input\CursorShape;
use Drift\Input\InputEvent;
use Drift\Input\KeyEvent;
use Drift\Input\ScrollEvent;
use Drift\Input\WindowDeactivatedEvent;
use Drift\Platform\Clipboard;
use Drift\Platform\WakeReason;
use Drift\Platform\X11\X11Platform;
use Drift\Theme\SystemTheme;
use Drift\Widget\Center;
use Drift\Widget\Text;
use Drift\Widget\Widget;

use function drift_io_handled;
use function drift_io_poll;
use function drift_io_start;
use function drift_io_stop;
use function drift_io_submit;
use function drift_io_threads;
use function drift_x11_now_ms;
use function drift_x11_window_state;

final class X11ProbeApplication extends Application
{
    private int $frames = 0;
    private ?X11Platform $platform = null;
    private int $handle = 0;
    private int $target = 600;

    public function configure(X11Platform $platform, int $handle, int $target): void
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
            echo '[INPUT] scroll delta=' . $event->delta . ' axis='
                . ($event->axis === Axis::Horizontal ? 'horizontal' : 'vertical') . "\n";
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
        return Center::make(Text::make('X11 Drift'));
    }

    public function title(): string
    {
        return 'X11 Drift';
    }

    public function frame(float $timestampMs, BoxConstraints $constraints): void
    {
        parent::frame($timestampMs, $constraints);
        $this->frames++;
        if ($this->frames % 60 === 0) {
            echo "[HEARTBEAT] frame={$this->frames}\n";
        }

        // 兜底自毁：注入失败时也能 10 秒内收工，脚本靠事件输出判 FAIL。
        if ($this->frames === $this->target && $this->platform !== null) {
            echo "-- {$this->frames} frames reached, destroying window --\n";
            $this->platform->window()->destroy($this->handle);
        }
    }
}

/** IO 池夹具：`echo`（验字符串往返 ABI）与 `sleep`（验跨线程投递） */
final class IoEchoJob implements NamedJob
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

final class IoSleepJob implements NamedJob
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

// 解码测试图（8×8，四象限红/绿/蓝/灰），base64 内嵌避免新增二进制 fixture。
// PNG/WebP 无损 ⇒ 通道序判据用它们；JPEG 有损 ⇒ 只验尺寸/长度与"红象限 R≫B"。
const PNG_8X8 = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAIUlEQVR4nGP8z4AAjEgcJiRxFEC6BCMDA8LghoZGWtgBAGjwBI6UxJUVAAAAAElFTkSuQmCC';
const WEBP_8X8 = 'UklGRjoAAABXRUJQVlA4TC4AAAAvB8ABAB8gECA4d25DQFB03XICAYJz5+Y/8MlRgYK2bZiSLMmSfBuIiP6H+OEP';
const JPG_8X8 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/2wBDAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQH/wAARCAAIAAgDAREAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD8/f8AgmL8ff8AhKf+F3f8Un9h+w/8K1/5jv2rzftX/Cff9Qa32bPs/wDt7t/8O35j9ph+wz/4ly/4gp/x1F/rl/rl/wARI/5sn/q9/Z3+r3+oX/V3M8+ufXP7c/6hfq/1X/l/7f8Acz+2C8Sv+K0f/Eu//CL/AMS2f8S2f8Rb/wCZl/xGL/XT/iMX/EMv+oDws/1c/wBXP+IWf9T3+1/7d/5lf9l/8KP/2Q==';

/**
 * 图片解码 P0 判据：drift_image_decode（Skia codec）解 PNG/JPEG/WebP。
 *
 * 放在建窗前（headless，无需 X/渲染）—— 解码是纯数据路径。输出 `[DEC]`，
 * build.sh grep 成失败条件。四象限已知色验通道序（R/B 互换会让判据红）。
 */
function probeImageDecode(string $dir): void
{
    echo "=== Image decode: Skia codec ===\n";
    if (!\function_exists('drift_image_decode')) {
        echo "[FAIL] drift_image_decode 不存在（stub 没声明或桥没链上）\n";
        exit(1);
    }
    @mkdir($dir);
    $samples = [
        'png' => PNG_8X8,
        'webp' => WEBP_8X8,
        'jpg' => JPG_8X8,
    ];
    $paths = [];
    foreach ($samples as $ext => $b64) {
        $p = $dir . '/sample.' . $ext;
        \file_put_contents($p, \base64_decode($b64, true));
        $paths[$ext] = $p;
    }

    // 三种格式都能解成 8×8 / 8*8*4 字节。
    $ok = true;
    $dims = [];
    foreach ($paths as $ext => $p) {
        $decoded = \drift_image_decode($p);
        $w = $decoded['w'] ?? 0;
        $h = $decoded['h'] ?? 0;
        $rgba = $decoded['rgba'] ?? '';
        $len = \strlen($rgba);
        $dims[$ext] = "{$w}x{$h}/{$len}";
        echo "[DEC] {$ext} {$w}x{$h} bytes={$len}\n";
        if ($w !== 8 || $h !== 8 || $len !== 8 * 8 * 4) {
            $ok = false;
        }
    }
    echo '[DEC] dims=' . \implode(' ', $dims) . "\n";

    // 通道序：PNG/WebP 无损，取左上红象限(1,1)与左下蓝象限(1,5)的字节。
    // 红点应 R≈255,B≈0；蓝点应 B≈255,R≈0。R/B 互换会让这两条同时反。
    foreach (['png', 'webp'] as $ext) {
        $decoded = \drift_image_decode($paths[$ext]);
        $rgba = (string) ($decoded['rgba'] ?? '');
        // 像素索引 = (y * width + x) * 4；别把 x/y 写反：
        // 红象限是左上 (x=1,y=1)，蓝象限是左下 (x=1,y=5)。
        $redOfs = (1 * 8 + 1) * 4;    // (y=1,x=1) 左上红象限
        $blueOfs = (5 * 8 + 1) * 4;   // (y=5,x=1) 左下蓝象限
        $r = \ord($rgba[$redOfs]);
        $b = \ord($rgba[$redOfs + 2]);
        $br = \ord($rgba[$blueOfs]);
        $bb = \ord($rgba[$blueOfs + 2]);
        echo "[DEC] {$ext} red(R={$r},B={$b}) blue(R={$br},B={$bb})\n";
        if (!($r > 240 && $b < 16 && $bb > 240 && $br < 16)) {
            $ok = false;
        }
    }

    // maxWidth 缩放：4 = 原宽一半，高也应减半，字节数按新尺寸。
    $scaled = \drift_image_decode($paths['png'], 4);
    $sw = $scaled['w'] ?? 0;
    $sh = $scaled['h'] ?? 0;
    $slen = \strlen((string) ($scaled['rgba'] ?? ''));
    echo "[DEC] scaled maxWidth=4 => {$sw}x{$sh} bytes={$slen}\n";
    if ($sw !== 4 || $sh !== 4 || $slen !== 4 * 4 * 4) {
        $ok = false;
    }

    // 失败路径：不存在的文件必须返回空数组（不抛、不崩）。
    $bad = \drift_image_decode($dir . '/does-not-exist.jpg');
    echo '[DEC] missing=' . (\is_array($bad) && $bad === [] ? 'empty' : 'NOT_EMPTY') . "\n";
    if ($bad !== []) {
        $ok = false;
    }

    if (!$ok) {
        echo "[FAIL] image decode verdict\n";
        exit(1);
    }
    echo "[DEC] RESULT: PASS\n";
}

/**
 * IO 池 P0 判据：core/io_pool（池体）+ 自管道唤醒 + ThreadTaskHost 端到端。
 *
 * 放在建窗之前跑（headless）：此时没有 X 事件干扰，waitEvents(-1) 若不被 IO
 * 唤醒就会挂死 —— build.sh 的 90s 超时会抓住它，不会假绿。
 * 输出前缀统一 `[IO]`，由 build.sh grep 成失败条件。
 */
function probeIoPool(X11Platform $platform): void
{
    echo "=== IO pool: core + self-pipe wake ===\n";

    // 起池（幂等）。空实现版恒返回 1 但 threads()=0，这里必须真起线程。
    $threads = drift_io_start(4);
    echo "[IO] threads={$threads}\n";
    if ($threads < 1) {
        echo "[FAIL] io pool not started\n";
        exit(1);
    }

    // J1 唤醒 + 0 丢失：submit(echo) → waitEvents(-1) 必须返回 Woken（不是
    // Timeout / Message），poll 必须有结果，handled() 累加必须等于提交数。
    $woken = 0;
    $rows = 0;
    $rounds = 8;
    for ($i = 1; $i <= $rounds; $i++) {
        drift_io_submit(1000 + $i, 'echo', 0, 'io' . $i);
        $why = $platform->waitEvents(-1.0);
        if ($why === WakeReason::Woken) {
            $woken++;
        }
        $raw = drift_io_poll();
        $decoded = \json_decode($raw, true);
        $rows += \is_array($decoded) ? \count($decoded) : 0;
    }
    $handled = drift_io_handled();
    echo "[IO] wake woken={$woken}/{$rounds} rows={$rows} handled={$handled}\n";

    // J2 ThreadTaskHost 端到端：两条 Future 必须 resolve（sleep→20 / echo→hi）。
    $host = new ThreadTaskHost(2);
    $got = [];
    $errors = [];
    $host->submit(new IoSleepJob(20))
        ->then(static function (mixed $v) use (&$got): void {
            $got['sleep'] = $v;
        })
        ->catch(static function (\Throwable $e) use (&$errors): void {
            $errors['sleep'] = $e->getMessage();
        });
    $host->submit(new IoEchoJob('hi'))
        ->then(static function (mixed $v) use (&$got): void {
            $got['echo'] = $v;
        })
        ->catch(static function (\Throwable $e) use (&$errors): void {
            $errors['echo'] = $e->getMessage();
        });

    $deadline = $platform->now() + 5000.0;
    $wakes = 0;
    while ($host->pending() > 0 && $platform->now() < $deadline) {
        if ($platform->waitEvents(-1.0) === WakeReason::Woken) {
            $wakes++;
        }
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
        . " wakes={$wakes}\n";

    // J3 关池：shutdown 后 threads() 必须是 0（join 完 worker）。
    $host->shutdown();
    $after = drift_io_threads();
    echo "[IO] threads_after_stop={$after}\n";

    if ($woken !== $rounds || $rows !== $rounds || $handled < $rounds
        || ($got['sleep'] ?? null) !== 20 || ($got['echo'] ?? null) !== 'hi'
        || \count($errors) !== 0 || $after !== 0) {
        echo "[FAIL] io pool verdict\n";
        exit(1);
    }
    echo "[IO] RESULT: PASS\n";
}

/**
 * 窗口管理判据：ICCCM 最小尺寸 + EWMH 最大化 + ICCCM 最小化。
 *
 * 用独立临时窗口（标题 WM Probe）跑，测完 destroy —— 不碰主窗口，避免
 * 最大化/图标化干扰后续输入注入与关窗。每条都走「PHP WindowHost 方法 →
 * 桥写 X server → 桥读回真实属性」闭环，不依赖 xprop/xwininfo 外部工具。
 */
function probeWindowManagement(X11Platform $platform): void
{
    echo "=== Window management: ICCCM + EWMH ===\n";
    $win = $platform->window();
    $tmp = $win->createWindow('WM Probe', 320, 240);
    if ($tmp <= 0) {
        echo "[WM] FAIL createWindow\n";
        exit(1);
    }
    $win->show($tmp);

    // J1 最小尺寸（XSizeHints.min_width/min_height）。
    $win->setMinSize($tmp, 400, 300);
    $state = drift_x11_window_state($tmp);
    $minW = $state['min_w'] ?? 0;
    $minH = $state['min_h'] ?? 0;
    echo "[WM] min {$minW}x{$minH}\n";

    // J2 几何还原（XMoveResizeWindow）+ 位置读回。
    // ★ WM 会拦截 ConfigureRequest（SubstructureRedirect）异步处理 ⇒ XFlush 后
    //   立即读回拿到的是旧几何（真机实测：place 400x300 读回 320x240）。轮询等 WM 落地。
    $rect = Rect::fromLtrb(120, 140, 520, 440);   // 400x300 @ (120,140)
    $win->place($tmp, $rect, false);
    $deadline = drift_x11_now_ms() + 2000;
    do {
        $sized = $win->clientSize($tmp);
        if ((int) $sized->width === 400 && (int) $sized->height === 300) break;
        \usleep(20000);
    } while (drift_x11_now_ms() < $deadline);
    $pos = $win->position($tmp);
    $pw = (int) $sized->width;
    $ph = (int) $sized->height;
    $px = $pos === null ? -1 : (int) $pos->x;
    $py = $pos === null ? -1 : (int) $pos->y;
    echo "[WM] place {$pw}x{$ph} @ {$px},{$py}\n";

    // J3 最大化（EWMH ClientMessage → WM 异步置位；轮询读回，上限 2s）。
    $win->maximizeToggle($tmp);
    $deadline = drift_x11_now_ms() + 2000;
    do {
        $maxed = $win->isMaximized($tmp);
        if ($maxed) break;
        \usleep(20000);
    } while (drift_x11_now_ms() < $deadline);
    $state = drift_x11_window_state($tmp);
    $mv = !empty($state['max_v']) ? '1' : '0';
    $mh = !empty($state['max_h']) ? '1' : '0';
    $im = $maxed ? '1' : '0';
    echo "[WM] max_v={$mv} max_h={$mh} isMaximized={$im}\n";

    // J4 最小化（XIconifyWindow → WM_STATE=Iconic；同样轮询）。
    $win->minimize($tmp);
    $deadline = drift_x11_now_ms() + 2000;
    do {
        $state = drift_x11_window_state($tmp);
        $iconic = !empty($state['iconic']);
        if ($iconic) break;
        \usleep(20000);
    } while (drift_x11_now_ms() < $deadline);
    echo '[WM] iconic=' . ($iconic ? '1' : '0') . "\n";

    $win->destroy($tmp);

    $ok = $minW === 400 && $minH === 300
        && $pw === 400 && $ph === 300
        && $px >= 0 && $py >= 0
        && $mv === '1' && $mh === '1' && $im === '1'
        && $iconic;
    if (!$ok) {
        echo "[FAIL] window management verdict\n";
        exit(1);
    }
    echo "[WM] RESULT: PASS\n";
}

/**
 * 剪贴板判据：UTF-8 纯文本三件套。
 *
 * 放在建窗前（headless）—— selection 不依赖窗口/渲染。两条独立路径：
 * ① 跨应用读：build.sh 在应用启动前用外部 xclip 写入 DRIFT_CLIP_EXTERNAL_TEXT，
 *    这里 readText() 必须读回它 —— 证明读的是别的进程持有的 CLIPBOARD owner，
 *    不是本进程缓存（否则外部写的值读不到）。
 * ② 应用内往返：writeText(中文) → readText 必须逐字节相等 → hasText true →
 *    覆盖写再读 —— 证明 UTF8_STRING target 生效（不指定会被当 Latin-1，中文变问号）。
 */
const CLIP_EXTERNAL_TEXT = 'external-剪贴板-X11';

function probeClipboard(X11Platform $platform): void
{
    echo "=== Clipboard: xclip UTF-8 text ===\n";
    $clipboard = $platform->clipboard();
    if ($clipboard === null) {
        echo "[FAIL] clipboard null（桥函数缺失或 X11Platform 没接线）\n";
        exit(1);
    }

    // J1 跨应用读：外部 xclip owner 的值，必须读得到。
    $external = $clipboard->read(Clipboard::TEXT);
    echo "[CLIP] external read={$external}\n";
    if ($external !== CLIP_EXTERNAL_TEXT) {
        echo '[FAIL] 跨进程读剪贴板失败：期望 ' . CLIP_EXTERNAL_TEXT . "，读到 {$external}\n";
        exit(1);
    }

    // J2 应用内往返（中文验 UTF-8 target）+ has + formats + 覆盖写。
    $text = 'drift-剪贴板-中文-ok';
    $clipboard->write([Clipboard::TEXT => $text]);
    $got = $clipboard->read(Clipboard::TEXT);
    echo "[CLIP] roundtrip got={$got}\n";
    $has = $clipboard->has(Clipboard::TEXT);
    echo '[CLIP] has=' . ($has ? '1' : '0') . "\n";
    $formats = $clipboard->formats();
    echo '[CLIP] formats=' . implode(',', $formats) . "\n";
    $clipboard->write([Clipboard::TEXT => 'second-copy']);
    $over = $clipboard->read(Clipboard::TEXT);
    echo "[CLIP] overwrite got={$over}\n";

    if ($got !== $text || !$has || $over !== 'second-copy' || !in_array(Clipboard::TEXT, $formats, true)) {
        echo "[FAIL] 剪贴板往返 / has / formats / 覆盖写判据失败\n";
        exit(1);
    }
    echo "[CLIP] RESULT: PASS\n";
}

/**
 * 系统外观判据：build.sh 用 GTK_THEME=Adwaita-dark 提供无 settings daemon 时的确定性输入。
 *
 * ① 桥必须存在且返回两轴数组；② Platform::screen()->appearance() 必须吃进 dark；
 * ③ X11 没有统一系统色 API，系统色必须是 null，HC 时由 ThemeData 兜底配色接住。
 */
function probeAppearance(X11Platform $platform): void
{
    echo "=== Appearance: XSettings/env ===\n";
    if (!\function_exists('drift_x11_system_appearance')) {
        echo "[FAIL] drift_x11_system_appearance 桥函数缺失\n";
        exit(1);
    }
    $appearance = $platform->screen(0)->appearance();
    $dark = $appearance->theme === SystemTheme::Dark ? 1 : 0;
    echo "[THEME] dark={$dark} high=" . ($appearance->highContrast ? 1 : 0) . "\n";
    echo '[THEME] systemColors=' . (($appearance->window === null && $appearance->windowText === null) ? 'none' : 'unexpected') . "\n";

    if ($dark !== 1 || $appearance->highContrast || $appearance->window !== null) {
        echo "[FAIL] 系统外观未从 X11 桥传到 Screen\n";
        exit(1);
    }
    echo "[THEME] RESULT: PASS\n";
}

/**
 * 壳服务判据：dialog / tray 走独立助手进程，不占宿主 X connection。
 *
 * build.sh 注入 fake_shell_services.sh：它按 zenity/yad 的 argv 契约返回固定
 * 路径与退出码。这里验端口接线、多选拆行、模态计时与托盘进程生命周期，
 * 不冒充 GUI 外观；真助手是否可用由 `command -v yad` 在安装阶段确认。
 */
function probeShellServices(X11Platform $platform): void
{
    echo "=== Shell services: dialog + tray ===\n";
    $dialog = $platform->dialog();
    if ($dialog === null) {
        echo "[FAIL] dialog null（DRIFT_X11_DIALOG_BIN 未注入或助手不可执行）\n";
        exit(1);
    }
    $single = $dialog->openFile('选一个文件', [['文本文件 (*.txt)', '*.txt']]);
    $multi = $dialog->openFiles('选多个文件');
    echo '[DLG] single=' . ($single ?? 'null') . "\n";
    echo '[DLG] multi=' . \implode(',', $multi) . "\n";
    echo '[DLG] confirm=' . ($dialog->confirm('确认', '继续吗') ? '1' : '0') . "\n";
    $dialog->alert('提示', '完成');
    echo '[DLG] blockedMs>0=' . ($platform->consumeModalBlockedMs() > 0.0 ? '1' : '0') . "\n";

    $tray = $platform->tray();
    if ($tray === null) {
        echo "[FAIL] tray null（DRIFT_X11_TRAY_BIN 未注入或助手不可执行）\n";
        exit(1);
    }
    $installed = $tray->install('Drift X11 门', 'info');
    echo '[TRAY] install=' . ($installed ? '1' : '0') . "\n";
    $tray->remove();
    echo "[TRAY] removed=1\n";

    if ($single !== '/tmp/drift-dialog-a.txt' ||
        $multi !== ['/tmp/drift-dialog-a.txt', '/tmp/drift-dialog-b.txt'] ||
        $installed !== true) {
        echo "[FAIL] 壳服务接线 / 解析 / 进程生命周期判据失败\n";
        exit(1);
    }
    echo "[SHELL] RESULT: PASS\n";
}

/**
 * 能力补齐判据：显示器 / 全屏 / 置顶 / 单实例锁。
 *
 * 全屏与置顶走 EWMH，WM（fluxbox）异步落地，所以每条都轮询读回 `_NET_WM_STATE`。
 */
function probeCapabilities(X11Platform $platform): void
{
    echo "=== Capabilities: monitors / fullscreen / topmost / lock ===\n";
    $monitors = $platform->screen(0)->monitors();
    $count = \count($monitors);
    $primary = 0;
    foreach ($monitors as $monitor) {
        if ($monitor->primary) {
            $primary++;
        }
    }
    $first = $monitors[0] ?? null;
    $workOk = $first !== null
        && $first->workArea->width > 0.0 && $first->workArea->height > 0.0
        && $first->workArea->left >= $first->bounds->left
        && $first->workArea->top >= $first->bounds->top
        && $first->workArea->right() <= $first->bounds->right()
        && $first->workArea->bottom() <= $first->bounds->bottom();
    if ($first !== null && \getenv('DRIFT_X11_EXPECT_WORK_SHRUNK') === '1') {
        // 门里的 WM 设了面板（`_NET_WORKAREA`）：工作区必须真的比整屏小，否则等于没扣。
        $workOk = $workOk && $first->workArea->width * $first->workArea->height
            < $first->bounds->width * $first->bounds->height;
    }
    echo "[MON] count={$count} primary={$primary} box="
        . ($first === null ? 'none' : (int) \round($first->bounds->width) . 'x' . (int) \round($first->bounds->height)
            . ' work=' . (int) \round($first->workArea->width) . 'x' . (int) \round($first->workArea->height)
            . ' scale=' . $first->scale)
        . "\n";

    $win = $platform->window();
    $tmp = $win->createWindow('X11 Cap Probe', 200, 160);
    if ($tmp <= 0) {
        echo "[FAIL] createWindow (cap probe)\n";
        exit(1);
    }
    $win->show($tmp);

    // 单实例唤起：窗口必须自设 `_NET_WM_PID`（EWMH 要求客户端写），否则 `_NET_CLIENT_LIST`
    // 与 `XQueryTree` 两条路都按 pid 认不到窗，后来者永远唤不起主实例。
    $activated = false;
    $deadline = drift_x11_now_ms() + 2000;
    do {
        $activated = drift_x11_instance_activate((int) \getmypid());
        if ($activated) {
            break;
        }
        \usleep(50000);
    } while (drift_x11_now_ms() < $deadline);
    echo '[ACT] activate=' . ($activated ? '1' : '0') . "\n";

    $win->setAlwaysOnTop($tmp, true);
    $deadline = drift_x11_now_ms() + 2000;
    do {
        $state = drift_x11_window_state($tmp);
        $top = !empty($state['topmost']);
        if ($top) {
            break;
        }
        \usleep(20000);
    } while (drift_x11_now_ms() < $deadline);
    $win->setAlwaysOnTop($tmp, false);

    $win->setFullscreen($tmp, true);
    $deadline = drift_x11_now_ms() + 2000;
    do {
        $state = drift_x11_window_state($tmp);
        $full = !empty($state['fullscreen']);
        if ($full) {
            break;
        }
        \usleep(20000);
    } while (drift_x11_now_ms() < $deadline);

    $win->setFullscreen($tmp, false);
    $deadline = drift_x11_now_ms() + 2000;
    do {
        $state = drift_x11_window_state($tmp);
        $fullOff = empty($state['fullscreen']);
        if ($fullOff) {
            break;
        }
        \usleep(20000);
    } while (drift_x11_now_ms() < $deadline);
    $win->destroy($tmp);

    echo '[CAP] topmost=' . ($top ? '1' : '0')
        . ' fullscreen=' . ($full ? '1' : '0')
        . ' fullscreen_off=' . ($fullOff ? '1' : '0') . "\n";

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

    if ($count < 1 || $primary < 1 || $first === null || $first->bounds->width <= 0.0 || $first->scale <= 0.0
        || !$workOk || !$top || !$full || !$fullOff || !$lockPrimary || !$activated) {
        echo "[FAIL] capabilities verdict\n";
        exit(1);
    }
    echo "[CAP] RESULT: PASS\n";
}

function main(): void
{
    echo "=== X11 E2E: real Application on EventLoop ===\n";
    $platform = new X11Platform();
    echo 'configDir=' . $platform->configDir() . "\n";
    echo 'now=' . $platform->now() . "\n";

    // 剪贴板判据（建窗前，headless）：跨进程读 + UTF-8 往返 + hasText。
    probeClipboard($platform);

    // 系统外观判据（建窗前，headless）：XSettings/环境兜底 → Screen::appearance()。
    probeAppearance($platform);

    // 壳服务判据（建窗前）：dialog / tray 的助手进程序列，不依赖窗口管理。
    probeShellServices($platform);

    // IO 池 P0 判据（建窗前，headless，无 X 事件干扰）。
    probeIoPool($platform);

    // 图片解码 P0 判据（纯数据路径，建窗前 headless 跑）。
    probeImageDecode(\sys_get_temp_dir() . '/drift-decode-samples');

    // 窗口管理判据（临时窗口，测完销毁 —— 不干扰下面主窗口的输入/关窗）。
    probeWindowManagement($platform);

    probeCapabilities($platform);

    $handle = $platform->window()->createWindow('X11 Drift', 320, 240);
    echo "handle={$handle}\n";
    if ($handle <= 0) {
        echo "[FAIL] createWindow\n";
        exit(1);
    }
    $platform->window()->show($handle);
    echo "shown\n";

    // IME 边界：只把插入符矩形喂给 XIM spot location；组合文字事件仍属框架层缺口。
    if (!\function_exists('drift_x11_ime_set_caret')) {
        echo "[FAIL] drift_x11_ime_set_caret 桥函数缺失\n";
        exit(1);
    }
    $platform->imeCaret($handle, [12.0, 34.0, 20.0]);
    echo "[IME] caret=1\n";

    $constraints = $platform->screen($handle)->viewport();
    echo "viewport {$constraints->maxWidth}x{$constraints->maxHeight}\n";

    // 表面尺寸由 X11SurfaceProvider 创建时现读客户区；attach 的同步首帧不再依赖 pump。
    $provider = $platform->surface($handle);
    if ($provider === null) {
        echo "[FAIL] surface provider\n";
        exit(1);
    }
    $surface = $provider->surface();
    $backend = $surface instanceof \Drift\Rendering\CanvasSurface
        ? $surface->backend()->value
        : 'unknown';
    echo '[BACKEND] ' . $backend . "\n";
    echo '[FONT] ready=' . (\Drift\Text\FontLocator::fontFiles() === [] ? '0' : '1') . "\n";
    echo "surface ready\n";

    $app = new X11ProbeApplication();
    $app->attach($provider->surface(), $constraints);
    $app->configure($platform, $handle, (int) (\getenv('DRIFT_X11_TARGET_FRAMES') ?: 600));
    echo "attached\n";

    EventLoop::run($platform, [$handle => $app]);

    echo 'loop exited, frames=' . $app->frameCountProbe() . "\n";
    echo "=== RESULT: PASS ===\n";
}
