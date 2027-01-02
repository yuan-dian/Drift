<?php
declare(strict_types=1);

namespace Drift\Bench;

use Drift\App\Application;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Platform\Win32\Win32Platform;
use Drift\Rendering\Color;
use Drift\Rendering\FrameStage;
use Drift\Rendering\SurfaceProfile;
use Drift\Widget\BackdropFilter;
use Drift\Widget\BuildContext;
use Drift\Widget\Card;
use Drift\Widget\Column;
use Drift\Widget\Element;
use Drift\Widget\Expanded;
use Drift\Widget\LazyColumn;
use Drift\Widget\LazyListState;
use Drift\Widget\Modal;
use Drift\Widget\Padding;
use Drift\Widget\Row;
use Drift\Widget\SizedBox;
use Drift\Widget\Stack;
use Drift\Widget\State;
use Drift\Widget\StatefulElement;
use Drift\Widget\StatefulWidget;
use Drift\Widget\StatelessWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 场景应用 —— 根树由场景方法给定（每个场景一个实例，多窗场景两个）。
 *
 * @internal 量具专用，不进公共 API
 */
final class SceneApplication extends Application
{
    public function __construct(private readonly Widget $root, private readonly string $appTitle)
    {
        parent::__construct();
    }

    public function buildRoot(): Widget
    {
        return $this->root;
    }

    public function title(): string
    {
        return $this->appTitle;
    }
}

/**
 * 满屏动画根：全屏底色每帧变色 + 4 个 800px 大块按相位循环移动。
 *
 * ★ 全屏底色每帧换色是有意的：它保证每帧都整屏损伤（满屏动画的整帧退化路径），
 *   4K 场景要量的是"屏幕真的大 + 每帧全屏变化"时的 CPU 档上限，不是小损伤局部帧。
 */
final class SceneAnim extends StatefulWidget
{
    public function __construct(private readonly float $sceneWidth, private readonly float $sceneHeight)
    {
        parent::__construct();
    }

    public function createState(): State
    {
        return new SceneAnimState($this->sceneWidth, $this->sceneHeight);
    }
}

/** @internal 量具状态 */
final class SceneAnimState extends State
{
    private float $phase = 0.0;

    private int $frame = 0;

    public function __construct(private readonly float $sceneWidth, private readonly float $sceneHeight)
    {
    }

    /** 场景每帧调一次：推进相位（setState 标脏，下一次 frame() 走 rebuild + layout + paint） */
    public function advance(): void
    {
        $this->setState(function (): void {
            $this->phase = $this->phase + 0.017;
            if ($this->phase >= 1.0) {
                $this->phase = $this->phase - 1.0;
            }
            $this->frame = $this->frame + 1;
        });
    }

    public function build(BuildContext $ctx): Widget
    {
        $w = $this->sceneWidth;
        $h = $this->sceneHeight;
        $p = $this->phase;

        $children = [];
        $children[] = SizedBox::make()
            ->width($w)
            ->height($h)
            ->background(Color::fromRgb(
                (int) (60.0 + 150.0 * $p),
                (int) (70.0 + 100.0 * (1.0 - $p)),
                140,
            ))
            ->positioned(left: 0.0, top: 0.0);

        for ($i = 0; $i < 4; $i++) {
            $t = $p + 0.25 * (float) $i;
            if ($t >= 1.0) {
                $t = $t - 1.0;
            }
            $x = ($w + 800.0) * $t - 800.0;
            $y = ($h - 800.0) * 0.0;
            if ($h > 800.0) {
                $y = ($h - 800.0) * 0.5 * (1.0 - \cos($t * 6.2831853));
            }
            $children[] = SizedBox::make()
                ->width(800.0)
                ->height(800.0)
                ->background(Color::fromRgb(
                    210 - 35 * $i,
                    70 + 40 * $i,
                    50 + 45 * $i,
                ))
                ->positioned(left: $x, top: $y);
        }

        $children[] = Text::make('帧 ' . $this->frame)->title()->positioned(left: 24.0, top: 16.0);

        return Stack::make($children);
    }
}

/** 长列表滚动根：10000 行 × 定高 44 的 LazyColumn（只造可见行） */
final class SceneScrollRoot extends StatefulWidget
{
    public function createState(): State
    {
        return new SceneScrollState();
    }
}

