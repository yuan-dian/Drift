<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Widget;

use Drift\Dev\Tests\Support\Semantics;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Layout\RenderIcon;
use Drift\Rendering\Color;
use Drift\Rendering\Path;
use Drift\Widget\Column;
use Drift\Widget\Icon;
use Drift\Widget\IconName;
use Drift\Widget\IconSet;
use Drift\Widget\Semantics\SemanticsBuilder;

/**
 * 图标控件（Icon / IconName / IconSet）。
 *
 * 判据（与 `tools/smoke.php` 图标段一致）：
 *   ① 形状只用 Path ⇒ 软光栅也画得出；
 *   ② 固定正方形 16×16，不撑满父约束（最容易的失败是"被父约束撑满"）；
 *   ③ 像素：Menu 画出了墨（三条横线）；
 *   ④ 枚举与数据表一一对应：漏一项 ⇒ 空 Path ⇒ 静默不画（最隐蔽的失败）；
 *   ⑤ 装饰性叶子：不进语义树。
 *
 * ★ 像素走共享 `spinCanvas()`；语义走共享 `Semantics::element()`。
 */
final class IconTest extends SmokeTestCase
{
    public function testIconMountsRenderIconAndKeepsSquareSize(): void
    {
        $ctx = smokeContext();
        $icRoot = Icon::make(IconName::Menu, 16.0)->createElement();
        $icRoot->mount(null, $ctx);
        $icBox = $icRoot->effectiveBox();
        check('Icon · 挂载即建出 RenderIcon', $icBox instanceof RenderIcon);
        $icBox?->layout(BoxConstraints::loose(new Size(80.0, 80.0)));
        check(
            'Icon · 固定正方形 16×16（不撑满父约束）',
            $icBox?->size()?->width === 16.0 && $icBox?->size()?->height === 16.0,
        );

        $this->flushChecks();
    }

    public function testIconMenuDrawsInk(): void
    {
        $ctx = smokeContext();
        $icBox = Icon::make(IconName::Menu, 16.0)->createElement();
        $icBox->mount(null, $ctx);
        $icBox->effectiveBox()?->layout(BoxConstraints::loose(new Size(80.0, 80.0)));

        $icCanvas = spinCanvas($icBox->effectiveBox(), 16, 16);
        $icInk = 0;
        for ($yy = 0; $yy < 16; $yy++) {
            for ($xx = 0; $xx < 16; $xx++) {
                if (!$icCanvas->pixelAt($xx, $yy)->equals(Color::white())) {
                    $icInk++;
                }
            }
        }
        check('Icon · Menu 画出了墨（三条横线）', $icInk > 0, 'ink=' . $icInk);

        $this->flushChecks();
    }

    public function testIconEveryNameHasPath(): void
    {
        // 枚举与数据表一一对应：漏一项 ⇒ 空 Path ⇒ 静默不画（最隐蔽的失败）
        $icMissing = [];
        foreach (IconName::cases() as $icName) {
            if (IconSet::path($icName, 16.0)->isEmpty()) {
                $icMissing[] = $icName->value;
            }
        }
        check(
            'Icon · 每个 IconName 都有图形数据（空 Path = 静默不画）',
            $icMissing === [],
            'missing=' . implode(',', $icMissing),
        );

        $this->flushChecks();
    }

    public function testIconNotInSemanticsTree(): void
    {
        $icTree = SemanticsBuilder::build([
            Semantics::element(
                Column::make()->children([
                    Icon::make(IconName::Search),
                ]),
            )],
        );
        check('Sem · Icon 不进语义树（装饰性叶子）', $icTree->count() === 0, 'count=' . $icTree->count());

        $this->flushChecks();
    }

