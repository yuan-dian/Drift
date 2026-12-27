<?php
declare(strict_types=1);

namespace App\Showcase\Pages;
use Drift\Widget\Page;
use Drift\Routing\NavItem;
use Drift\Widget\IconName;
use App\Showcase\Pages\Base\ShowcasePage;
use Drift\Geometry\EdgeInsets;
use Drift\Rendering\BoxShadow;
use Drift\Rendering\Color;
use Drift\Rendering\Elevation;
use Drift\Widget\Animation\AnimatedBox;
use Drift\Widget\Animation\AnimatedOpacity;
use Drift\Widget\Animation\AnimationController;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\ButtonVariant;
use Drift\Widget\Card;
use Drift\Widget\Column;
use Drift\Widget\Animation\Curve;
use Drift\Widget\Divider;
use Drift\Widget\Expanded;
use Drift\Widget\Progress;
use Drift\Widget\Row;
use Drift\Widget\ScrollView;
use Drift\Widget\SizedBox;
use Drift\Widget\Text;
use Drift\Widget\Widget;
use Drift\Widget\Wrap;

/**
 * 动画 Motion—— `AnimationController` + `Curve` 的第一个消费者。
 *
 * ★ **这一页存在的理由**：框架能力**没有消费者 = 未实现**。
 *   `AnimationController::tick()` 若只被 smoke 夹具调到，它仍然是"一段没人用的
 *   算术"；进了示例台才有"每帧真的变了"这件事。
 *
 * ★ **演示的正是曲线的差别**：两个控制器**同时长**，一个 `easeOutCubic`、一个 `linear`，
 *   同一个按钮一起 `forward()` ⇒ 两条进度条分开跑，一眼看出"快起慢收"是什么。
 */
final class MotionPage extends ShowcasePage
{
    public static function route(): NavItem
    {
        return new NavItem(
            'motion',
            '动画 Motion',
            IconName::Play,
            self::class,
            static fn(): Widget|Page => new self(),
        );
    }

    /** 单程时长（毫秒）—— 与 15ms 帧间隔配得起（≈40 帧） */
    private const DURATION_MS = 600.0;

    private AnimationController $eased;

    private AnimationController $linear;

    /** `AnimatedOpacity` 的目标不透明度（应用侧全部的代码就是改这个字段） */
    private float $fadeTarget = 1.0;

    /**
     * 点了多少次「淡出」/「淡入」—— **这不是装饰，是判据**。
     *
     * ★ 存在的理由：真机上反复报"要点两次才变淡"。有了这个计数，
     *   一眼就能分开两种完全不同的故障：
     *   - 点一次**数字就变 1**、画面没动 ⇒ 点击进了回调，问题在动画/绘制；
     *   - 点一次**数字还是 0** ⇒ 事件根本没到按钮，问题在输入路由。
     *   没有它，两种故障看起来一模一样，只能靠猜（而抓图会给陈旧帧）。
     */
    private int $fadeClicks = 0;

    /** 「悬停卡片」的进入态 —— `AnimatedBox` 应用侧全部的代码就是改这一个 bool */
    private bool $panelHovered = false;

    /** 悬停派发次数（与 `$fadeClicks` 同用：分开"回调没到"与"动画没动"两种故障） */
    private int $panelEnters = 0;

    public function initState(): void
    {
        $this->eased = AnimationController::make(self::DURATION_MS)->curve(Curve::easeOutCubic());
        $this->linear = AnimationController::make(self::DURATION_MS);
    }

    /**
     * 每帧推进的入口。
     *
     * ★ **不许短路**：两个控制器都得收到这一帧，否则"第二个永远卡在起点"
     *   （与 `AppShell::tickAnimations()` 不短路同一个理由）。
     * ★ 返回值直接喂 `wantsFrame()` ⇒ 两个都跑完就没人返回 true ⇒ 帧时钟停摆。
     */
    public function tickFrame(float $timestampMs): bool
    {
        $busy = false;

        if ($this->eased->tick($timestampMs)) {
            $busy = true;
        }

        if ($this->linear->tick($timestampMs)) {
            $busy = true;
        }

        if ($busy) {
            $this->markDirty();
        }

        return $busy;
    }

    public function build(BuildContext $ctx): Widget
    {
        return Card::make(ScrollView::make($this->body()))->paddingAll(0.0);
    }

