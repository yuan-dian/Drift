<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Debug;

use Drift\DevTools\Session\NodeContext;
use Drift\DevTools\View\NodeCard;
use PHPUnit\Framework\TestCase;

/**
 * 节点卡文本出口：四态不能看起来一样，stale 不能冒充当前帧。
 *
 * 这些缺陷都不抛异常：几何标错帧、缺段印成空、发现不看三条件，读者会据此
 * 得出错误结论。所以每条都断"文本里必须出现/必须不出现什么"。
 */
final class NodeCardTest extends TestCase
{
    /** @param array<string, mixed> $sections @return array<string, mixed> */
    private function answer(array $sections): array
    {
        return ['node' => 2, 'frame' => 2, 'sections' => $sections];
    }

    /** @param array<string, mixed> $data */
    private static function ok(array $data, ?int $frame = null): array
    {
        return ['status' => 'ok', 'reason' => null, 'frame' => $frame, 'live' => false, 'data' => $data];
    }

    private static function text(array $answer): string
    {
        return \implode("\n", NodeCard::lines($answer));
    }

    private static function geometry(float $w, float $h, int $frame, bool $stale): array
    {
        return self::ok([
            'found' => true, 'frame' => $frame, 'stale' => $stale,
            'size' => ['w' => $w, 'h' => $h],
            'offset' => ['x' => 0.0, 'y' => 0.0],
        ], $frame);
    }

    public function testStaleGeometryShowsItsRealFrame(): void
    {
        $card = $this->answer(['geometry' => self::geometry(800.0, 600.0, 1, true)]);
        $text = self::text($card);

        self::assertStringContainsString('800×600', $text);
        self::assertStringContainsString('第 1 帧的快照', $text);
        self::assertSame(NodeCard::lines($card), NodeCard::lines($card), '纯函数：逐字节稳定');
    }

    public function testNonStaleGeometryDoesNotCryWolf(): void
    {
        $text = self::text($this->answer(['geometry' => self::geometry(100.0, 20.0, 2, false)]));

        self::assertStringContainsString('100×20', $text);
        self::assertStringNotContainsString('陈旧', $text);
        self::assertStringNotContainsString('→', $text, '几何是本帧的，不该出"传播"发现');
    }

    /** 四态必须一眼分得开：空 / 未采集 / 出错不是同一件事。 */
    public function testFourStatesHaveDistinctPrefixes(): void
    {
        $card = $this->answer([
            'identity' => self::ok(['type' => 'Card', 'path' => 'PageShell > Card', 'status' => 'active']),
            'network' => ['status' => 'empty', 'reason' => 'no-landed-request', 'frame' => 2, 'live' => false, 'data' => null],
            'paint' => ['status' => 'unavailable', 'reason' => 'paint-not-captured', 'frame' => 2, 'live' => false, 'data' => null],
            'source' => ['status' => 'error', 'reason' => 'Boom', 'frame' => null, 'live' => false, 'data' => null],
        ]);
        $text = self::text($card);

        self::assertStringContainsString('· 空（no-landed-request）', $text);
        self::assertStringContainsString('— 未采集（paint-not-captured）', $text);
        self::assertStringContainsString('✗ 出错：Boom', $text);
        self::assertStringContainsString('Card · active', $text);
    }

    /** 只问一段时不许把别的段"补"出来：`--sections` 是过滤，不是提示。 */
    public function testOnlyRequestedSectionsAreRendered(): void
    {
        $text = self::text($this->answer(['geometry' => self::geometry(10.0, 10.0, 2, false)]));

        self::assertStringContainsString('几何', $text);
        self::assertStringNotContainsString('因果', $text);
        self::assertStringNotContainsString('属性', $text);
    }

    public function testSectionOrderFollowsTheModel(): void
    {
        $slots = [];
        foreach (NodeContext::SECTIONS as $i => $name) {
            $slots[$name] = $i;
        }
        $labelOf = ['identity' => '身份', 'geometry' => '几何', 'layout' => '约束', 'causality' => '因果',
            'paint' => '绘制', 'network' => '网络', 'properties' => '属性', 'source' => '源码'];

        $text = self::text($this->answer([
            'source' => self::ok(['file' => 'a.php', 'line' => 1, 'via' => 'type', 'type' => 'Card']),
            'geometry' => self::geometry(1.0, 1.0, 2, false),
        ]));
        $pos = [];
        foreach ($labelOf as $name => $label) {
            $at = \strpos($text, '  ' . $label . '  ');
            if ($at !== false) {
                $pos[$name] = $at;
            }
        }
        self::assertArrayHasKey('geometry', $pos);
        self::assertArrayHasKey('source', $pos);
        self::assertLessThan($pos['source'], $pos['geometry'], '几何排在源码之前：' . \json_encode($slots));
    }

    /** 发现三条件缺一不可：有网络归因就不该说"没有请求落地"。 */
    public function testFindingRequiresAllThreeConditions(): void
    {
        $base = [
            'causality' => self::ok(['found' => true, 'frame' => 2, 'rebuilt' => true, 'causes' => [['kind' => 'parent']]]),
            'geometry' => self::geometry(800.0, 600.0, 1, true),
            'network' => ['status' => 'empty', 'reason' => 'no-landed-request', 'frame' => 2, 'live' => false, 'data' => null],
        ];
        self::assertStringContainsString('先看父边', self::text($this->answer($base)));

        $withNet = $base;
        $withNet['network'] = self::ok(['found' => true, 'frame' => 2, 'requests' => [
            ['request' => 7, 'method' => 'GET', 'url' => '/x', 'status' => 200],
        ]]);
        $text = self::text($this->answer($withNet));
        self::assertStringNotContainsString('先看父边', $text);
        self::assertStringContainsString('#7 GET /x(200)', $text);

        $noRebuild = $base;
        $noRebuild['causality'] = self::ok(['found' => true, 'frame' => 2, 'rebuilt' => false, 'causes' => []]);
        self::assertStringNotContainsString('先看父边', self::text($this->answer($noRebuild)));
    }

    /** 类定义回退必须自报家门：那一行不是这段 UI 的调用点。 */
    public function testSourceSaysWhenItFellBackToTheClass(): void
    {
        $byType = self::text($this->answer(['source' => self::ok([
            'file' => 'src/Widget/Card.php', 'line' => 68, 'via' => 'type', 'type' => 'Card',
        ])]));
        self::assertStringContainsString('src/Widget/Card.php:68', $byType);
        self::assertStringContainsString('类定义', $byType);

        $bySite = self::text($this->answer(['source' => self::ok([
            'file' => 'src/Widget/Card.php', 'line' => 12, 'via' => 'site', 'method' => 'Card::build',
        ])]));
        self::assertStringContainsString('Card::build', $bySite);
        self::assertStringNotContainsString('类定义', $bySite);
    }

    /** 裸浮点进终端会让人怀疑数据，而不是怀疑格式化。 */
    public function testFloatNoiseIsRounded(): void
    {
        $text = self::text($this->answer(['geometry' => self::geometry(21.199999999999996, 8.0, 2, false)]));

        self::assertStringContainsString('21.2×8', $text);
        self::assertStringNotContainsString('199999999996', $text);
    }

    /** 号没见过也要给一行可读的头，而不是抛异常或空白。 */
    public function testUnknownNodeStillRendersItsHead(): void
    {
        $text = self::text($this->answer([
            'identity' => self::ok(['type' => '', 'path' => '', 'status' => 'unknown']),
        ]));

        self::assertStringContainsString('节点 #2  @帧 2', $text);
        self::assertStringContainsString('unknown', $text);
    }
}
