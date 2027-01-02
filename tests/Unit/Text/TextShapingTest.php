<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Text;

use Drift\Diagnostics;
use Drift\Errors;
use Drift\Text\BidiResult;
use Drift\Text\DeterministicFontManager;
use Drift\Text\DeterministicShaper;
use Drift\Text\FontLocator;
use Drift\Text\NativeTextShaping;
use Drift\Text\ShapedGlyph;
use Drift\Text\ShapeRequest;
use Drift\Geometry\TextDirection;
use Drift\Text\TextShapingPort;
use Drift\Text\TextStyle;
use Drift\Text\TtfFace;
use PHPUnit\Framework\TestCase;

/**
 * 文本整形端口与 `DeterministicShaper` 的接入判据。
 *
 * ★ 假端口给的是「HarfBuzz 会回什么」的形状：ligature（多码位合成一个 glyph）、
 *   kerning 后的 advance、mark 的 offset 与同 cluster 区间。判的是文本系统的换算
 *   （字体单位 → 逻辑单位、cluster 区间、codepoint 归属）与**不可信输出退回逐码点**，
 *   不是 HarfBuzz 本身（那是 AOT 真机探针的事）。
 * ★ 桥协议另用假桥（`tools/fakes/text.php`）判字节布局：`NativeTextShaping` 的
 *   unpack 与 C++ 写出的 20 字节 stride 必须同一把尺。
 */
final class TextShapingTest extends TestCase
{
    protected function tearDown(): void
    {
        unset(
            $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_CALLS'],
            $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_RESULT'],
            $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_FAIL'],
        );
    }

    /** @return array{0: \Drift\Text\FontCollection, 1: TtfFace} */
    private function ttfCollection(): array
    {
        $path = FontLocator::find('NotoSansSC-Regular.ttf');
        self::assertNotNull($path, '包内 NotoSansSC-Regular.ttf 必须可定位');

        $latin = DeterministicFontManager::latinFace();
        $cjk = DeterministicFontManager::cjkFace();
        $ttf = TtfFace::fromFile($path, [$latin, $cjk], 'sans');
        self::assertNotNull($ttf, 'NotoSansSC-Regular.ttf 必须能解析成 TtfFace');

        $manager = new DeterministicFontManager();
        $manager->registerFace($ttf);
        $manager->registerFace($latin);
        $manager->registerFace($cjk);

        return [$manager->collection(), $ttf];
    }

    public function testLigatureCollapsesIntoOneGlyphWithFullClusterRange(): void
    {
        [$collection, $ttf] = $this->ttfCollection();
        $port = new FakeShapingPort([new ShapedGlyph(100, 0, 1200)]);
        $shaper = new DeterministicShaper($port);
        $style = TextStyle::of(20.0);

        $runs = $shaper->shape('fi', $style, $collection);

        self::assertSame([[$ttf->fontKey(), 'fi', 0, 2, 0, [], 'Latn']], $port->calls, '按 ttf 面整段 run 整形一次');
        self::assertCount(1, $runs);
        $run = $runs[0];
        self::assertCount(1, $run->glyphs, 'ligature 合成一个字形');
        $glyph = $run->glyphs[0];
        self::assertSame(100, $glyph->glyphId);
        self::assertSame(0x66, $glyph->codepoint, 'codepoint 取 cluster 起点的码位');
        self::assertSame(0, $glyph->cluster);
        self::assertSame(2, $glyph->clusterEnd(), 'cluster 区间覆盖整个 ligature');
        self::assertSame(1200 / $ttf->unitsPerEm() * 20.0, $glyph->advance, '字体单位换算成逻辑单位');
        self::assertSame($glyph->advance, $run->width);
    }

    public function testClusterEndsAreNextDistinctClusterOrRunEnd(): void
    {
        [$collection] = $this->ttfCollection();
        $port = new FakeShapingPort([
            new ShapedGlyph(1, 0, 500),
            new ShapedGlyph(2, 1, 600),
        ]);
        $shaper = new DeterministicShaper($port);

        $runs = $shaper->shape('AB', TextStyle::of(10.0), $collection);

        $glyphs = $runs[0]->glyphs;
        self::assertCount(2, $glyphs);
        self::assertSame([0, 1], [$glyphs[0]->cluster, $glyphs[1]->cluster]);
        self::assertSame([1, 2], [$glyphs[0]->clusterEnd(), $glyphs[1]->clusterEnd()]);
        self::assertSame([0x41, 0x42], [$glyphs[0]->codepoint, $glyphs[1]->codepoint]);
    }