    private function body(): Widget
    {
        $easedValue = $this->eased->value();
        $linearValue = $this->linear->value();

        return Column::make()->spacing(12.0)->padding(EdgeInsets::all(20.0))->children([
            Text::make('动画 Motion')->title(),
            Text::make('控制器不持时钟、不读环境时钟：推进靠 State::tickFrame() 注入的帧时间戳 ⇒ 同一棵树在解释器与 AOT 真机里推进完全一致。跑完自动停，帧时钟停摆、空闲 CPU 归零。')
                ->caption(),

            // ── 操作条 ──
            Wrap::make()->runSpacing(8.0)->spacing(8.0)->children([
                Button::make('播放')
                    ->variant(ButtonVariant::Primary)
                    ->onPressed(function (): void {
                        $this->eased->forward();
                        $this->linear->forward();
                        $this->markDirty();
                    }),
                Button::make('倒放')
                    ->onPressed(function (): void {
                        $this->eased->reverse();
                        $this->linear->reverse();
                        $this->markDirty();
                    }),
                Button::make('跳到 0.5')
                    ->onPressed(function (): void {
                        $this->eased->jumpTo(0.5);
                        $this->linear->jumpTo(0.5);
                        $this->markDirty();
                    }),
                Button::make('停')
                    ->onPressed(function (): void {
                        $this->eased->stop();
                        $this->linear->stop();
                        $this->markDirty();
                    }),
            ]),

            // ── 两条同时长、不同曲线的进度条 ──
            Text::make('同时长（600ms）、不同曲线')->heading(),
            Row::make()->spacing(8.0)->children([
                Text::make('easeOutCubic'),
                Expanded::make(Progress::make($easedValue)),
                Text::make($this->percent($easedValue)),
            ]),
            Row::make()->spacing(8.0)->children([
                Text::make('linear '),
                Expanded::make(Progress::make($linearValue)),
                Text::make($this->percent($linearValue)),
            ]),
            Text::make('缓动值喂的是控件的**数值入口**（这里是 Progress::value）—— 要让"整棵子树一起动"，用下一节的 AnimatedOpacity（层合成语义早已具备：Canvas::pushLayer / RenderBox::setCompose）。')
                ->caption(),

            Divider::make(),

            // ── 动画值进布局：宽度跟着跑 ──
            Text::make('值进布局：盒子宽度跟着动画')->heading(),
            // ★ 只定 `width`：**不定 `height`** —— 高度一旦小于子内容（本例是
            //   Card 里的字），`RenderText` 就会报「画出的尺寸超出父容器给的可用空间」
            //   并 Fatal 掉整帧（真机现象：点进本页，界面一动不动，也没报错）。
            //   高度让给内容。
            Card::make(Text::make('滑动块'))->width(80.0 + 160.0 * $easedValue),
            Text::make('宽度 = 80 + 160 × 缓动值 ⇒ 每帧一次重排重画，肉眼可见"盒子变宽"。')
                ->caption(),

            Divider::make(),

            // ── 隐式动画：只写目标值 ──
            Text::make('隐式动画：只写目标值')->heading(),
            Wrap::make()->runSpacing(8.0)->spacing(8.0)->children([
                Button::make('淡出')->onPressed(function (): void {
                    $this->fadeTarget = 0.25;
                    ++$this->fadeClicks;
                    $this->markDirty();
                }),
                Button::make('淡入')->onPressed(function (): void {
                    $this->fadeTarget = 1.0;
                    ++$this->fadeClicks;
                    $this->markDirty();
                }),
            ]),
            AnimatedOpacity::make(
                $this->fadeTarget,
                Card::make(Text::make('这块卡片的不透明度由 AnimatedOpacity 追过去'))
            ),
            Text::make(\sprintf('点击 %d 次 · 目标 %.2f', $this->fadeClicks, $this->fadeTarget))
                ->caption(),
            Text::make('应用侧只改一个字段：没有时长、没有控制器、没有 setState 循环。每帧只写盒的合成槽 ⇒ 不重建、不重排，代价是一次 pushLayer()。')
                ->caption(),

            // ★ `AnimatedBox` 与上面那个是两条路：`AnimatedOpacity` 只动合成槽，
            //   这里是**全部修饰**走同一条 `t`。故意把三个维一起改（内距 = 几何、
            //   底色 / 投影 = 绘制、上浮 = 合成）⇒ 一眼看得出"同时到位"而不是
            //   "边距先到、颜色后到"。
            AnimatedBox::make(
                Text::make('悬停在上面：内距 / 圆角 / 底色 / 投影 / 上浮一起追过去')
            )
                ->hover(function (bool $entered): void {
                    $this->panelHovered = $entered;
                    ++$this->panelEnters;
                    $this->markDirty();
                })
                ->paddingAll($this->panelHovered ? 14.0 : 8.0)
                ->radius($this->panelHovered ? 12.0 : 4.0)
                ->background(Color::fromHex($this->panelHovered ? '#EAF1FE' : '#F7F8FA'))
                ->border(Color::fromHex('#D8DEE9'), 1.0)
                ->shadow(BoxShadow::elevation($this->panelHovered ? Elevation::Raised : Elevation::Flat))
                ->translate(0.0, $this->panelHovered ? -2.0 : 0.0),
            Text::make(\sprintf(
                'AnimatedBox · 悬停进入 %d 次 · 内距目标 %.0f。同一条 t 驱动：内距是几何维（重排），'
                    . '底色 / 投影是绘制维（只重画），上浮是合成维（连缓存都不丢）。',
                $this->panelEnters,
                $this->panelHovered ? 14.0 : 8.0,
            ))->caption(),

            Divider::make(),

            // ── 读数 ──
            Text::make('读数')->heading(),
            Text::make(sprintf(
                '线性 t = %.3f ｜ 缓动值 = %.3f ｜ 在跑：%s',
                $this->eased->progress(),
                $easedValue,
                $this->eased->isAnimating() ? '是' : '否',
            ))->body(),
            Text::make('「倒放」按剩余距离缩时长（速度恒定）：从 0.6 回 0 只跑 0.6×600ms —— 回退是取消，不是重播。')
                ->caption(),
        ]);
    }

    private function percent(float $value): string
    {
        return sprintf('%d%%', (int) round($value * 100.0));
    }
}
