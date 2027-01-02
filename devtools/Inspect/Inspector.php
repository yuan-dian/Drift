<?php
declare(strict_types=1);

namespace Drift\DevTools\Inspect;

use Drift\App\Application;
use Drift\DevTools\Debug\FrameRecord;
use Drift\DevTools\Debug\Recorder;
use Drift\DevTools\Session\History;
use Drift\Geometry\Rect;
use Drift\Layout\RenderBox;
use Drift\Rendering\Canvas;
use Drift\Rendering\ColorToken;
use Drift\Rendering\Paint;
use Drift\Text\TextMetricsProvider;
use Drift\Theme\ThemeData;
use Drift\Widget\Element;

/**
 * 真机侧的检查器叠加：布局边界层、盒模型四层、重绘彩虹、性能 HUD 与选中摘要。
 *
 * ## 只做 Web 给不了的三件事
 *
 * 实时、不切窗口、多窗空间关系。树、面板、搜索、请求列表都不在这里 —— 那些在
 * Web 上做得更好，重复一遍只会得到两份会漂的实现（`evidence-model.md` 边界表）。
 *
 * ## 层与前置条件
 *
 * - `bounds` / `repaint` / `perf`：不需要选中。`repaint` 按盒身份着彩虹色，重建节点加粗；
 *   `perf` 在右上角报最近帧耗时、重建与最新损伤区，并描出局部损伤矩形。
 * - `box-model` / `hud`：需要先 `highlight`（选中一个节点），否则该层如实不画。
 *
 * ## 为什么读活树而不是读几何记录
 *
 * 记录只留最近 60 帧有变化的节点：live 宿主空闲时帧号照常推进，几秒后叠加要问的
 * 节点就"落在窗口外"，画面上会突然什么都不剩。而叠加层的边际价值恰恰是"现在"。
 * 代价是它与 `boxModel()` 不是同一次读取 —— 所以 `BoxLayers` 的字段名对齐
 * `boxModel()`，判据用"同一帧两边逐值相同"把它们钉在一起，而不是靠注释约定。
 *
 * ## 记账
 *
 * `paint()` 返回"这一帧真的画了东西吗"。开着但一个盒都不在视口里、或 `box-model`
 * 开着却没有选中节点，都如实返回 `false` —— 让 `overlayDrawn('inspect')` 停在
 * 上一次成功那一帧，与高亮同一套语义（请求了 ≠ 上屏了）。
 */
final class Inspector
{
    /** 支持的层；顺序即绘制顺序（先淡后浓，重绘线在填充之上，HUD 压在最上） */
    public const array LAYERS = ['bounds', 'box-model', 'repaint', 'perf', 'hud'];

    /** 没有选中节点就没有意义的层。输出层用它决定提示哪一句，别在视图里再写一遍层名 */
    public const array NEEDS_SELECTION = ['box-model', 'hud'];

    /** @var array<string, bool> */
    private array $layers = ['bounds' => false, 'box-model' => false, 'repaint' => false, 'perf' => false, 'hud' => false];

    /** repaint 层最近一次绘制的统计（与像素同源；`repaintValues()` 读它） */
    private array $repaintFacts = ['boxes' => 0, 'boundaries' => 0, 'rebuilt' => 0];

    private readonly Label $labels;

    /**
     * 上一帧的几何签名（视口 + 选中盒尺寸）。
     *
     * 文字只在"这一帧与上一帧同尺寸"时标：拖动窗口 / 动画期间每帧尺寸都变，
     * 每帧都标就等于每帧往度量缓存里灌新键 —— 那是无界增长。静止之后的第一帧
     * 立刻补上，静态页（只有一帧）也不会漏（`null` 视为稳定）。
     */
    private ?string $stable = null;

    /** 这一帧实际标了哪些标签（判据读它，与像素同源） @var list<array{node: int, text: string}> */
    private array $labelFacts = [];

    public function __construct()
    {
        $this->labels = new Label();
    }

    private ?Application $app = null;

    private ?Recorder $recorder = null;

    private ?History $history = null;

