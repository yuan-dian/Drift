<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Text\BitmapFontFace;
use Drift\Text\FontSlant;
use Drift\Text\FontWeight;

/**
 * 字体回退缺字告警：同一缺字只报一次（[DX] text/glyph-missing），有效字形不受影响。
 */
final class GlyphMissingDiagnosticTest extends SmokeTestCase
{
    public function testMissingGlyphAdvanceWarnsOnceAndValidGlyphStillWorks(): void
    {
        $face = BitmapFontFace::fromGlyphs('probe', FontWeight::Regular, FontSlant::Normal, 2, 2, 0, 0, [
            0x41 => ['##', '##'],
        ]);

        $before = \count(Errors::recentDiagnostics());
        $missing1 = $face->glyphAdvance(0x1F600);
        $missing2 = $face->glyphAdvance(0x1F600);
        $hits = 0;
        foreach (\array_slice(Errors::recentDiagnostics(), $before) as $message) {
            if (\str_contains($message, '[DX] text/glyph-missing')) {
                $hits++;
            }
        }

        check(
            '缺字步进 · 两次缺字只报一条 [DX] text/glyph-missing',
            $missing1 === 0.0 && $missing2 === 0.0 && $hits === 1,
            'hits=' . $hits,
        );
        check(
            '缺字步进 · 有效字形步进不受影响',
            $face->glyphAdvance(0x41) === 1.0,
            'advance=' . $face->glyphAdvance(0x41),
        );

        $this->flushChecks();
    }
}