    /**
     * 自绘图标：归一化 0..1 路径必须被乘到 `$size` 才画得出来。
     *
     * ★ 判据用**墨量下限**而不是"有墨"：不缩放时三条横线全挤在左上角一个像素里，
     *   `ink > 0` 照样绿 —— 那是最容易漏过的假绿。
     */
    public function testCustomPathIconScalesToSizeAndDrawsInk(): void
    {
        $glyph = Path::create();
        foreach ([0.28, 0.5, 0.72] as $yy) {
            $glyph->moveTo(0.2, $yy)->lineTo(0.8, $yy);
        }

        $root = Icon::path($glyph, 16.0)->createElement();
        $root->mount(null, smokeContext());
        $box = $root->effectiveBox();
        check('Icon · 自绘路径挂载即建出 RenderIcon', $box instanceof RenderIcon);
        $box?->layout(BoxConstraints::loose(new Size(80.0, 80.0)));
        check(
            'Icon · 自绘路径同样固定 16×16',
            $box?->size()?->width === 16.0 && $box?->size()?->height === 16.0,
        );

        $canvas = spinCanvas($box, 16, 16);
        $ink = 0;
        for ($yy = 0; $yy < 16; $yy++) {
            for ($xx = 0; $xx < 16; $xx++) {
                if (!$canvas->pixelAt($xx, $yy)->equals(Color::white())) {
                    $ink++;
                }
            }
        }
        check(
            'Icon · 自绘路径按 size 缩放（未缩放会只剩左上角一个像素）',
            $ink >= 20,
            'ink=' . $ink,
        );

        check(
            'Icon · 自绘路径没有内置图标名（iconName 为 null）',
            Icon::path($glyph, 16.0)->iconName() === null,
        );

        $this->flushChecks();
    }

    /**
     * `Icon::svg()`：标准 SVG 图标数据（viewBox 方格）按 size 缩放并画出墨。
     */
    public function testSvgIconScalesViewBoxToSizeAndDrawsInk(): void
    {
        // 24 方格里 y=12 的一条横线（x 从 4 到 20）⇒ 16px 图标上落在 y≈8、横向 2.7..13.3
        $widget = Icon::svg('M 4 12 L 20 12', 16.0, 24.0);
        $root = $widget->createElement();
        $root->mount(null, smokeContext());
        $box = $root->effectiveBox();
        check('Icon · SVG 数据挂载即建出 RenderIcon', $box instanceof RenderIcon);
        $box?->layout(BoxConstraints::loose(new Size(80.0, 80.0)));
        check(
            'Icon · SVG 数据固定 16×16（viewBox 24 换算成 0..1 再乘 size）',
            $box?->size()?->width === 16.0 && $box?->size()?->height === 16.0,
        );

        $canvas = spinCanvas($box, 16, 16);
        $ink = 0;
        for ($yy = 0; $yy < 16; $yy++) {
            for ($xx = 0; $xx < 16; $xx++) {
                if (!$canvas->pixelAt($xx, $yy)->equals(Color::white())) {
                    $ink++;
                }
            }
        }
        check('Icon · SVG 数据按 size 画出墨（横线）', $ink >= 15, 'ink=' . $ink);
        check('Icon · SVG 数据没有内置图标名', $widget->iconName() === null);

        $threw = false;
        try {
            Icon::svg('M 4 12 L 20 12', 16.0, 0.0);
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        check('Icon · SVG viewBox 非正抛 InvalidArgumentException', $threw);

        $this->flushChecks();
    }

    /**
     * `IconSet::path()` 缓存的是 0..1 基准路径；返回给调用方的是副本 ——
     * `Path::scaled()` 就地改，共享同一实例会让一次缩放污染后续所有图标。
     */
    public function testBuiltinIconCacheIsNotSharedAcrossCallers(): void
    {
        $first = IconSet::path(IconName::Info, 16.0);
        $expected = $first->commands();
        $first->scaled(2.0);
        $second = IconSet::path(IconName::Info, 16.0);
        check('IconSet · 缓存基准不被调用方 scaled() 污染', $second->commands() === $expected);

        $this->flushChecks();
    }
}