    /**
     * 装上叠加层。装的一刻会排一帧（叠加层绕过 `setState`，不排就永远等下一次输入）。
     *
     * ★ 闭包捕获 `$this`：`src` 只持一个 `\Closure`，不认识 `Inspector` —— 结构断言
     *   "`src` 不得引用 `Drift\DevTools\`"因此仍然成立。
     */
    public function attach(Application $app, Recorder $recorder): void
    {
        $this->app = $app;
        $this->recorder = $recorder;
        $this->history = new History($recorder);
        $app->setDebugOverlay(fn(Canvas $canvas): bool => $this->paint($canvas));
    }

    public function detach(): void
    {
        $app = $this->app;
        $this->app = null;
        $this->recorder = null;
        $this->history = null;
        // 摘也要请求一帧：否则屏幕上那层会一直留到下一次输入（叠加层不标脏）。
        $app?->setDebugOverlay(null);
    }

    public function attached(): bool
    {
        return $this->app !== null;
    }

    /**
     * 覆盖式设置开关（`[]` = 全关）。
     *
     * @param list<string> $layers
     * @return list<string> 实际生效的层
     * @throws \InvalidArgumentException 出现不认识的层名
     */
    public function setLayers(array $layers): array
    {
        $unknown = \array_values(\array_diff($layers, self::LAYERS));
        if ($unknown !== []) {
            throw new \InvalidArgumentException(\sprintf(
                '未知的叠加层：%s（可用：%s）',
                \implode(', ', $unknown),
                \implode(', ', self::LAYERS),
            ));
        }

        $next = \array_fill_keys(self::LAYERS, false);
        foreach ($layers as $layer) {
            $next[$layer] = true;
        }
        $this->layers = $next;
        // 开关变了要重画：叠加层绕过 `setState`，静止的树不会自己再画一遍。
        $this->app?->requestOverlayRepaint();

        return $this->enabled();
    }

    /** @return list<string> */
    public function enabled(): array
    {
        $on = [];
        foreach (self::LAYERS as $layer) {
            if ($this->layers[$layer]) {
                $on[] = $layer;
            }
        }

        return $on;
    }

    public function paint(Canvas $canvas): bool
    {
        $app = $this->app;
        $recorder = $this->recorder;
        if ($app === null || $recorder === null) {
            return false;
        }

        $roots = $app->treeRoots();
        if ($roots === []) {
            $this->repaintFacts = ['boxes' => 0, 'boundaries' => 0, 'rebuilt' => 0];

            return false;
        }

        $viewport = $this->viewport($roots) ?? Rect::zero();
        $theme = $app->theme();
        $selected = $this->selected($roots, $recorder);
        $chain = $this->chainIds($selected);
        $record = $recorder->frame($recorder->lastFrameId());
        $this->repaintFacts = ['boxes' => 0, 'boundaries' => 0, 'rebuilt' => 0];

        // 稳定帧才标文字：几何签名 = 视口尺寸 + 选中盒尺寸。拖窗口时它每帧都变，
        // 于是拖动期间只有框、没有数字（本来也来不及看），停下来立刻补。
        $signature = self::signature($viewport, $selected);
        $annotate = $this->stable === null || $this->stable === $signature;
        $this->stable = $signature;
        $this->labelFacts = [];

        $drew = false;
        if ($this->layers['bounds']) {
            $drew = $this->paintBounds($canvas, $roots, $viewport, $theme, $chain, $selected, $annotate) || $drew;
        }
        if ($this->layers['box-model'] && $selected !== null) {
            $box = $selected->effectiveBox();
            $drew = ($box !== null && $this->paintBoxModel($canvas, $box, $theme, $viewport, $annotate)) || $drew;
        }
        if ($this->layers['repaint']) {
            $drew = $this->paintRepaint($canvas, $roots, $viewport, $record) || $drew;
        }
        if ($this->layers['perf']) {
            $perf = $this->perfValues();
            // 损伤框先画、性能面板后画：面板压在最上面，不被 Warning 描边划过文字。
            $drew = $this->paintDamage($canvas, $perf['damage'] ?? null, $theme, $viewport) || $drew;
            $drew = PerfHud::paint($canvas, $viewport, $perf, $theme, $app->metrics()) || $drew;
        }
        if ($this->layers['hud'] && $selected !== null) {
            $drew = Hud::paint(
                $canvas,
                $viewport,
                $this->hudData($recorder, $selected, $app->debugPickArmed(), $viewport),
                $theme,
                $app->metrics(),
            ) || $drew;
        }

        return $drew;
    }