    public function testSameClusterGlyphsShareClusterEndAndCarryOffset(): void
    {
        [$collection, $ttf] = $this->ttfCollection();
        // 同 cluster 的多个字形（HarfBuzz 对 combining mark 的默认行为）
        $port = new FakeShapingPort([
            new ShapedGlyph(10, 0, 600),
            new ShapedGlyph(11, 0, 0, 100, 0),
        ]);
        $shaper = new DeterministicShaper($port);

        $runs = $shaper->shape('AB', TextStyle::of(20.0), $collection);

        $glyphs = $runs[0]->glyphs;
        self::assertCount(2, $glyphs);
        self::assertSame(0, $glyphs[0]->cluster);
        self::assertSame(0, $glyphs[1]->cluster);
        self::assertSame(2, $glyphs[0]->clusterEnd());
        self::assertSame(2, $glyphs[1]->clusterEnd(), '同 cluster 的字形共享区间终点');
        self::assertSame(100 / $ttf->unitsPerEm() * 20.0, $glyphs[1]->offsetX, 'mark 偏移按同一比例换算');
        self::assertSame(0.0, $glyphs[1]->advance, 'mark 步进为 0 不增宽');
    }

    public function testUntrustedOrEmptyPortOutputFallsBackToPerCodepoint(): void
    {
        [$collection] = $this->ttfCollection();
        $style = TextStyle::of(14.0);
        $plain = (new DeterministicShaper())->shape('fi', $style, $collection);

        $empty = (new DeterministicShaper(new FakeShapingPort([])))->shape('fi', $style, $collection);
        self::assertEquals($plain, $empty, '端口返回空 ⇒ 逐码点');

        $outOfRange = (new DeterministicShaper(new FakeShapingPort([new ShapedGlyph(1, 5, 100)])))
            ->shape('fi', $style, $collection);
        self::assertEquals($plain, $outOfRange, 'cluster 越过 run 区间 ⇒ 逐码点');

        // '中' 是 3 字节；cluster=1 落在续字节上 ⇒ 不是码位起点
        $midByte = (new DeterministicShaper(new FakeShapingPort([new ShapedGlyph(1, 1, 100)])))
            ->shape('中', $style, $collection);
        $plainCjk = (new DeterministicShaper())->shape('中', $style, $collection);
        self::assertEquals($plainCjk, $midByte, 'cluster 不在码位起点 ⇒ 逐码点');
    }

    public function testRtlRunSendsUnmirroredTextAndReversesVisualOutput(): void
    {
        [$collection, $ttf] = $this->ttfCollection();
        // RTL 段落里的中性括号全是 level 1 ⇒ 一个 RTL run（源码位与镜像由端口负责）
        $port = new FakeShapingPort([
            new ShapedGlyph(200, 1, 500),
            new ShapedGlyph(100, 0, 500),
        ]);
        $shaper = new DeterministicShaper($port);
        $style = TextStyle::of(20.0)->withDirection(TextDirection::Rtl);

        $runs = $shaper->shape('()', $style, $collection);

        self::assertSame(
            [[$ttf->fontKey(), '()', 0, 2, 1, [], null]],
            $port->calls,
            '端口收到原文（不预镜像）与 RTL 方向',
        );
        $glyphs = $runs[0]->glyphs;
        self::assertCount(2, $glyphs);
        self::assertSame([0, 1], [$glyphs[0]->cluster, $glyphs[1]->cluster], '端口视觉顺序反转回逻辑顺序');
        self::assertSame([100, 200], [$glyphs[0]->glyphId, $glyphs[1]->glyphId]);
        self::assertSame([0x28, 0x29], [$glyphs[0]->codepoint, $glyphs[1]->codepoint], 'codepoint 记源码位，不记镜像');
        self::assertSame(500 / $ttf->unitsPerEm() * 20.0, $glyphs[0]->advance);
    }

    public function testRunsSplitByScriptAndPassScriptToPort(): void
    {
        [$collection] = $this->ttfCollection();
        $port = new FakeShapingPort([new ShapedGlyph(1, 0, 500)]);
        $shaper = new DeterministicShaper($port);

        $runs = $shaper->shape('A中', TextStyle::of(20.0), $collection);

        self::assertCount(2, $runs, '拉丁与汉字按 script 切 run');
        self::assertSame('Latn', $port->calls[0][6]);
        self::assertSame('Hani', $port->calls[1][6]);
        self::assertSame([0, 1], [$runs[0]->textStart, $runs[1]->textStart]);
    }

