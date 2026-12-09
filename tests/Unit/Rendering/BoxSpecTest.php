<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Rendering\BoxSpec;
use Drift\Rendering\BoxStyle;
use Drift\Rendering\Color;
use Drift\Rendering\DashPattern;
use Drift\Rendering\Gradient;

/**
 * `BoxSpec`：盒样式的**声明层**（A177），每根轴都必须能表达"没设"。
 *
 * ## 为什么要有这一层
 *
 * 两态（`BoxStyle` 一个类型既当声明又当值）时，"没设"只能借 `0.0` / `null` 兼职，
 * 于是两条相反的坏行为同时成立：
 *
 * | 写法 | 旧结果 | 后果 |
 * |---|---|---|
 * | `Card + ->radius(0)` | 静默变 2.0 | "我要直角"表达不出来，不报错 |
 * | `Card + ->radius(12)` | 底与边一起变 null | 只想改圆角，整块卡片变白 |
 *
 * 两条都不是"少一个 API"，是**同一根轴缺一个状态**。所以判据落在三态上，而不是
 * 落在"`Card` 有没有主题默认"上。
 *
 * ## 判据清单
 *
 * ① 未设 ⇒ 解析结果恒等于基线（`none()` 是零成本路径的前提）；
 * ② 明确 0 ≠ 没设（`radius(0)` / `borderWidth(0)` 都要落到解析值）；
 * ③ 每根轴只改自己（`->radius(12)` 不许动底与边）；
 * ④ 底是**一维**：只设实色 ⇒ 基线的渐变被清掉（否则实色永远看不见）；
 * ⑤ 每个 `with*()` 都参与 `resolve()`（反射完整性 —— 新加一根轴忘了合并是最常见的漏）。
 */
final class BoxSpecTest extends SmokeTestCase
{
    /** 一份"每根轴都有值"的基线：漏合并的轴在它上面一眼能看出来 */
    private static function theme(): BoxStyle
    {
        return new BoxStyle(
            Color::fromRgb(250, 250, 250),
            Color::fromRgb(10, 10, 10),
            1.0,
            2.0,
            Gradient::vertical([Color::white(), Color::black()]),
            new DashPattern(6.0, 4.0),
            Gradient::horizontal([Color::white(), Color::black()]),
        );
    }

    /**
     * 每个 `with*()` 一行：[声明, 期望解析结果的摘要]。
     *
     * @return array<string, array{0: callable(): BoxSpec}>
     */
    private static function cases(): array
    {
        $grad = Gradient::vertical([Color::fromRgb(1, 2, 3), Color::fromRgb(4, 5, 6)]);

        return [
            'withBackground' => [static fn(): BoxSpec => BoxSpec::none()->withBackground(Color::fromRgb(9, 9, 9))],
            'withBackgroundGradient' => [static fn(): BoxSpec => BoxSpec::none()->withBackgroundGradient($grad)],
            'withBorder' => [static fn(): BoxSpec => BoxSpec::none()->withBorder(Color::fromRgb(9, 9, 9), 3.0)],
            'withBorderGradient' => [static fn(): BoxSpec => BoxSpec::none()->withBorderGradient($grad, 3.0)],
            'withBorderDash' => [static fn(): BoxSpec => BoxSpec::none()->withBorderDash(new DashPattern(2.0, 2.0))],
            'withRadius' => [static fn(): BoxSpec => BoxSpec::none()->withRadius(9.0)],
        ];
    }

    /** ① 未设 ⇒ 恒等：`resolve()` 只在有声明时才可能改变结果 */
    public function testNothingDeclaredResolvesToBaseline(): void
    {
        $theme = self::theme();
        $resolved = BoxSpec::none()->resolve($theme);

        check(
            'BoxSpec · 一个轴都没设 ⇒ 解析结果等于基线（逐字段）',
            $resolved->equals($theme),
            self::dump($resolved),
        );
        check('BoxSpec · none() 就是 isBlank()', BoxSpec::none()->isBlank());
    }