    /**
     * HUD 这一帧展示的数值；没有选中时 `type` 为 null。
     *
     * 渲染与数据同一份：`paint()` 用它，`inspect` 回执也用它。判据拿它与
     * `Recorder::stats()`、`BoxLayers::of()` 逐值比，而不是另算一遍。
     *
     * @return array<string, mixed>
     */
    public function hudValues(): array
    {
        $app = $this->app;
        $recorder = $this->recorder;
        if ($app === null || $recorder === null) {
            return [];
        }

        $roots = $app->treeRoots();
        $selected = $roots === [] ? null : $this->selected($roots, $recorder);
        // 与绘制共用同一份视口推导；HUD 这里要的是"没采到就是 null"，
        // 绘制要的是"没有视口就当零尺寸"，各自兜底，不各算一遍。
        $viewport = $this->viewport($roots);

        return $this->hudData($recorder, $selected, $app->debugPickArmed(), $viewport);
    }

    /**
     * 性能 HUD 这一帧展示的数值（不依赖选中）。
     *
     * 帧成本取 `Recorder::frames()` 最近 `PerfHud::WINDOW` 帧；损伤区取
     * `Pipeline::lastPaintRegion()`（`Frame` 定稿后的最终区域，含整帧退化），
     * 整帧原因取 `Pipeline::lastPaintFullReason()`。
     * `paint()` 与 `inspect` 回执共用本方法，不各算一份。
     *
     * @return array<string, mixed>
     */
    public function perfValues(): array
    {
        $app = $this->app;
        $recorder = $this->recorder;
        if ($app === null || $recorder === null) {
            return [];
        }

        return PerfHud::values(
            $recorder,
            $app->pipeline()->lastPaintRegion(),
            $app->frameBudgetMs(),
            $app->pipeline()->lastPaintFullReason(),
        );
    }

    /**
     * repaint 层最近一次绘制的统计（盒子数 / 重绘边界数 / 本帧重建节点数）。
     *
     * 与像素同源：`paintRepaint()` 边画边记，`inspect` 回执读它；层关掉时归零。
     *
     * @return array{boxes: int, boundaries: int, rebuilt: int}
     */
    public function repaintValues(): array
    {
        return $this->repaintFacts;
    }

    /**
     * 重绘彩虹：给活树里每个有尺寸的盒描一圈按身份着色的细边。
     *
     * - 普通盒：1px、半透明（数量多，只做背景参考）；
     * - `RepaintBoundary`：2px、更实（层缓存的单位）；
     * - 上一完成帧重建过的节点：2.5px、满透明（`FrameRecord::$rebuilt`，与因果记录同源）。
     *
     * 与 `bounds` 层同一套去重（一个盒可能被多个 Stateless 元素报到）与视口裁剪；
     * 不做文字标签（彩虹层回答"重绘边界在哪、谁变了"，尺寸去 `bounds` / `hud` 看）。
     *
     * @param list<Element> $roots
     */
    private function paintRepaint(Canvas $canvas, array $roots, Rect $viewport, ?FrameRecord $record): bool
    {
        $seen = [];
        $boxes = 0;
        $boundaries = 0;
        $rebuilt = 0;
        $drew = false;

        foreach ($roots as $root) {
            foreach ($this->walk($root) as $element) {
                $box = $element->effectiveBox();
                if ($box === null) {
                    continue;
                }
                $boxId = \spl_object_id($box);
                if (isset($seen[$boxId])) {
                    continue;
                }
                $seen[$boxId] = true;

                $layers = BoxLayers::of($box);
                if ($layers === null) {
                    continue;
                }
                $b = $layers['border'];
                $rect = new Rect($b['x'], $b['y'], $b['w'], $b['h']);
                if ($rect->intersect($viewport)->isEmpty()) {
                    continue;
                }

                $node = (int) $element->debugId;
                $isBoundary = $box->isRepaintBoundary();
                $wasRebuilt = $node > 0 && $record !== null && $record->rebuilt($node);
                $seed = $node > 0 ? $node : $boxId;
                $alpha = $wasRebuilt ? 255 : ($isBoundary ? 235 : 140);
                $width = $wasRebuilt ? 2.5 : ($isBoundary ? 2.0 : 1.0);
                $canvas->drawRect($rect, Palette::rainbow($seed, $alpha, $width));

                ++$boxes;
                if ($isBoundary) {
                    ++$boundaries;
                }
                if ($wasRebuilt) {
                    ++$rebuilt;
                }
                $drew = true;
            }
        }

        $this->repaintFacts = ['boxes' => $boxes, 'boundaries' => $boundaries, 'rebuilt' => $rebuilt];

        return $drew;
    }

