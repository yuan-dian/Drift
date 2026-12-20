<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Geometry\TextDirection;
use Drift\Text\TextAlign;
use Drift\Text\TextStyle;
use PHPUnit\Framework\TestCase;

/**
 * UAX #9 接入排版后的视觉几何：视觉顺序、RTL 对齐、镜像括号、光标互逆。
 */
final class BidiLayoutTest extends TestCase
{
    private function layout(string $text, TextStyle $style, float $maxWidth = INF): \Drift\Text\Paragraph
    {
        return smokeContext()->metrics()->layout($text, $style, $maxWidth);
    }

    /** @return list<int> 视觉顺序的码位 */
    private function visualCodepoints(\Drift\Text\Paragraph $paragraph): array
    {
        $out = [];
        foreach ($paragraph->lines[0]->runs as $run) {
            foreach ($run->glyphs as $glyph) {
                $out[] = $glyph->codepoint;
            }
        }

        return $out;
    }

    public function testPureRtlIsReversedVisually(): void
    {
        $text = 'אבג';
        $style = TextStyle::of(14.0)->withDirection(TextDirection::Rtl);
        $p = $this->layout($text, $style);

        self::assertSame([0x05D2, 0x05D1, 0x05D0], $this->visualCodepoints($p), '纯 RTL 按逻辑逆序绘制');
    }

    public function testMixedLtrRunStaysInOrderInsideRtlParagraph(): void
    {
        $text = 'abcאבג';
        $style = TextStyle::of(14.0)->withDirection(TextDirection::Rtl);
        $p = $this->layout($text, $style);

        // UAX #9 L2：level 2 的 "abc" 先反转，再整段 level 1 反转 ⇒ 视觉 "גבאabc"
        self::assertSame([0x05D2, 0x05D1, 0x05D0, 0x61, 0x62, 0x63], $this->visualCodepoints($p));
    }

    public function testRtlAlignmentPutsContentAtRightEdge(): void
    {
        $text = 'abc';
        $style = TextStyle::of(14.0)->withDirection(TextDirection::Rtl)->withAlign(TextAlign::Start);
        $p = $this->layout($text, $style, 200.0);

        $line = $p->lines[0];
        self::assertGreaterThan(0.0, $line->offsetX, 'RTL 的 Start 对齐贴右缘');
        self::assertEqualsWithDelta(200.0 - $line->width, $line->offsetX, 0.001);

        $end = $style->withAlign(TextAlign::End);
        $pEnd = $this->layout($text, $end, 200.0);
        self::assertEqualsWithDelta(0.0, $pEnd->lines[0]->offsetX, 0.001, 'RTL 的 End 对齐贴左缘');
    }

    public function testMirrorsPairedPunctuationInRtl(): void
    {
        $style = TextStyle::of(14.0)->withDirection(TextDirection::Rtl);
        $p = $this->layout('(a)', $style);

        $byCluster = [];
        foreach ($p->lines[0]->runs as $run) {
            foreach ($run->glyphs as $glyph) {
                $byCluster[$glyph->cluster] = [$glyph->codepoint, $glyph->glyphId];
            }
        }
        self::assertSame([0x28, 0x29], $byCluster[0], '源码位仍是左括号；字形号取镜像后的右括号');
        self::assertSame([0x29, 0x28], $byCluster[2], '源码位仍是右括号；字形号取镜像后的左括号');
    }

    public function testCaretAndHitTestAreInverseInRtl(): void
    {
        $text = 'אבג';
        $style = TextStyle::of(14.0)->withDirection(TextDirection::Rtl);
        $p = $this->layout($text, $style);

        $x0 = $p->caretX(0);
        $xEnd = $p->caretX(strlen($text));
        self::assertGreaterThan($xEnd, $x0, 'RTL 文本逻辑起点在右、终点在左');
        self::assertSame(0, $p->indexAt($x0, 0.0));
        self::assertSame(strlen($text), $p->indexAt($xEnd, 0.0));
    }
}