    /** ⑤ 反射完整性：每个 `with*()` 都必须让解析结果偏离基线 */
    public function testEveryWithMethodReachesResolve(): void
    {
        $declared = [];
        foreach ((new \ReflectionClass(BoxSpec::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (\str_starts_with($method->name, 'with') && !\str_starts_with($method->name, 'without')) {
                $declared[] = $method->name;
            }
        }
        \sort($declared);

        $covered = \array_keys(self::cases());
        \sort($covered);

        check(
            'BoxSpec · 表覆盖全部 with*()（新增一根轴必须补一行）',
            $declared === $covered,
            \sprintf('%d 个 / 表 %d 行；缺 %s；多 %s',
                \count($declared),
                \count($covered),
                \implode(',', \array_diff($declared, $covered)),
                \implode(',', \array_diff($covered, $declared))),
        );

        $theme = self::theme();
        $wrong = [];
        foreach (self::cases() as $name => [$factory]) {
            if ($factory()->resolve($theme)->equals($theme)) {
                $wrong[] = $name;
            }
        }
        check(
            'BoxSpec · 每个 with*() 都参与 resolve()（漏一根轴 ⇒ 那个修饰静默失效）',
            $wrong === [],
            '漏：' . \implode(',', $wrong),
        );
    }

    /**
     * ② 明确 0 ≠ 没设 —— 这就是本轮立项的那条 bug。
     *
     * ★ 两个方向都要：`radius(0)` 必须落到 0，`borderWidth(0)` 必须让边框消失。
     *   只测"能设成非零"的话，两态实现照样全绿。
     */
    public function testExplicitZeroIsNotUnset(): void
    {
        $theme = self::theme();

        $square = BoxSpec::none()->withRadius(0.0)->resolve($theme);
        check(
            'BoxSpec · ->radius(0) 解析成 0.0，不回退基线的 2.0',
            $square->radius === 0.0,
            'r=' . (string) $square->radius,
        );
        check(
            'BoxSpec · ->radius(0) 不是"没设"（isBlank 为假）',
            BoxSpec::none()->withRadius(0.0)->isBlank() === false,
        );

        $noBorder = BoxSpec::none()->withBorder(Color::fromRgb(9, 9, 9), 0.0)->resolve($theme);
        check(
            'BoxSpec · ->border($c, 0.0) 是明确无边框（hasBorder 假）',
            $noBorder->hasBorder() === false,
            'w=' . (string) $noBorder->borderWidth,
        );
    }

    /**
     * ③ 每根轴只改自己 —— `Card + ->radius(12)` 曾经让底与边一起变 null。
     */
    public function testOneAxisDoesNotDisturbOthers(): void
    {
        $theme = self::theme();
        $rounded = BoxSpec::none()->withRadius(12.0)->resolve($theme);

        check(
            'BoxSpec · ->radius(12) 只改圆角，底色 / 边框 / 渐变全部来自基线',
            $rounded->radius === 12.0
                && $rounded->background !== null
                && $rounded->background == $theme->background
                && $rounded->hasBorder()
                && $rounded->borderDash === $theme->borderDash
                && $rounded->backgroundGradient == $theme->backgroundGradient,
            self::dump($rounded),
        );

        // 只改图案：颜色与宽度取基线（`->borderDash()` 的语义就是"只改图案"）
        $dashed = BoxSpec::none()->withBorderDash(new DashPattern(2.0, 2.0))->resolve($theme);
        check(
            'BoxSpec · 只设虚线 ⇒ 颜色与宽度仍取基线（"只改图案"不是"整条边重来"）',
            $dashed->borderWidth === 1.0
                && $dashed->borderColor !== null
                && $dashed->borderColor == $theme->borderColor
                && $dashed->borderDash?->on === 2.0,
            self::dump($dashed),
        );
    }

    /**
     * ④ 底是**一维**：只设实色 ⇒ 基线的渐变必须让位。
     *
     * ★ 逐轴 `??` 会让"基线有渐变 + 声明有实色"解析成两者都在，而 `backgroundPaint()`
     *   先看渐变 ⇒ 用户设的实色**永远画不出来**，不报错。所以这一维整维替换。
     */
    public function testBackgroundIsOneDimension(): void
    {
        $theme = self::theme();
        $solid = BoxSpec::none()->withBackground(Color::fromRgb(9, 9, 9))->resolve($theme);

        check(
            'BoxSpec · 只设实色 ⇒ 基线渐变被清掉（否则实色永远看不见）',
            $solid->backgroundGradient === null
                && $solid->background !== null
                && $solid->background->equals(Color::fromRgb(9, 9, 9)),
            self::dump($solid),
        );

        $grad = BoxSpec::none()
            ->withBackgroundGradient(Gradient::vertical([Color::white(), Color::black()]))
            ->resolve($theme);
        check(
            'BoxSpec · 只设渐变 ⇒ 基线实色不再保留（同一维不叠两份）',
            $grad->background === null && $grad->backgroundGradient !== null,
            self::dump($grad),
        );
    }

    private static function dump(BoxStyle $s): string
    {
        return \sprintf(
            'bg=%s w=%.6g r=%.6g grad=%s dash=%s',
            $s->background === null ? 'null' : 'set',
            $s->borderWidth,
            $s->radius,
            $s->backgroundGradient === null ? 'null' : 'set',
            $s->borderDash === null ? 'null' : 'set',
        );
    }
}