    /**
     * 描出最近绘制帧的局部损伤矩形（整帧 / 未采集时不描，摘要由性能面板给）。
     *
     * @param mixed $damage `PerfHud::values()['damage']`
     */
    private function paintDamage(Canvas $canvas, mixed $damage, ThemeData $theme, Rect $viewport): bool
    {
        if (!\is_array($damage) || ($damage['full'] ?? false) === true) {
            return false;
        }
        $rects = \is_array($damage['rects'] ?? null) ? $damage['rects'] : [];
        if ($rects === []) {
            return false;
        }

        $paint = Palette::damage($theme);
        $drew = false;
        foreach ($rects as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $rect = new Rect(
                (float) ($item['x'] ?? 0.0),
                (float) ($item['y'] ?? 0.0),
                (float) ($item['w'] ?? 0.0),
                (float) ($item['h'] ?? 0.0),
            );
            if ($rect->isEmpty() || $rect->intersect($viewport)->isEmpty()) {
                continue;
            }
            $canvas->drawRect($rect, $paint);
            $drew = true;
        }

        return $drew;
    }

    /** HUD 唯一数据入口：路径只有这里取得到（History 是会话层的东西）。 */
    private function hudData(
        Recorder $recorder,
        ?Element $selected,
        bool $picking,
        ?Rect $viewport,
    ): array {
        $path = $selected === null || $this->history === null
            ? null
            : $this->history->pathOf($selected->debugId);

        return Hud::values($recorder, $selected, $picking, $viewport, $path);
    }

    /**
     * 全体盒的边界。容器淡、叶子浓、选中链满 —— 与前端的判据只有一份（A81）。
     *
     * 成本是遍历整棵树（每节点一次 `effectiveBox()` + 一遍子节点判容器），只在
     * 这一层真打开时才跑。别把它接进任何"每帧都要"的路径。
     *
     * 尺寸文字只标**选中的那一个**：链上祖先的尺寸 HUD 里有，而"每个框都标字"
     * 在密集界面上会糊成一片、还会把度量缓存灌满（见 {@see Label} 类注释）。
     *
     * @param list<Element> $roots
     * @param array<int, true> $chain
     */
    private function paintBounds(
        Canvas $canvas,
        array $roots,
        Rect $viewport,
        ThemeData $theme,
        array $chain,
        ?Element $selected,
        bool $annotate,
    ): bool {
        // 一个 Element 的 `effectiveBox()` 会下沉到子盒（Stateless 自己没有盒）⇒
        // 同一个盒会被好几个 Element 报到。不去重就是同一个位置叠画三四遍，
        // 看起来"这一块特别浓"，而原因和节点结构毫无关系。
        $seen = [];
        $drew = false;

        foreach ($roots as $root) {
            foreach ($this->walk($root) as $element) {
                $box = $element->effectiveBox();
                if ($box === null) {
                    continue;
                }

                $boxId = \spl_object_id($box);
                if (isset($seen[$boxId])) {
                    continue;
                }
                $seen[$boxId] = true;

                $layers = BoxLayers::of($box);
                if ($layers === null) {
                    continue;
                }

                $b = $layers['border'];
                $rect = new Rect($b['x'], $b['y'], $b['w'], $b['h']);
                if ($rect->intersect($viewport)->isEmpty()) {
                    // 视口外的盒不画：它们只会被裁掉，白花一次遍历的绘制。
                    continue;
                }

                $inChain = isset($chain[\spl_object_id($element)]);
                if ($inChain) {
                    $paint = Palette::boundsChain($theme);
                } else {
                    $alpha = $this->hasBoxChild($element) ? Palette::BOUNDS_CONTAINER : Palette::BOUNDS_LEAF;
                    $paint = Palette::boundsPlain($theme, $alpha);
                }

                $canvas->drawRect($rect, $paint);

                // 选中的那一个：外圈底色 + 尺寸读数。外圈是为了在浅色内容上也跳出来
                // （单靠 Warning 描边会糊），读数是为了不用回头去看 HUD。
                if ($element === $selected) {
                    $canvas->drawRect(Label::halo($rect), Paint::stroke($theme->color(ColorToken::Surface)->withAlpha(200), 1.0), 1.0);
                    if ($annotate) {
                        $text = Label::size($rect->width, $rect->height);
                        if ($this->labels->paint($canvas, $rect, $text, $theme, $this->metrics(), $viewport) !== null) {
                            $this->labelFacts[] = ['node' => (int) $element->debugId, 'text' => $text];
                        }
                    }
                }
                $drew = true;
            }
        }

        return $drew;
    }

