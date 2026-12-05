<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Dev\Smoke\App\ModalApplication;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\Scale;
use Drift\Text\DeterministicFontManager;
use Drift\Text\FontLocator;
use Drift\Text\TextStyle;
use Drift\Text\TtfFace;

/**
 * 真字体面（TtfFace）与确定性位图面的分工（原 tools/smoke.php「真字体度量面」段）。
 *
 * ## 为什么先建模 fixture 再迁
 *
 * 这段在 smoke 里依赖 `$latinFace` / `$cjkFace` / `$body` / `$unit`（跨 17 区共享），
 * 上一轮因此把它归为「不可迁」。重新追构造链才发现它们全部来自同一行确定性工厂
 * （`DeterministicFontManager::standard()` + `TextStyle::of()` + `Scale::of()`）——
 * 不是 `$probe` / `$settle` 那种带状态的脚本全局，而是**可显式重建的 fixture**。
 * 这正是「把隐式共享状态变成显式 fixture」：搬过来后每个方法自己构造，互不污染。
 *
 * ## 判据必须能区分 TTF 与位图
 *
 * 中文表外字两边都是 1.0em（分不出来），所以取 'Ω'（TTF 0.758 / notdef 猜 0.5）
 * 与 '—'（TTF 0.894 / notdef 猜 0.5）。集成那条还按**量化后**写期望：0.758 × 14
 * = 10.612 ⇒ 11，而 notdef 对 Ω 猜 0.5em ⇒ 7 —— 静默退回位图会当场红。
 *
 * ## 框架借鉴与排坑
 *
 * Flutter `TextStyle` 的 fontFamily 回退、Qt `QFontDatabase` 的 fallback family 都要求
 * "字体找不到时明确退化、不静默画方框"。这里的 TtfFace 委托位图面就是同一件事：
 * 有字形就画、位图没收录就不画（而不是画 notdef 方框）。
 * ★★ 最大的坑是**判据字符自己会被收进位图**：扫描口径是所有 cp≥0xA0 的字符串字面量，
 *   写进夹具名的 'Ω' 下一次重跑生成链就被补进位图，这条当场假绿过一次。
 *   所以用运行时构造的纯 int 码点，扫描器看不见它 —— 这个纪律原样保留在方法里。
 */
final class TtfFaceTest extends SmokeTestCase
{
    public function testRealTtfMetricsAdvanceCoverageAndApplicationIntegration(): void
    {
        $fontManager = DeterministicFontManager::standard();
        $latinFace = $fontManager->faces()[0];
        $cjkFace = $fontManager->faces()[1];
        $body = TextStyle::of(14.0);
        $unit = Scale::of(1.0);

        $fontPath = FontLocator::find('NotoSansSC-Regular.ttf');
        check('Text · 字体文件能定位（分发形态：fonts/ 或 cpp/fonts）', $fontPath !== null, (string) $fontPath);

        $ttfFace = $fontPath === null ? null : TtfFace::fromFile($fontPath, [$latinFace, $cjkFace]);
        check(
            'Text · TtfFace 从文件读出（upem 1000，不是空壳）',
            $ttfFace instanceof TtfFace && $ttfFace->unitsPerEm() === 1000,
            $ttfFace === null ? 'no face' : (string) $ttfFace->unitsPerEm(),
        );
        check(
            'Text · 行度量取 OS/2 sTypo（0.88 / 0.12），不是 hhea 的 1.448em',
            $ttfFace !== null
                && abs($ttfFace->metrics()->ascent - 0.88) < 1e-9
                && abs($ttfFace->metrics()->descent - 0.12) < 1e-9,
            $ttfFace === null ? 'no face' : sprintf('%.4f / %.4f', $ttfFace->metrics()->ascent, $ttfFace->metrics()->descent),
        );
        check(
            'Text · 步进来自 hmtx（Ω = 0.758em —— notdef 会猜 0.5）',
            $ttfFace !== null && abs($ttfFace->glyphAdvance(0x03A9) - 0.758) < 1e-9,
            $ttfFace === null ? 'no face' : (string) $ttfFace->glyphAdvance(0x03A9),
        );
        check(
            'Text · 覆盖判定查真字体 cmap（表外字「馈」有、emoji 无）',
            $ttfFace !== null && $ttfFace->hasGlyph(0x9988) && !$ttfFace->hasGlyph(0x1F600),
        );
        check(
            'Text · 字形委托位图面（TTF 有 + 位图也有 ⇒ 画得出）',
            $ttfFace !== null && $ttfFace->rasterize(0x4E2D, 14.0) !== null,
        );
        //    ★★ **判据字符必须"位图永远不会收录"**：扫描口径 = 所有 cp≥0xA0 的**字符串字面量**
        //       ⇒ 任何写进夹具名/诊断串的字符，下一次重跑生成链就被补进位图 —— 'Ω' 就这样
        //       假绿过一次（本轮加 Card 夹具时重跑生成链，Ω 进了位图，这条当场 FAIL）。
        //       ⇒ 用**运行时构造的码点**（纯 int，不落进任何字面量），扫描器看不见它，判据才稳定。
        $ttfOnlyCodepoint = 0x0416;   // 西里尔大写 Zhe：真字体有、位图从未收录（实测 ttf=true bitmap=false）
        check(
            'Text · TTF 有但位图没有 ⇒ 不画（不静默画方框）',
            $ttfFace !== null
                && $ttfFace->hasGlyph($ttfOnlyCodepoint)
                && $ttfFace->rasterize($ttfOnlyCodepoint, 14.0) === null,
            $ttfFace === null ? 'no ttf' : sprintf('hasGlyph=%s', var_export($ttfFace->hasGlyph($ttfOnlyCodepoint), true)),
        );
        check(
            'Text · FontLocator 找不到 ⇒ null（不抛、不猜）',
            FontLocator::find('NoSuchFont.ttf', ['/nonexistent-dir']) === null,
        );

        // —— 集成：Application::metrics() 真的接了真字体（不是静默退回位图）
        $ttfApp = new ModalApplication();
        $ttfAdvance = $ttfApp->metrics()->advance('Ω', $body, $unit);
        //    ★ 期望值要按**量化后**写：`DeterministicShaper` 把步进 round 到设备像素
        //      （§8.2 坑 4），0.758 × 14 = 10.612 ⇒ 11。notdef 对 Ω 猜 0.5em ⇒ 7 —— 两者可分。
        check(
            'Text · Application::metrics() 已接真字体（Ω 宽 11px，不是 notdef 猜的 7px）',
            abs($ttfAdvance - 11.0) < 1e-9,
            sprintf('%.4f（notdef 会是 7.0）', $ttfAdvance),
        );

        $this->flushChecks();
    }
}