/** @internal 量具状态 */
final class SceneScrollState extends State
{
    /** @var list<int>|null 数据缓存（不在每帧 build 里重造 10000 元素数组，否则量的是数组分配） */
    private ?array $rows = null;

    public function build(BuildContext $ctx): Widget
    {
        if ($this->rows === null) {
            $rows = [];
            for ($i = 1; $i <= 10000; $i++) {
                $rows[] = $i;
            }
            $this->rows = $rows;
        }

        $rows = $this->rows;

        return LazyColumn::make(44.0)->items($rows, static fn (int $index): Widget => self::row($index));
    }

    public static function row(int $index): Widget
    {
        return Padding::make(
            Row::make()->spacing(8.0)->children([
                Expanded::make(Text::make('第 ' . $index . ' 行')->body()),
                Text::make($index % 2 === 0 ? '偶数' : '奇数')->caption(),
            ])
        )->symmetric(12.0, 8.0);
    }
}

/** 模态背景：12 个高清色块铺满 1920×1080 + 一行说明 + 每帧变化的小计数（产生小损伤） */
final class SceneWallpaper extends StatefulWidget
{
    public function createState(): State
    {
        return new SceneWallpaperState();
    }
}

/** @internal 量具状态 */
final class SceneWallpaperState extends State
{
    private int $frame = 0;

    /** 每帧改左上角计数的文本：小损伤（不是 requestPaint 那种整帧登记） */
    public function advance(): void
    {
        $this->setState(function (): void {
            $this->frame = $this->frame + 1;
        });
    }

    public function build(BuildContext $ctx): Widget
    {
        $tiles = [];
        for ($i = 0; $i < 12; $i++) {
            $col = $i % 4;
            $row = \intdiv($i, 4);
            $tiles[] = SizedBox::make()
                ->width(480.0)
                ->height(360.0)
                ->background(Color::fromRgb(40 + 60 * $col, 80 + 40 * $row, 200 - 40 * $col))
                ->positioned(left: 480.0 * (float) $col, top: 360.0 * (float) $row);
        }
        $tiles[] = Text::make('背景帧 ' . $this->frame . ' · 模态 BackdropFilter：背景是清晰色块，前景面板背后被模糊')
            ->heading()
            ->positioned(left: 24.0, top: 16.0);

        return Stack::make($tiles);
    }
}

/**
 * R3：A287 触发判据的四场景帧时量具（4K 满屏动画 / 长列表滚动 / 模态 BackdropFilter / 多窗同动）。
 *
 * ★ 文件开关：`build/scenes.on` 的内容是场景名（`anim4k` / `scroll` / `backdrop` /
 *   `multi` / 空 = 全部）。AOT 产物无 stdout，结果写 `build/bench-scenes-<场景>.txt`
 *   与 `.json`。
 * ★ 每帧计时覆盖「状态推进/滚动输入 + frame()」：`advance()` / `scrollBy()` 在
 *   计时区间内（与 M3 滚动档同口径；放区间外会把滚动成本藏掉，A320）。
 * ★ 量**端到端**每帧成本（p50 / p95 / max / mean）与 R1 后可观测的段分摊
 *   （beginFrame / present / paint / layout / settle），并记整帧退化原因分布
 *   （`Pipeline::lastPaintFullReason()`；`local` = 局部帧）。present 占比 = present
 *   每帧均值 ÷ 端到端均值 —— 回答 A287 的"瓶颈是否在光栅或合成"。
 * ★ CPU / RSS 由 `tools/bench-scenes.py` 按进程量（GetProcessTimes /
 *   PeakWorkingSetSize，与 bench-coldstart 同口径）；本类只出帧内数据。
 * ★ 4K 场景：请求 3840×2160 客户区；若系统把窗口裁到屏幕大小（本机 1920×1080），
 *   报告按 `Screen::viewport()` 的**实际**逻辑视口记（JSON 同时保留 requested）。
 * @internal 量具专用，不进公共 API
 */
final class Scenes
{
    private const int WARMUP = 15;

    private const int FRAMES = 120;

