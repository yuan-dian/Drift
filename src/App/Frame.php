<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Core\Pipeline;
use Drift\Errors;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\DamageRegion;
use Drift\Geometry\Rect;
use Drift\Layout\LayoutSelfCheck;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderObject;
use Drift\Rendering\DisplayList;
use Drift\Rendering\FrameStage;
use Drift\Rendering\RecordingCanvas;
use Drift\Rendering\RenderSurface;
use Drift\Rendering\Scene;
use Drift\Rendering\SurfaceProfile;
use Drift\Widget\ConstraintObserver;
use Drift\Widget\Element;
use Drift\Widget\StatefulElement;
use Throwable;

/**
 * 一帧：flush 脏 Element → layout → paint → present。
 * 不拥有循环：等待由 Platform::waitEvents() 给，编排由 EventLoop 做；
 * 本类只是被告知该跑一帧时把三段按顺序做一遍（测试可手动驱动任意帧序列）。
 * @api platform
 */
final class Frame
{
    /**
     * 帧内约束反馈的轮数上限。正常 2 轮（首轮不知道约束 / 约束刚变），
     * 4 轮是防御上限：超了就是 builder 在"按约束返回又改变约束"地打转。
     */
    private const int MAX_CONSTRAINT_ROUNDS = 4;

    private bool $laidOut = false;

    /** 是否成功上过一帧（首帧整帧损伤） */
    private bool $painted = false;

    /** 本帧所属的管线（构造参数，见构造器注）；量具与"像素脏了没"都读它 */
    private readonly Pipeline $pipeline;

    /**
     * 上一次 layout 用的约束，摊平存四个 float（不包成 ?BoxConstraints）：AOT 下可选对象
     * 字段退化成 Variant，相等判断变慢且类型不确定，这里只做相等判断无需对象。
     *
     * 叫 `prev*` 而不是 `last*`：比的是**输入**（约束）变没变，不是"上一帧看到了什么"。
     *   `last*` 在本类已被禁用 —— 那种观测位每加一个失效源就要回来改读侧，漏一次就是
     *   静默漏画一帧（见 A107）。
     */
    private float $prevMinWidth = 0.0;

    private float $prevMaxWidth = 0.0;

    private float $prevMinHeight = 0.0;

    private float $prevMaxHeight = 0.0;

    /** @internal 量具：paint 段真跑 / 整段跳过，值住 Pipeline */

    public function __construct(
        private readonly RenderSurface $surface,
        ?Pipeline $pipeline = null,
    ) {
        // Frame 不是树节点：构造时把管线钉死，run() 的记账与门控不读
        // Pipeline::current()（多应用交错时那可能是另一个应用的）。
        // 可选参数：测试里 new Frame($surface) 各自独立跑帧，落到游离管线，不必改 smoke。
        $this->pipeline = $pipeline ?? Pipeline::detached();
    }

    /** 约束与上一帧是否不同（没排过 ⇒ 一定不同 ⇒ 必须排） */
    private function constraintsChanged(BoxConstraints $constraints): bool
    {
        return !$this->laidOut
            || $this->prevMinWidth !== $constraints->minWidth
            || $this->prevMaxWidth !== $constraints->maxWidth
            || $this->prevMinHeight !== $constraints->minHeight
            || $this->prevMaxHeight !== $constraints->maxHeight;
    }

    /**
     * 本帧 settle 是否有事可做 —— 无事则整段跳过（含浮层那棵第二根树）。
     * 三条来源都汇成一个登记位：`markDirty()`（setState）、`bumpStructure()`（节点增删）、
     * `bumpLayoutEpoch()`（换盒）。写侧置位、settle 处清位 —— 新增来源只改写侧。
     */
    private function needsSettle(): bool
    {
        return $this->pipeline->pendingBuild();
    }

