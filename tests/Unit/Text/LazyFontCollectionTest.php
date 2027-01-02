<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Text\DeterministicFontManager;
use Drift\Text\FontCollection;
use Drift\Text\FontFamily;
use Drift\Text\FontLocator;
use Drift\Text\FontSlant;
use Drift\Text\FontWeight;
use Drift\Text\LazyFontCollection;
use Drift\Text\TtfFace;

/**
 * 系统字体懒加载：只有命名家族未命中 / 当前链缺字时才枚举系统字体面。
 */
final class LazyFontCollectionTest extends SmokeTestCase
{
    public function testSystemFontsLoadOnlyWhenNamedFamilyOrGlyphMisses(): void
    {
        $latin = DeterministicFontManager::latinFace();
        $cjk = DeterministicFontManager::cjkFace();

        $baseManager = new DeterministicFontManager();
        $baseManager->registerFace($latin);
        $baseManager->registerFace($cjk);
        $base = $baseManager->collection();

        $fontPath = FontLocator::find('NotoSansSC-Regular.ttf');
        check('懒加载字体 · 找到包内 NotoSansSC', $fontPath !== null, (string) $fontPath);
        if ($fontPath === null) {
            return;
        }
        $ttf = TtfFace::fromFile($fontPath, [$latin, $cjk], null);
        check('懒加载字体 · 读出 TtfFace', $ttf instanceof TtfFace);
        if ($ttf === null) {
            return;
        }
        $familyName = $ttf->familyName();

        $calls = 0;
        $lazy = new LazyFontCollection(
            static fn(): FontCollection => $base,
            static function () use (&$calls, $ttf, $latin, $cjk): FontCollection {
                $calls++;
                $manager = new DeterministicFontManager();
                $manager->registerFace($latin);
                $manager->registerFace($cjk);
                $manager->registerFace($ttf);

                return $manager->collection();
            },
        );

        // 逻辑家族走默认链：不触发系统字体枚举
        $sans = $lazy->resolve(FontFamily::sans(), FontWeight::Regular, FontSlant::Normal);
        check(
            '懒加载字体 · 逻辑家族 sans 不触发系统字体枚举',
            $calls === 0 && $sans !== [],
            'calls=' . $calls . ' / chain=' . \count($sans),
        );

        // 命名家族未命中 ⇒ 枚举一次，且之后能解析到该家族
        $named = $lazy->resolve(FontFamily::named($familyName), FontWeight::Regular, FontSlant::Normal);
        check(
            '懒加载字体 · 命名家族首次解析触发系统字体枚举',
            $calls === 1,
            'calls=' . $calls,
        );
        check(
            '懒加载字体 · 枚举后命名家族能解析出字体链',
            $named !== [],
            'chain=' . \count($named),
        );

        // 再查不重复枚举
        $lazy->resolve(FontFamily::named($familyName), FontWeight::Regular, FontSlant::Normal);
        check('懒加载字体 · 第二次解析不重复枚举', $calls === 1, 'calls=' . $calls);

        // 缺字（基础链没有该字形）⇒ faceFor 触发系统字体枚举
        $codepoint = 0x20AC; // €：位图面没有、Noto Sans SC 有
        check(
            '懒加载字体 · 夹具字形确实不在位图面里',
            !$latin->hasGlyph($codepoint) && !$cjk->hasGlyph($codepoint),
        );
        check(
            '懒加载字体 · 夹具字形在 Noto Sans SC 里',
            $ttf->hasGlyph($codepoint),
        );

        $missCalls = 0;
        $lazyMiss = new LazyFontCollection(
            static fn(): FontCollection => $base,
            static function () use (&$missCalls, $ttf, $latin, $cjk): FontCollection {
                $missCalls++;
                $manager = new DeterministicFontManager();
                $manager->registerFace($latin);
                $manager->registerFace($cjk);
                $manager->registerFace($ttf);
                // 与 AppScope 的彩色字体回退同形：系统面进全局回退链，基础链缺字时落到它
                $manager->registerFallback($ttf);

                return $manager->collection();
            },
        );
        $face = $lazyMiss->faceFor($codepoint, FontFamily::sans(), FontWeight::Regular, FontSlant::Normal);
        check(
            '懒加载字体 · 基础链缺字时 faceFor 触发系统字体枚举并回退到 Noto',
            $missCalls === 1 && $face === $ttf,
            'calls=' . $missCalls . ' / face=' . \get_class($face),
        );
    }
}