    /**
     * @return list<string>
     */
    public static function run(string $only): array
    {
        $lines = [];
        $lines[] = '## Scenes —— 渲染帧循环四场景（A287 触发判据回执）';
        $lines[] = '   PHP ' . \PHP_VERSION . ' · AOT 产物 · 不开消息泵';
        $lines[] = '';

        $names = ['anim4k', 'scroll', 'backdrop', 'multi'];
        if ($only !== 'all' && $only !== '') {
            $names = [$only];
        }
        foreach ($names as $name) {
            if ($name === 'anim4k') {
                $lines = \array_merge($lines, self::anim4k());
            } elseif ($name === 'scroll') {
                $lines = \array_merge($lines, self::scroll());
            } elseif ($name === 'backdrop') {
                $lines = \array_merge($lines, self::backdrop());
            } elseif ($name === 'multi') {
                $lines = \array_merge($lines, self::multi());
            } else {
                $lines[] = '## 未知场景：' . $name;
                $lines[] = '';
            }
        }

        return $lines;
    }

    /**
     * 建窗 + 取表面 + resize。返回 [platform, surface, constraints, scale, handle]；
     * 失败返回 []（调用方给一行提示）。
     *
     * @return list<mixed>
     */
    private static function openWindow(string $title, int $width, int $height): array
    {
        $platform = new Win32Platform();
        $window = $platform->window();
        $handle = $window->createWindow($title, $width, $height);
        $window->show($handle);

        $provider = $platform->surface($handle);
        if ($provider === null) {
            return [];
        }

        $screen = $platform->screen($handle);
        $scale = $screen->scale();
        $surface = $provider->surface();
        $surface->resize(
            (int) \round((float) $width * $scale),
            (int) \round((float) $height * $scale),
            $scale,
        );

        return [$platform, $surface, $screen->viewport(), $scale, $handle];
    }