    /**
     * 跑一帧。
     * @param BoxConstraints $constraints 表面给出的约束（通常 = 表面尺寸的紧约束）
     * @param float $timestampMs 帧时间戳，由 FrameClock 注入，不读环境时钟
     * @param list<\Drift\App\OverlayEntry> $overlays 已由 OverlayLayout::placeOverlays() 算好 x/y
     * @return bool 本帧真的 paint + present 了吗（false = 整段跳过，或 paint 抛异常）。
     *         返回 false 时屏幕是上一帧内容 —— 这是设计意图，不是失败。
     * 浮层的布局段不在本类：settle 与 paint 在 Frame，layout 在
     * OverlayLayout::placeOverlays()（要锚点与客户区尺寸，锚点住 FocusManager）；
     * Frame 只拿到算好的 $e->x/$e->y，画时 translate 过去。
     * @api
     */
    public function run(
        Element $root,
        BoxConstraints $constraints,
        float $timestampMs,
        array $overlays = [],
        ?\Closure $afterPaint = null,
    ): bool {
        // ① settle → ② layout → ②c 约束反馈：约束**真变了**就同帧再来一轮。
        // 稳态 1 轮；只有 LayoutBuilder / 按真实尺寸分窗口的容器会多一轮（上限见常量）。
        // 收敛完才 paint ⇒ 不存在"先画错的版式、下一帧再跳一下"的中间态（commit 原子）。
        $didRebuild = false;
        $layoutRan = false;
        // 本帧是否从根整树重排（整树 ⇒ 整帧重绘）；局部边界重排为 false（A54）。
        $layoutFull = false;
        $drift = '';
        /** @var list<string> $seenDrifts 本帧见过的漂移描述（A→B→A 的重复即震荡） */
        $seenDrifts = [];
        $round = 0;

        for ($round = 1; ; $round++) {
            // ① 帧末统一重建：派发中途的 setState 只标脏。
            // 异常从子树一路冒到帧末（沿途无 ErrorBoundary 捕获）⇒ 不吞：吞掉就是窗口冻结在上一帧且不报错。
            // 分段计时（SurfaceProfile，默认关）。
            $prof = SurfaceProfile::$on;
            $t = $prof ? \hrtime(true) : 0;
            try {
                // 第 1 轮按序号跳过；收敛轮必然刚标过脏，settle 是这一轮的全部意义。
                if ($round > 1 || $this->needsSettle()) {
                    $this->pipeline->bumpSettleRun();
                    // 先清位：settle 期间再标脏的，留给下一帧（宁可多跑一轮，不静默漏）
                    $this->pipeline->clearPendingBuild();
                    $didRebuild = $root->settle() || $didRebuild;
                    foreach ($overlays as $e) {
                        // 浮层各自的帧末重建；任一浮层重建 ⇒ 本帧不能跳过 layout
                        $didRebuild = ($e->element?->settle() ?? false) || $didRebuild;
                    }
                } else {
                    // 树与上一帧逐位相同 ⇒ 既不重建也不挂接（判据见 needsSettle()）
                    $this->pipeline->bumpSettleSkip();
                }
            } catch (Throwable $e) {
                // 只留崩溃现场；错误仍按 G2 响亮失败，落盘失败由黑匣子自己吞掉。
                $detail = Errors::describe($e);
                $this->pipeline->blackBox()->noteFailure('settle', $detail);
                Errors::report(sprintf(
                    '帧循环：未捕获异常冒到帧末（沿途无错误边界）—— %s',
                    $detail,
                ));
            }
            if ($prof) {
                SurfaceProfile::add(FrameStage::SETTLE, \hrtime(true) - $t);
            }

            // ② layout
            // 必须用 effectiveBox() 而不是 renderObject()：应用根常是 StatelessWidget，
            // 自己没有盒、只有底下的 Column 有；用 renderObject() 拿 null ⇒ 直接返回
            // ⇒ 整屏空白且不报错（不画任何东西也不算违反）。
            // 每轮都重取：settle 可能换了盒（新盒 size 恒 null ⇒ 命中测试全落空）。
            $box = $root->effectiveBox();
            if ($box === null) {
                return false; // 整棵子树没有任何可绘制内容（例如空页）⇒ 这一帧无事可做
            }

            $t = $prof ? \hrtime(true) : 0;
            // 纯动画帧跳过 layout：前提是 layout() 是纯函数，由 LayoutSelfCheck 守。
            // 整树重排：首帧 / 根约束变 / 结构变化 / 根换盒（`pendingLayout`）/ 约束反馈轮 /
            // 自校验开着。其余情况只重排 `Pipeline` 脏表里的重排边界（A54）。
            $fullLayout = $round > 1
                || !$this->laidOut
                || $this->constraintsChanged($constraints)
                || $this->pipeline->pendingLayout()
                || LayoutSelfCheck::$on;
            $hasDirty = $this->pipeline->hasDirtyLayout();

            if ($fullLayout || $hasDirty) {
                $layoutRan = true;
                if ($fullLayout) {
                    $layoutFull = true;
                    $this->laidOut = true;
                    $this->pipeline->clearPendingLayout();
                    $this->prevMinWidth = $constraints->minWidth;
                    $this->prevMaxWidth = $constraints->maxWidth;
                    $this->prevMinHeight = $constraints->minHeight;
                    $this->prevMaxHeight = $constraints->maxHeight;
                    // 整树布局可能改任意盒的位置 ⇒ 整帧重绘。
                    $this->pipeline->noteFullDamage();
                }

                try {
                    // 顶层 `layout()` 自己会收口重排边界（见 RenderBox::flushDirtyLayout()）。
                    $box->layout($constraints);
                } catch (Throwable $e) {
                    $detail = Errors::describe($e);
                    $this->pipeline->blackBox()->noteFailure('layout', $detail);
                    Errors::report(sprintf(
                        '帧循环：layout 阶段未捕获异常（沿途无错误边界）—— %s',
                        $detail,
                    ));
                    // 局部重排中途失败：脏状态不完整，下一帧整树重排。
                    $this->pipeline->noteFullLayout();
                }
            }
            if ($prof) {
                SurfaceProfile::add(FrameStage::LAYOUT, \hrtime(true) - $t);
            }

            // ②c 约束反馈：布局之后才知道"这层实际拿到多大"。变了 ⇒ 同帧重建。
            // 表通常为空（只有登记过的节点），不遍历树、不 instanceof 具体控件。
            $drift = '';
            foreach ($this->pipeline->constraintObservers() as $observer) {
                if (!$observer instanceof ConstraintObserver) {
                    continue;
                }

                $reported = $observer->pollConstraintDrift();
                if ($reported !== null && $reported !== '') {
                    $drift = $reported;
                }
            }

            if ($drift === '') {
                break;
            }

            // 有界 + 震荡检测：A→B→A 会让同一句描述重复出现，那比"轮数用光"更能说明问题。
            $repeated = \in_array($drift, $seenDrifts, true);
            if ($round >= self::MAX_CONSTRAINT_ROUNDS || $repeated) {
                $detail = sprintf(
                    '一帧内布局约束反馈跑了 %d 轮仍未收敛%s：%s。',
                    $round,
                    $repeated ? '（检测到震荡：同一句漂移重复出现）' : '（轮数上限）',
                    $drift,
                );
                // 黑匣子是帧内唯一可回看的通道：这条以前只进日志与 stderr，
                // 真机上"布局排了好几遍"在 `debug` 里看不见。
                $this->pipeline->blackBox()->noteRecoverable($detail);

                Errors::report(
                    $detail
                        . "\n" . '修法：检查 LayoutBuilder 的 builder 是否返回了"尺寸又反过来依赖约束"的子树'
                        . '（A→B→A 震荡），或把分支条件改成只依赖约束本身的稳定判据。',
                    Errors::DIAGNOSTIC,
                );

                break;
            }

            $seenDrifts[] = $drift;
        }

        $this->pipeline->noteConstraintRounds($round);

        // ②b 布局自校验（默认关，build/layout.check 存在时开）
        // 必须放在**最后一轮** layout 之后：它用同一约束再排一次，排在前面等于替真实帧排两遍。
        // 只覆盖主树：浮层 layout 在 OverlayLayout::placeOverlays()（要锚点与客户区尺寸），自校验看不见。
        LayoutSelfCheck::maybeCheck($box, $constraints);

        // ③ paint → ④ present（有门控）
        // 判据两条，缺一条就是一类静默（都有真实通道）：
        //   ① 本帧 layout 跑过 —— 几何变必重画，也覆盖首帧；
        //   ② 有人登记过要重画：主树像素（`setCompose()` / `setOffset()` / `setBase()` /
        //      `setBarOpacity()` / `tickAnimations()` 都走 `bumpPaintEpoch()` 置位）或
        //      树外合成（浮层增删 / 焦点环 / 调试叠加 / 面板落后，写侧举手）。
        // 登记制：写侧置位、画成清位。`Frame` 只问"有没有人举手"，新增失效源只改写侧。
        if (
            !$layoutRan
            && !$this->pipeline->pendingPaint()
            && !$this->pipeline->pendingComposite()
        ) {
            $this->pipeline->bumpPaintSkip();

            return false;
        }

        // 先清位再画：绘制期间新增的登记留给下一帧（帧内举手不被本帧吞掉）。
        // 画失败则把两位补回来 —— 屏幕可能只上了半帧（或没 endFrame），必须重画。
        $this->pipeline->clearPendingPaint();
        $this->pipeline->clearPendingComposite();
        $damage = $this->pipeline->takeDamage();
        // 整帧退化的原因：一条链选出一个（`null` = 局部帧），`$region` 由它派生 ——
        // 不再另维护布尔 `$full`，免得「布尔说整帧、原因说局部」各说一套。
        $fullReason = null;
        if (!$this->painted) {
            $fullReason = Pipeline::FULL_FIRST;
        } elseif ($layoutFull) {
            $fullReason = Pipeline::FULL_LAYOUT;
        } elseif (!$this->surface->supportsDamage()) {
            $fullReason = Pipeline::FULL_UNSUPPORTED;
        } elseif ($damage->isEmpty()) {
            $fullReason = Pipeline::FULL_DAMAGE_EMPTY;
        } elseif ($damage->isFull()) {
            $fullReason = Pipeline::FULL_DAMAGE_FULL;
        }

        // 本段只算「画」自己（录 DisplayList + 重放 + afterPaint）：beginFrame 与 endFrame
        // 各自单独计时（FrameStage::BEGIN_FRAME / PRESENT），并从本段扣除。同一次耗时
        // 记两处会让各段之和超过帧耗时，`unattributedMs()` 被 clamp 成 0，「段外」就消失了。
        $t = $prof ? \hrtime(true) : 0;
        $beginNs = 0;
        $presentNs = 0;
        $painted = false;
        try {
            // ① 录制本帧场景：主树 + 浮层，写进新 DisplayList（不碰表面）。
            $caps = $this->surface->capabilities();
            $recorder = new RecordingCanvas(new DisplayList(), $caps);
            $box->paintComposed($recorder);

            // 浮层画在主树之后，按栈顺序逐层 —— 绘制顺序即层叠，不引入 z-index。
            // scrim 不在这里画：模态遮罩由 ModalHost 自绘，再画一次会双绘。
            foreach ($overlays as $e) {
                $popupBox = $e->element?->effectiveBox();
                if ($popupBox !== null && $popupBox->hasSize()) {
                    $recorder->save();
                    $recorder->translate($e->x, $e->y);
                    $popupBox->paintComposed($recorder);
                    $recorder->restore();
                }
            }
            $recorder->assertFrameBalanced();
            $list = $recorder->displayList();

            // 背景模糊会采样已画像素：只有损伤碰到某个背景模糊矩形时，才把它整块并入
            // 损伤（它采样到的像素变了 ⇒ 整块输出要重画；互相重叠的模糊块要闭包传播）。
            // 损伤碰不到任何模糊矩形 ⇒ 原局部损伤即可（A324 起；以前一律退整帧）。
            // 含模糊却定不了界（自定义层等）才退回整帧并记 backdrop-blur。
            if ($fullReason === null && $list->containsOp(DisplayList::OP_BLUR_BACKDROP)) {
                $backdrops = $list->backdropRects();
                if ($backdrops === null) {
                    $fullReason = Pipeline::FULL_BACKDROP_BLUR;
                } elseif ($backdrops !== []) {
                    $damage = self::expandDamageForBackdrops($damage, $backdrops);
                }
            }
            $region = $fullReason !== null ? DamageRegion::full() : $damage;
            $scene = new Scene($list, $region);

            // ② 开始帧（按损伤清底色）→ 按损伤裁剪重放场景。
            $tb = $prof ? \hrtime(true) : 0;
            $canvas = $this->surface->beginFrame($timestampMs, $region);
            if ($prof) {
                $beginNs = \hrtime(true) - $tb;
                SurfaceProfile::add(FrameStage::BEGIN_FRAME, $beginNs);
            }
            $scene->replay($canvas);

            // 登记最终损伤区与整帧原因给调试叠加读（afterPaint 里用）；放在重放成功之后，
            // 半途抛错的帧不留下"像是画成了"的记录。
            $this->pipeline->notePaintRegion($region, $fullReason);

            // ③ afterPaint：树与浮层画完、endFrame 之前，给应用级叠加一个口子
            // （焦点环：不侵入控件，一次覆盖全仓可聚焦点；调试叠加只上屏）。
            // 局部帧按损伤裁剪：叠加不参与损伤登记（变更由壳举手走整帧），
            // 稳态只需在损伤区内重画 —— 否则半透明描边会在旧像素上反复叠加。
            if ($afterPaint !== null) {
                if ($region->isFull()) {
                    $afterPaint($canvas);
                } else {
                    $canvas->pushClipRegion($region);
                    $afterPaint($canvas);
                    $canvas->popClip();
                }
            }

            // 帧末自证：直接画路径没有录制侧的深度计数兜底。
            $canvas->assertFrameBalanced();
            $tp = $prof ? \hrtime(true) : 0;
            $this->surface->endFrame();
            if ($prof) {
                $presentNs = \hrtime(true) - $tp;
                SurfaceProfile::add(FrameStage::PRESENT, $presentNs);
            }
            $this->painted = true;
            $painted = true;
        } catch (Throwable $e) {
            // 画布是原生资源，异常路径上没人贴屏也就没人释放 ⇒ 必须显式丢弃。
            $this->surface->discardFrame();
            // 补回登记位：这一帧的像素不可信，下一帧必须重画。
            $this->pipeline->markNeedsPaint();
            $this->pipeline->markNeedsComposite();
            $detail = Errors::describe($e);
            $this->pipeline->blackBox()->noteFailure('paint', $detail);
            Errors::report(sprintf(
                '帧循环：paint 阶段未捕获异常（沿途无错误边界）—— %s',
                $detail,
            ));
        }

        if ($painted) {
            $this->pipeline->bumpPaintRun();
        }

        if ($prof) {
            // 扣除式：异常路径只扣实际跑到的段（初值 0）；总和仍 ≤ 帧耗时，「段外」账才对得上。
            SurfaceProfile::add(FrameStage::PAINT, \max(0, \hrtime(true) - $t - $beginNs - $presentNs));
        }

        return $painted;
    }

    /**
     * 损伤碰到背景模糊矩形时把该矩形整块并入（闭包：模糊输出也可能被别的模糊采样）。
     *
     * @param list<Rect> $backdrops
     */
    private static function expandDamageForBackdrops(DamageRegion $damage, array $backdrops): DamageRegion
    {
        $maxRounds = \count($backdrops) + 1;
        for ($round = 0; $round < $maxRounds; ++$round) {
            $added = false;
            foreach ($backdrops as $br) {
                $touches = false;
                foreach ($damage->rects as $r) {
                    if ($r->overlaps($br)) {
                        $touches = true;
                        break;
                    }
                }
                if (!$touches) {
                    continue;
                }
                $covered = false;
                foreach ($damage->rects as $r) {
                    if ($r->left <= $br->left && $r->top <= $br->top
                        && $r->right() >= $br->right() && $r->bottom() >= $br->bottom()) {
                        $covered = true;
                        break;
                    }
                }
                if ($covered) {
                    continue;
                }
                $damage = $damage->with($br);
                $added = true;
            }
            if (!$added) {
                break;
            }
        }

        return $damage;
    }
}