    public function testSimpleCjkAndDigitsTakeSingleRunFastPath(): void
    {
        [$collection, $ttf] = $this->ttfCollection();
        $text = '用户。12';
        $len = \strlen($text);
        $port = new FakeShapingPort([
            new ShapedGlyph(10, 0, 600),
            new ShapedGlyph(11, 3, 600),
            new ShapedGlyph(12, 6, 300),
            new ShapedGlyph(13, 9, 500),
            new ShapedGlyph(14, 10, 500),
        ]);
        $shaper = new DeterministicShaper($port);
        $style = TextStyle::of(20.0);

        $runs = $shaper->shape($text, $style, $collection);

        self::assertSame(
            [[$ttf->fontKey(), $text, 0, $len, 0, [], 'Hani']],
            $port->calls,
            '汉字+数字/标点单脚本 ⇒ 整段一次整形、script=Hani',
        );
        self::assertCount(1, $runs);
        $run = $runs[0];
        self::assertSame([0, $len], [$run->textStart, $run->textLength]);
        $glyphs = $run->glyphs;
        self::assertSame(
            [0x7528, 0x6237, 0x3002, 0x31, 0x32],
            \array_map(static fn($g): int => $g->codepoint, $glyphs),
        );
        self::assertSame([0, 3, 6, 9, 10], \array_map(static fn($g): int => $g->cluster, $glyphs));
        self::assertSame([3, 6, 9, 10, 11], \array_map(static fn($g): int => $g->clusterEnd(), $glyphs));

        // 纯数字/标点：无强脚本 ⇒ script=null，仍单 run
        $port2 = new FakeShapingPort([new ShapedGlyph(1, 0, 500), new ShapedGlyph(2, 1, 500)]);
        (new DeterministicShaper($port2))->shape('12', $style, $collection);
        self::assertSame(
            [[$ttf->fontKey(), '12', 0, 2, 0, [], null]],
            $port2->calls,
            '纯 ASCII 数字（无字母）⇒ script=null',
        );
    }

    public function testSimpleFastPathSkipsNonSimpleInputs(): void
    {
        [$collection] = $this->ttfCollection();
        $style = TextStyle::of(14.0);

        // 换行控制符 ⇒ 不走单 run 快路（交通用路径）
        $port = new FakeShapingPort([]);
        $runs = (new DeterministicShaper($port))->shape("AB\nCD", $style, $collection);
        self::assertNotEmpty($runs);

        // RTL 段落 ⇒ 不走快路（中性括号在 RTL 段里升为 level 1 ⇒ 通用路径送 RTL 方向）
        $portRtl = new FakeShapingPort([new ShapedGlyph(1, 1, 500), new ShapedGlyph(2, 0, 500)]);
        (new DeterministicShaper($portRtl))->shape('()', $style->withDirection(TextDirection::Rtl), $collection);
        self::assertSame(1, $portRtl->calls[0][4], 'RTL 仍由通用路径送 RTL 方向');
    }

    public function testSimpleFastPathHonoursPassedParagraphBidi(): void
    {
        [$collection, $ttf] = $this->ttfCollection();
        $style = TextStyle::of(20.0);
        // RTL 段落里拉丁 span 的级别是 2（富文本 `layoutSpans()` 把段落级 bidi 传进来）
        $bidi = new BidiResult(1, [2, 2], [0, 1], [0, 1]);
        $port = new FakeShapingPort([new ShapedGlyph(1, 0, 500), new ShapedGlyph(2, 1, 500)]);

        $runs = (new DeterministicShaper($port))->shape('AB', $style, $collection, $bidi);

        self::assertCount(1, $runs);
        self::assertSame(2, $runs[0]->level, '传入非零 bidi 级别时不能走 level=0 的快路');
        self::assertSame(
            [[$ttf->fontKey(), 'AB', 0, 2, 0, [], 'Latn']],
            $port->calls,
            '通用路径仍单 run 送端口（方向 LTR、script=Latn）',
        );

        // 全 0 级的段落 bidi（LTR 富文本）与不传等价
        $port2 = new FakeShapingPort([new ShapedGlyph(1, 0, 500), new ShapedGlyph(2, 1, 500)]);
        $runs2 = (new DeterministicShaper($port2))->shape(
            'AB',
            $style,
            $collection,
            new BidiResult(0, [0, 0], [0, 1], [0, 1]),
        );
        self::assertCount(1, $runs2);
        self::assertSame(0, $runs2[0]->level);
        self::assertCount(1, $port2->calls, '全 0 级 bidi 仍是单 run 一次整形');
    }