    private function paintBoxModel(Canvas $canvas, RenderBox $box, ThemeData $theme, Rect $viewport, bool $annotate): bool
    {
        $layers = BoxLayers::of($box);
        if ($layers === null) {
            return false;
        }

        $b = $layers['border'];
        $border = new Rect($b['x'], $b['y'], $b['w'], $b['h']);
        $c = $layers['content'];
        $content = new Rect($c['x'], $c['y'], $c['w'], $c['h']);
        $m = $layers['margin'];
        $bw = $layers['borderWidth'];

        // margin：border box 向外扩
        $marginBox = new Rect(
            $border->left - $m['l'],
            $border->top - $m['t'],
            $border->width + $m['l'] + $m['r'],
            $border->height + $m['t'] + $m['b'],
        );
        $drew = $this->fillRings($canvas, $marginBox, $border, Palette::margin($theme));

        // border：跨在边线上（内外各一半）—— 本项目的 border 是描边，不占布局空间，
        // 要让它"厚度 = borderWidth"，环就只能这么放。
        if ($bw > 0.0) {
            $half = $bw / 2.0;
            $outer = new Rect($border->left - $half, $border->top - $half, $border->width + $bw, $border->height + $bw);
            $inner = new Rect($border->left + $half, $border->top + $half, $border->width - $bw, $border->height - $bw);
            $drew = $this->fillRings($canvas, $outer, $inner, Palette::border($theme)) || $drew;
        }

        // padding：border box 内缘到 content
        $padInner = $bw > 0.0
            ? new Rect($border->left + $bw / 2.0, $border->top + $bw / 2.0, $border->width - $bw, $border->height - $bw)
            : $border;
        $drew = $this->fillRings($canvas, $padInner, $content, Palette::padding($theme)) || $drew;

        // content：整块填充（最淡），一眼能看出"内容实际占多少"
        // padding 挤爆尺寸时 content 宽高会是非正数，那时这一块不存在 —— 不能算画过。
        if ($content->width > 0.0 && $content->height > 0.0) {
            $canvas->drawRect($content, Palette::content($theme));
            $drew = true;
        }

        if ($annotate) {
            $this->annotateLayers($canvas, $border, $content, $layers, $theme, $viewport);
        }

        return $drew;
    }

    /**
     * 在四层环上标数值：padding 四边与 border 宽。
     *
     * 只标**非零**的那些 —— `padding: 0` 写成 `0` 与不写是同一件事，还多四块小牌子
     * 压在内容上。margin 不标：它常是单边值（贴边对齐），标出来会跑到兄弟节点身上。
     *
     * @param array<string, mixed> $layers {@see BoxLayers::of()}
     */
    private function annotateLayers(
        Canvas $canvas,
        Rect $border,
        Rect $content,
        array $layers,
        ThemeData $theme,
        Rect $viewport,
    ): void {
        /** @var array{l: float, t: float, r: float, b: float} $pad */
        $pad = $layers['padding'];
        $metrics = $this->metrics();
        $midX = $border->left + $border->width / 2.0;
        $midY = $border->top + $border->height / 2.0;

        // 上 / 下：贴 content 的上（下）边，横向居中于 border 框
        $slots = [
            ['t', new Rect($midX - 1.0, $content->top - 2.0, 2.0, 2.0)],
            ['b', new Rect($midX - 1.0, $content->bottom() + 1.0, 2.0, 2.0)],
            ['l', new Rect($content->left - 2.0, $midY - 1.0, 2.0, 2.0)],
            ['r', new Rect($content->right() + 1.0, $midY - 1.0, 2.0, 2.0)],
        ];
        foreach ($slots as [$side, $anchor]) {
            $value = (float) $pad[$side];
            if ($value <= 0.0) {
                continue;
            }
            $this->labels->paint($canvas, $anchor, Label::value($value), $theme, $metrics, $viewport);
        }

        $bw = (float) $layers['borderWidth'];
        if ($bw > 0.0) {
            $anchor = new Rect($border->left + 1.0, $border->top + 1.0, 2.0, 2.0);
            $this->labels->paint($canvas, $anchor, 'b ' . Label::value($bw), $theme, $metrics, $viewport);
        }
    }

