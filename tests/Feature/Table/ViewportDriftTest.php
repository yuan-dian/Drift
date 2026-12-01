<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Table;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Widget\Table\Table;

/**
 * 视口**高度**的约束反馈：首帧只能拿窗口高当上界，实测比它矮就要重算行窗口。
 *
 * 宽度早就在对账（`builtViewportW`），高度一直没有 —— 因为两个数常一起漂：
 * 默认布局里表格比窗口窄，宽漂移顺手把高度也带正了。**全宽 + 限高**（主内容
 * 区占满宽、下面还有状态栏）才露出真形态：宽不漂 ⇒ 不重建 ⇒ 行窗口按窗口高
 * 造，虚拟化静默打折（造 6 行只为看 2 行），且没有任何报错。
 */
final class ViewportDriftTest extends SmokeTestCase
{
    public function testHeightDriftRebuildsRowWindow(): void
    {
        // `cacheExtent(0)`：窗口边界可精确断言（默认缓冲带会让"造了几行"取决于它）
        $el = Fixtures::mount(Fixtures::build(50)->cacheExtent(0.0));
        $state = Fixtures::stateOf($el);

        check(
            '挂载后按 ctx 高（240）造窗口：6 行',
            $state?->createdRows() === 6,
            \sprintf('createdRows=%s', \var_export($state?->createdRows(), true)),
        );

        // 模拟"表格在卡片里只剩 120 高"：宽不变，只有高变
        $box = $el->effectiveBox();
        $box?->layout(BoxConstraints::tight(new Size(Fixtures::VIEW_W, 120.0)));

        $drift = $state?->pollConstraintDrift();

        check(
            '高从 240 变 120 ⇒ 判定漂移（不静默按窗口高造行）',
            $drift !== null && \str_contains($drift, '高'),
            \sprintf('drift=%s', \var_export($drift, true)),
        );

        // 重建 + 重排后窗口按实测高算：(120 − 32) / 40 ⇒ 3 行
        $el->rebuild();
        $el->effectiveBox()?->layout(BoxConstraints::tight(new Size(Fixtures::VIEW_W, 120.0)));

        check(
            '重建后行窗口按实测高：3 行（不是 6）',
            $state?->createdRows() === 3,
            \sprintf('createdRows=%s', \var_export($state?->createdRows(), true)),
        );

        check(
            '行窗口收敛后不再报漂移（否则每帧重建）',
            $state?->pollConstraintDrift() === null,
            \sprintf('drift=%s', \var_export($state?->pollConstraintDrift(), true)),
        );

        $this->flushChecks();
    }

    /**
     * 视口高**无界**（表格在 `ScrollView` 里，主轴跟随内容）时不能报漂移。
     *
     * ★ 这条守的是两侧口径必须一致：build 侧把"无界"当作拿不到上界而退回窗口尺寸，
     *   poll 侧若把它折算成一个具体值，就会每帧判漂移 ⇒ 每帧重建，节点表一路上涨
     *   而画面看起来没变（多窗交错录制那条判据就是这么红的）。
     */
    public function testUnboundedHeightIsNotDrift(): void
    {
        $el = Fixtures::mount(Fixtures::build(50));
        $state = Fixtures::stateOf($el);

        $el->effectiveBox()?->layout(BoxConstraints::loose(new Size(Fixtures::VIEW_W, \INF)));

        check(
            '高约束无界 ⇒ 不报漂移（与 build 侧同一口径）',
            $state?->pollConstraintDrift() === null,
            \sprintf('drift=%s', \var_export($state?->pollConstraintDrift(), true)),
        );

        $this->flushChecks();
    }

    public function testWidthDriftStillReported(): void
    {
        $el = Fixtures::mount(Fixtures::build(50));
        $state = Fixtures::stateOf($el);

        $el->effectiveBox()?->layout(BoxConstraints::tight(new Size(200.0, Fixtures::VIEW_H)));

        $drift = $state?->pollConstraintDrift();

        check(
            '宽从 320 变 200 ⇒ 仍然判定漂移（原判据没被高度分支挤掉）',
            $drift !== null && \str_contains($drift, '宽'),
            \sprintf('drift=%s', \var_export($drift, true)),
        );

        $this->flushChecks();
    }

    /** `Table` 的声明面没被顺手改坏（这条判据只用它的 `cacheExtent`） */
    public function testFixtureShape(): void
    {
        check('Fixtures::build() 产出 Table', Fixtures::build(1) instanceof Table, '');

        $this->flushChecks();
    }
}