    /**
     * 场景 1：4K 满屏动画。
     *
     * ★ 窗口客户区受本机屏幕（1920×1080）限制，建 3840×2160 窗会被系统裁到约 1924×1061；
     *   所以窗口按 1920×1080 建，表面 `resize(3840, 2160, 1.0)` 并显式给 tight 3840×2160
     *   约束 —— 布局 / 光栅是真实 4K 像素量；present 贴屏被 GDI 裁到可见窗口（present 偏小，
     *   作为下界读）。
     *
     * @return list<string>
     */
    private static function anim4k(): array
    {
        $opened = self::openWindow('Drift bench scene anim4k', 1920, 1080);
        if ($opened === []) {
            return ['## anim4k —— 建窗失败或平台没给渲染表面', ''];
        }
        $surface = $opened[1];
        $surface->resize(3840, 2160, 1.0);
        $constraints = BoxConstraints::tight(Size::of(3840.0, 2160.0));
        $scale = 1.0;

        $vw = 3840.0;
        $vh = 2160.0;
        $app = new SceneApplication(new SceneAnim($vw, $vh), 'Drift bench anim4k');
        $app->attach($surface, $constraints);

        $state = self::findAnimState($app->root());
        if ($state === null) {
            return ['## anim4k —— 找不到 SceneAnimState', ''];
        }

        $samples = [];
        $reasons = [];
        $skipped = 0;
        SurfaceProfile::$on = true;
        SurfaceProfile::reset();

        $total = self::WARMUP + self::FRAMES;
        for ($i = 0; $i < $total; $i++) {
            if ($i === self::WARMUP) {
                SurfaceProfile::reset();
                $samples = [];
                $reasons = [];
                $skipped = 0;
            }
            $skipBefore = $app->pipeline()->paintSkipCount();
            $ts = (float) ($i + 1) * 16.6667;
            $t0 = \hrtime(true);
            $state->advance();
            $app->requestPaint();
            $app->frame($ts, $constraints);
            $t1 = \hrtime(true);
            if ($i >= self::WARMUP) {
                $samples[] = $t1 - $t0;
                if ($app->pipeline()->paintSkipCount() !== $skipBefore) {
                    $skipped = $skipped + 1;
                }
                $reason = $app->pipeline()->lastPaintFullReason() ?? 'local';
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
        }
        SurfaceProfile::$on = false;

        return self::report(
            'anim4k',
            '4K 满屏动画（每帧全屏底色变色 + 4 个 800px 块循环移动 + requestPaint 整帧）',
            3840,
            2160,
            1,
            $scale,
            $vw,
            $vh,
            $samples,
            $skipped,
            $reasons,
            SurfaceProfile::$ns,
            '窗口客户区受本机屏幕限制（约 1924×1061）；表面/布局/光栅为真实 3840×2160（dpr 1），present 贴屏被 GDI 裁到可见窗口 ⇒ present 为下界',
        );
    }

    /**
     * 场景 2：长列表滚动（LazyColumn 10000 行，每帧 scrollBy 24px）。
     *
     * @return list<string>
     */
    private static function scroll(): array
    {
        $opened = self::openWindow('Drift bench scene scroll', 1200, 800);
        if ($opened === []) {
            return ['## scroll —— 建窗失败或平台没给渲染表面', ''];
        }
        $constraints = $opened[2];
        if (!($constraints instanceof BoxConstraints)) {
            return ['## 视口约束异常', ''];
        }
        $surface = $opened[1];
        $scale = (float) $opened[3];

        $vw = $constraints->maxWidth;
        $vh = $constraints->maxHeight;
        $app = new SceneApplication(new SceneScrollRoot(), 'Drift bench scroll');
        $app->attach($surface, $constraints);

        $state = self::findLazyState($app->root());
        if ($state === null) {
            return ['## scroll —— 找不到 LazyListState', ''];
        }

        $samples = [];
        $reasons = [];
        $skipped = 0;
        SurfaceProfile::$on = true;
        SurfaceProfile::reset();

        $total = self::WARMUP + self::FRAMES;
        for ($i = 0; $i < $total; $i++) {
            if ($i === self::WARMUP) {
                SurfaceProfile::reset();
                $samples = [];
                $reasons = [];
                $skipped = 0;
            }
            $skipBefore = $app->pipeline()->paintSkipCount();
            $ts = (float) ($i + 1) * 16.6667;
            $t0 = \hrtime(true);
            // 滚动输入计入帧成本（与 M3 / TableFrame 同口径）：它发生在输入之后、帧末之前
            $state->scrollBy(24.0);
            $app->frame($ts, $constraints);
            $t1 = \hrtime(true);
            if ($i >= self::WARMUP) {
                $samples[] = $t1 - $t0;
                if ($app->pipeline()->paintSkipCount() !== $skipBefore) {
                    $skipped = $skipped + 1;
                }
                $reason = $app->pipeline()->lastPaintFullReason() ?? 'local';
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
        }
        SurfaceProfile::$on = false;

        return self::report(
            'scroll',
            '长列表滚动（LazyColumn 10000 行 × 44px，每帧 scrollBy 24px；帧成本含滚动输入）',
            1200,
            800,
            1,
            $scale,
            $vw,
            $vh,
            $samples,
            $skipped,
            $reasons,
            SurfaceProfile::$ns,
        );
    }

    /**
     * 场景 3：模态 BackdropFilter（1920×1080 壁纸 + 居中模态内的 18px 毛玻璃面板）。
     *
     * ★ 每帧改壁纸左上角的一个小计数文本（小损伤，不调 `requestPaint`）——
     *   验证 `Frame::run` 的 backdrop 分支：只有损伤碰到模糊矩形+3σ 光晕才并入该矩形，
     *   仍是局部帧（`local`；A324 起，以前一律整帧退化 `backdrop-blur`）。
     *
     * @return list<string>
     */
    private static function backdrop(): array
    {
        $opened = self::openWindow('Drift bench scene backdrop', 1920, 1080);
        if ($opened === []) {
            return ['## backdrop —— 建窗失败或平台没给渲染表面', ''];
        }
        $constraints = $opened[2];
        if (!($constraints instanceof BoxConstraints)) {
            return ['## 视口约束异常', ''];
        }
        $surface = $opened[1];
        $scale = (float) $opened[3];

        $vw = $constraints->maxWidth;
        $vh = $constraints->maxHeight;
        $app = new SceneApplication(new SceneWallpaper(), 'Drift bench backdrop');
        $app->attach($surface, $constraints);
        $wall = self::findWallpaperState($app->root());
        if ($wall === null) {
            return ['## backdrop —— 找不到 SceneWallpaperState', ''];
        }

        $panel = BackdropFilter::make(
            Card::make(Column::make()->spacing(8.0)->children([
                Text::make('毛玻璃模态面板')->title(),
                Text::make('背后内容被模糊后再叠半透明卡片。')->caption(),
            ]))->background(Color::fromRgba(255, 255, 255, 210))
        )->sigma(18.0)->width(420.0);
        $app->showModal(Modal::make()->title('模态 —— BackdropFilter')->body($panel));

        $samples = [];
        $reasons = [];
        $skipped = 0;
        SurfaceProfile::$on = true;
        SurfaceProfile::reset();

        $total = self::WARMUP + self::FRAMES;
        for ($i = 0; $i < $total; $i++) {
            if ($i === self::WARMUP) {
                SurfaceProfile::reset();
                $samples = [];
                $reasons = [];
                $skipped = 0;
            }
            $skipBefore = $app->pipeline()->paintSkipCount();
            $ts = (float) ($i + 1) * 16.6667;
            $t0 = \hrtime(true);
            $wall->advance();
            $app->frame($ts, $constraints);
            $t1 = \hrtime(true);
            if ($i >= self::WARMUP) {
                $samples[] = $t1 - $t0;
                if ($app->pipeline()->paintSkipCount() !== $skipBefore) {
                    $skipped = $skipped + 1;
                }
                $reason = $app->pipeline()->lastPaintFullReason() ?? 'local';
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
        }
        SurfaceProfile::$on = false;

        return self::report(
            'backdrop',
            '模态 BackdropFilter（1920×1080 壁纸 + 420×面板 sigma 18，每帧改背景小计数 → 局部损伤并入模糊矩形）',
            1920,
            1080,
            1,
            $scale,
            $vw,
            $vh,
            $samples,
            $skipped,
            $reasons,
            SurfaceProfile::$ns,
        );
    }

    /**
     * 场景 4：多窗同动（两个 1280×800 窗口各自满屏动画，同帧顺序驱动）。
     *
     * @return list<string>
     */
    private static function multi(): array
    {
        $openA = self::openWindow('Drift bench scene multi A', 1280, 800);
        $openB = self::openWindow('Drift bench scene multi B', 1280, 800);
        if ($openA === [] || $openB === []) {
            return ['## multi —— 建窗失败或平台没给渲染表面', ''];
        }
        $constraintsA = $openA[2];
        $constraintsB = $openB[2];
        if (!($constraintsA instanceof BoxConstraints) || !($constraintsB instanceof BoxConstraints)) {
            return ['## multi —— 视口约束异常', ''];
        }
        $surfaceA = $openA[1];
        $surfaceB = $openB[1];
        $scale = (float) $openA[3];

        $vwA = $constraintsA->maxWidth;
        $vhA = $constraintsA->maxHeight;
        $vwB = $constraintsB->maxWidth;
        $vhB = $constraintsB->maxHeight;
        $appA = new SceneApplication(new SceneAnim($vwA, $vhA), 'Drift bench multi A');
        $appB = new SceneApplication(new SceneAnim($vwB, $vhB), 'Drift bench multi B');
        $appA->attach($surfaceA, $constraintsA);
        $appB->attach($surfaceB, $constraintsB);

        $stateA = self::findAnimState($appA->root());
        $stateB = self::findAnimState($appB->root());
        if ($stateA === null || $stateB === null) {
            return ['## multi —— 找不到 SceneAnimState', ''];
        }

        $samples = [];
        $reasons = [];
        $skipped = 0;
        SurfaceProfile::$on = true;
        SurfaceProfile::reset();

        $total = self::WARMUP + self::FRAMES;
        for ($i = 0; $i < $total; $i++) {
            if ($i === self::WARMUP) {
                SurfaceProfile::reset();
                $samples = [];
                $reasons = [];
                $skipped = 0;
            }
            $skipA = $appA->pipeline()->paintSkipCount();
            $skipB = $appB->pipeline()->paintSkipCount();
            $ts = (float) ($i + 1) * 16.6667;
            $t0 = \hrtime(true);
            $stateA->advance();
            $stateB->advance();
            $appA->requestPaint();
            $appB->requestPaint();
            $appA->frame($ts, $constraintsA);
            $appB->frame($ts, $constraintsB);
            $t1 = \hrtime(true);
            if ($i >= self::WARMUP) {
                $samples[] = $t1 - $t0;
                if ($appA->pipeline()->paintSkipCount() !== $skipA) {
                    $skipped = $skipped + 1;
                }
                if ($appB->pipeline()->paintSkipCount() !== $skipB) {
                    $skipped = $skipped + 1;
                }
                $reasonA = $appA->pipeline()->lastPaintFullReason() ?? 'local';
                $reasons[$reasonA] = ($reasons[$reasonA] ?? 0) + 1;
                $reasonB = $appB->pipeline()->lastPaintFullReason() ?? 'local';
                $reasons[$reasonB] = ($reasons[$reasonB] ?? 0) + 1;
            }
        }
        SurfaceProfile::$on = false;

        return self::report(
            'multi',
            '多窗同动（两窗各 1280×800 满屏动画，同帧顺序驱动；样本=两窗合计每帧）',
            1280,
            800,
            2,
            $scale,
            $vwA,
            $vhA,
            $samples,
            $skipped,
            $reasons,
            SurfaceProfile::$ns,
        );
    }

    /**
     * 统计 + 落盘（`build/bench-scenes-<name>.json`）。
     *
     * @param list<int> $samples 每帧端到端纳秒
     * @param array<string, int> $reasons 整帧退化原因分布（`local` = 局部帧）
     * @param array<string, int> $stageNs 测期内 `SurfaceProfile::$ns` 累计
     * @return list<string>
     */
    private static function report(
        string $name,
        string $label,
        int $requestedW,
        int $requestedH,
        int $windows,
        float $scale,
        float $viewW,
        float $viewH,
        array $samples,
        int $skipped,
        array $reasons,
        array $stageNs,
        string $note = '',
    ): array {
        $sorted = $samples;
        \sort($sorted);
        $n = \count($sorted);
        $p50 = self::quantile($sorted, 0.50);
        $p95 = self::quantile($sorted, 0.95);
        $max = $n > 0 ? $sorted[$n - 1] : 0;
        $sum = 0;
        foreach ($samples as $s) {
            $sum += $s;
        }
        $meanNs = $n > 0 ? (float) $sum / (float) $n : 0.0;

        $stages = [];
        foreach ($stageNs as $key => $ns) {
            $stages[$key] = $n > 0 ? (float) $ns / (float) $n / 1_000_000.0 : 0.0;
        }
        $presentMs = $stages[FrameStage::PRESENT] ?? 0.0;
        $paintMs = $stages[FrameStage::PAINT] ?? 0.0;
        $beginMs = $stages[FrameStage::BEGIN_FRAME] ?? 0.0;
        $layoutMs = $stages[FrameStage::LAYOUT] ?? 0.0;
        $settleMs = $stages[FrameStage::SETTLE] ?? 0.0;
        $presentShare = $meanNs > 0.0 ? ((float) $presentMs * 1_000_000.0) / $meanNs : 0.0;
        $paintShare = $meanNs > 0.0 ? ((float) $paintMs * 1_000_000.0) / $meanNs : 0.0;

        $lines = [];
        $lines[] = '## ' . $name . ' —— ' . $label;
        if ($note !== '') {
            $lines[] = '   ⚠ 口径：' . $note;
        }
        $lines[] = \sprintf(
            '   请求 %dx%d 逻辑 · 窗口数 %d · 实际视口 %.0fx%.0f 逻辑 · dpr %.2f · 物理 %.0fx%.0f',
            $requestedW,
            $requestedH,
            $windows,
            $viewW,
            $viewH,
            $scale,
            $viewW * $scale,
            $viewH * $scale,
        );
        $lines[] = \sprintf('   样本 %d 帧（预热 %d）· 跳过绘制 %d 次', $n, self::WARMUP, $skipped);
        $lines[] = \sprintf(
            '   帧成本 ms：p50 %s · p95 %s · max %s · mean %s',
            self::ms($p50),
            self::ms($p95),
            self::ms($max),
            \number_format($meanNs / 1_000_000.0, 2, '.', ''),
        );
        $lines[] = \sprintf(
            '   段均值 ms/帧：beginFrame %s · paint %s · present %s · layout %s · settle %s',
            \number_format($beginMs, 2, '.', ''),
            \number_format($paintMs, 2, '.', ''),
            \number_format($presentMs, 2, '.', ''),
            \number_format($layoutMs, 2, '.', ''),
            \number_format($settleMs, 2, '.', ''),
        );
        $lines[] = \sprintf(
            '   present 占比 %s%% · paint 占比 %s%%',
            \number_format($presentShare * 100.0, 1, '.', ''),
            \number_format($paintShare * 100.0, 1, '.', ''),
        );
        $reasonText = [];
        foreach ($reasons as $key => $count) {
            $reasonText[] = $key . ' ' . $count;
        }
        if ($reasonText === []) {
            $reasonText[] = '（无）';
        }
        $lines[] = '   整帧退化原因：' . \implode(' · ', $reasonText);
        $lines[] = '';

        $json = [
            'scene' => $name,
            'label' => $label,
            'requestedWidth' => $requestedW,
            'requestedHeight' => $requestedH,
            'windows' => $windows,
            'scale' => $scale,
            'viewWidth' => $viewW,
            'viewHeight' => $viewH,
            'physicalWidth' => (int) \round($viewW * $scale),
            'physicalHeight' => (int) \round($viewH * $scale),
            'warmup' => self::WARMUP,
            'frames' => $n,
            'skipped' => $skipped,
            'frameMs' => [
                'p50' => $p50 / 1_000_000.0,
                'p95' => $p95 / 1_000_000.0,
                'max' => $max / 1_000_000.0,
                'mean' => $meanNs / 1_000_000.0,
            ],
            'stagesMs' => $stages,
            'presentShare' => $presentShare,
            'paintShare' => $paintShare,
            'reasons' => $reasons,
        ];
        \file_put_contents(
            'build/bench-scenes-' . $name . '.json',
            (string) \json_encode($json, \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT) . "\n",
        );

        return $lines;
    }

    /**
     * 分位数（最近下标，less 插值）。
     *
     * @param list<int> $sorted 已升序
     */
    private static function quantile(array $sorted, float $q): int
    {
        $n = \count($sorted);
        if ($n === 0) {
            return 0;
        }
        $idx = (int) \floor($q * (float) ($n - 1));
        if ($idx < 0) {
            $idx = 0;
        }
        if ($idx >= $n) {
            $idx = $n - 1;
        }

        return $sorted[$idx];
    }

    private static function ms(int $ns): string
    {
        return \number_format((float) $ns / 1_000_000.0, 2, '.', '');
    }

    private static function findAnimState(?Element $root): ?SceneAnimState
    {
        if ($root === null) {
            return null;
        }
        $stack = [$root];
        while ($stack !== []) {
            $el = \array_pop($stack);
            if ($el instanceof StatefulElement) {
                $st = $el->state();
                if ($st instanceof SceneAnimState) {
                    return $st;
                }
            }
            $el->visitChildren(static function (Element $child) use (&$stack): void {
                $stack[] = $child;
            });
        }

        return null;
    }

    private static function findLazyState(?Element $root): ?LazyListState
    {
        if ($root === null) {
            return null;
        }
        $stack = [$root];
        while ($stack !== []) {
            $el = \array_pop($stack);
            if ($el instanceof StatefulElement) {
                $st = $el->state();
                if ($st instanceof LazyListState) {
                    return $st;
                }
            }
            $el->visitChildren(static function (Element $child) use (&$stack): void {
                $stack[] = $child;
            });
        }

        return null;
    }

    private static function findWallpaperState(?Element $root): ?SceneWallpaperState
    {
        if ($root === null) {
            return null;
        }
        $stack = [$root];
        while ($stack !== []) {
            $el = \array_pop($stack);
            if ($el instanceof StatefulElement) {
                $st = $el->state();
                if ($st instanceof SceneWallpaperState) {
                    return $st;
                }
            }
            $el->visitChildren(static function (Element $child) use (&$stack): void {
                $stack[] = $child;
            });
        }

        return null;
    }
}