    /** 外框减内框的四条边；厚度非正的边不出矩形（否则会画出零宽的高亮线） */
    private function fillRings(Canvas $canvas, Rect $outer, Rect $inner, Paint $paint): bool
    {
        $pieces = [
            new Rect($outer->left, $outer->top, $outer->width, $inner->top - $outer->top),
            new Rect($outer->left, $inner->bottom(), $outer->width, $outer->bottom() - $inner->bottom()),
            new Rect($outer->left, $inner->top, $inner->left - $outer->left, $inner->height),
            new Rect($inner->right(), $inner->top, $outer->right() - $inner->right(), $inner->height),
        ];

        $drew = false;
        foreach ($pieces as $piece) {
            if ($piece->width > 0.0 && $piece->height > 0.0) {
                $canvas->drawRect($piece, $paint);
                $drew = true;
            }
        }

        return $drew;
    }

    /**
     * 视口只在这里从主树推导；`null` = 没有可用的视口尺寸。
     *
     * @param list<Element> $roots
     */
    private function viewport(array $roots): ?Rect
    {
        if ($roots === []) {
            return null;
        }
        $size = $roots[0]->effectiveBox()?->size();
        if ($size === null) {
            return null;
        }

        return new Rect(0.0, 0.0, $size->width, $size->height);
    }

    /** 这一帧的几何签名：视口 + 选中盒的尺寸。同签名 = 静止，可以标文字。 */
    private static function signature(Rect $viewport, ?Element $selected): string
    {
        $sig = \sprintf('%.2f,%.2f', $viewport->width, $viewport->height);
        $size = $selected?->effectiveBox()?->size();

        return $size === null ? $sig . '|-' : \sprintf('%s|%.2f,%.2f', $sig, $size->width, $size->height);
    }

    private function metrics(): TextMetricsProvider
    {
        return $this->app?->metrics() ?? throw new \LogicException('叠加层没有应用：metrics 取不到');
    }

    /**
     * 这一帧实际标出的标签（节点号 + 文案）。
     *
     * 与像素同源：`paint()` 用它往画布上写，判据读它 —— 不另算一份"该标哪些"。
     *
     * @return list<array{node: int, text: string}>
     */
    public function labels(): array
    {
        return $this->labelFacts;
    }

    /**
     * @param list<Element> $roots
     */
    private function selected(array $roots, Recorder $recorder): ?Element
    {
        $node = $this->history?->highlightedNode() ?? 0;
        if ($node <= 0) {
            return null;
        }

        return Element::findInRoots($roots, $node, fn(Element $e): bool => $recorder->owns($e));
    }

    /**
     * 选中链：选中节点 + 祖先。子孙不豁免 —— 那是 Web 上"选中一个容器看里面"的场景，
     * 真机叠加已经有 `bounds` 层画全体，不需要第二份标记。
     *
     * @return array<int, true>
     */
    private function chainIds(?Element $selected): array
    {
        $chain = [];
        for ($cursor = $selected; $cursor !== null; $cursor = $cursor->parent()) {
            $chain[\spl_object_id($cursor)] = true;
        }

        return $chain;
    }

    private function hasBoxChild(Element $element): bool
    {
        $found = false;
        $element->visitChildren(function (Element $child) use (&$found): void {
            if (!$found && $child->effectiveBox()?->hasSize() === true) {
                $found = true;
            }
        });

        return $found;
    }

    /** @return \Generator<int, Element> */
    private function walk(Element $element): \Generator
    {
        yield $element;

        $children = [];
        $element->visitChildren(function (Element $child) use (&$children): void {
            $children[] = $child;
        });

        foreach ($children as $child) {
            yield from $this->walk($child);
        }
    }
}