    public function testNativeTextShapingEncodesFeaturesAndScript(): void
    {
        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_CALLS'] = [];
        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_RESULT'] = pack('VVlll', 1, 0, 100, 0, 0);
        $request = new ShapeRequest(
            'ttf:0::x',
            'A',
            0,
            1,
            TextDirection::Ltr,
            ['tnum' => true, 'liga' => false],
            'Latn',
        );

        (new NativeTextShaping())->shape($request);

        self::assertSame(
            [['ttf:0::x', 'A', 0, 1, 0, 'liga=0,tnum=1', 'Latn']],
            $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_CALLS'],
        );
    }

    public function testNonTtfFaceNeverCallsPort(): void
    {
        $port = new FakeShapingPort([new ShapedGlyph(1, 0, 100)]);
        $shaper = new DeterministicShaper($port);
        $collection = DeterministicFontManager::standard()->collection();
        $style = TextStyle::of(14.0);

        $runs = $shaper->shape('hi', $style, $collection);

        self::assertSame([], $port->calls, '内置位图面不可整形，不调端口');
        self::assertEquals((new DeterministicShaper())->shape('hi', $style, $collection), $runs);
    }

    public function testNativeTextShapingDecodesBridgeProtocol(): void
    {
        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_CALLS'] = [];
        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_RESULT'] = pack('VVlll', 42, 0, 1200, -30, 12)
            . pack('VVlll', 7, 2, 0, 5, -6);

        $glyphs = (new NativeTextShaping())->shape(new ShapeRequest('ttf:C:/fonts/a.ttf', 'AB', 0, 2, TextDirection::Ltr));

        self::assertSame([['ttf:C:/fonts/a.ttf', 'AB', 0, 2, 0, '', '']], $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_CALLS']);
        self::assertCount(2, $glyphs);
        self::assertSame(42, $glyphs[0]->glyphId);
        self::assertSame(0, $glyphs[0]->cluster);
        self::assertSame(1200, $glyphs[0]->advance);
        self::assertSame(-30, $glyphs[0]->offsetX, '负偏移必须按有符号读出');
        self::assertSame(12, $glyphs[0]->offsetY);
        self::assertSame(7, $glyphs[1]->glyphId);
        self::assertSame(2, $glyphs[1]->cluster);
        self::assertSame(0, $glyphs[1]->advance);
        self::assertSame(5, $glyphs[1]->offsetX);
        self::assertSame(-6, $glyphs[1]->offsetY);
    }

    public function testNativeTextShapingRejectsFailureAndMalformedPayload(): void
    {
        $port = new NativeTextShaping();

        $request = new ShapeRequest('ttf:x', 'A', 0, 1, TextDirection::Ltr);

        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_RESULT'] = '';
        self::assertSame([], $port->shape($request), '空串 ⇒ 无法整形');

        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_RESULT'] = str_repeat("\0", 19);
        self::assertSame([], $port->shape($request), '不足 20 字节 ⇒ 拒绝');

        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_RESULT'] = str_repeat("\0", 25);
        self::assertSame([], $port->shape($request), '不是 20 的整数倍 ⇒ 拒绝');

        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_FAIL'] = true;
        $GLOBALS['DRIFT_SMOKE_TEXT_SHAPE_RESULT'] = pack('VVlll', 1, 0, 100, 0, 0);
        self::assertSame([], $port->shape($request), '桥失败 ⇒ 空数组');
    }

    public function testFeaturesWithoutPortDegradeOnce(): void
    {
        Diagnostics::reset();
        $before = \count(Errors::recentDiagnostics());

        $shaper = new DeterministicShaper();
        $style = TextStyle::of(14.0)->withFeatures(['tnum' => true]);
        $collection = DeterministicFontManager::standard()->collection();
        $shaper->shape('A', $style, $collection);
        $shaper->shape('B', $style, $collection);

        $ring = \array_slice(Errors::recentDiagnostics(), $before);
        self::assertCount(1, $ring, '无整形端口且 features 非空 ⇒ 只记一条诊断');
        self::assertStringContainsString('[DX] text/features-ignored', $ring[0]);
        self::assertContains('text/features-ignored', Diagnostics::reported());
    }
}

/** @internal 测试替身：记录调用并返回预设字形序列 */
final class FakeShapingPort implements TextShapingPort
{
    /** @var list<array{string, string, int, int, int, array<string, bool>, string|null}> */
    public array $calls = [];

    /** @param list<ShapedGlyph> $result */
    public function __construct(private readonly array $result)
    {
    }

    public function shape(ShapeRequest $request): array
    {
        $this->calls[] = [
            $request->fontKey,
            $request->text,
            $request->start,
            $request->length,
            $request->direction->isRtl() ? 1 : 0,
            $request->features,
            $request->script,
        ];
        return $this->result;
    }
}
