<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Debug;

use Drift\DevTools\View\Props;
use PHPUnit\Framework\TestCase;

/**
 * 属性视图判据：纯函数 + 投影自带预算 + 查不到时说人话。
 *
 * 这里防的是"看起来正常的假报告"：把 10000 行数据铺满终端、把裁剪过的字段
 * 说成完整、查不到时输出一片空白 —— 三种都不报错，但读者会据此下结论。
 */
final class PropsViewTest extends TestCase
{
    public function testSameAnswerGivesByteIdenticalLines(): void
    {
        $answer = [
            'found' => true,
            'node' => 4,
            'widget' => 'Text',
            'element' => 'StatelessElement',
            'state' => null,
            'liveFrame' => 2,
            'fields' => [
                ['owner' => 'Text', 'name' => 'content', 'value' => ['kind' => 'string', 'value' => 'hi']],
            ],
            'omitted' => 0,
            'cut' => 0,
            'cycles' => 0,
            'costMs' => 0.125,
        ];

        self::assertSame(Props::lines($answer), Props::lines($answer));
        $text = \implode("\n", Props::lines($answer));
        self::assertStringContainsString('节点 #4', $text);
        self::assertStringContainsString('Text（StatelessElement）', $text);
        self::assertStringContainsString('第 2 帧现读', $text);
        self::assertStringContainsString('不进证据包', $text);
        self::assertStringContainsString('"hi"', $text);
    }

    public function testDetailBudgetIsReported(): void
    {
        $items = [];
        for ($i = 0; $i < 40; ++$i) {
            $items[] = ['key' => (string) $i, 'value' => ['kind' => 'scalar', 'value' => $i]];
        }
        $answer = [
            'found' => true,
            'node' => 1,
            'widget' => 'X',
            'element' => 'StatelessElement',
            'state' => null,
            'liveFrame' => 1,
            'fields' => [
                [
                    'owner' => 'X',
                    'name' => 'rows',
                    'value' => ['kind' => 'list', 'count' => 40, 'items' => $items, 'omitted' => 0],
                ],
            ],
            'omitted' => 3,
            'cut' => 2,
            'cycles' => 1,
            'costMs' => 1.0,
        ];

        $lines = Props::lines($answer);
        $text = \implode("\n", $lines);
        self::assertLessThanOrEqual(30, \count($lines), '投影必须有明细预算');
        self::assertStringContainsString('明细另省略 28 项', $text);
        self::assertStringContainsString('省略 3', $text);
        self::assertStringContainsString('截断 2 处', $text);
        self::assertStringContainsString('循环引用 1 处', $text);
    }

    public function testMissNamesReason(): void
    {
        $answer = [
            'found' => false,
            'node' => 99,
            'reason' => 'reflection-unavailable',
        ];
        $lines = Props::lines($answer);

        self::assertCount(1, $lines);
        $text = $lines[0];
        self::assertStringContainsString('reflection-unavailable', $text);
        self::assertStringNotContainsString('窗口', $text);
    }

    /**
     * 终端与 Web 是同一份行模型的两个出口，不是两套说法。
     *
     * 变异：在 `lines()` 里加一行只给终端看的内容 ⇒ 条数对不上，必红。
     */
    public function testLinesAreOnlyARenderingOfRows(): void
    {
        $answer = [
            'found' => true,
            'node' => 2,
            'widget' => 'Table',
            'element' => 'StatefulElement',
            'state' => 'TableState',
            'liveFrame' => 5,
            'fields' => [
                [
                    'owner' => 'Table',
                    'name' => 'rows',
                    'value' => [
                        'kind' => 'list',
                        'count' => 2,
                        'items' => [
                            ['key' => '0', 'value' => ['kind' => 'scalar', 'value' => 1]],
                            ['key' => '1', 'value' => ['kind' => 'scalar', 'value' => 2]],
                        ],
                        'omitted' => 0,
                    ],
                ],
                ['owner' => 'TableState', 'name' => 'page', 'value' => ['kind' => 'scalar', 'value' => 3]],
            ],
            'omitted' => 1,
            'cut' => 0,
            'cycles' => 0,
            'costMs' => 0.5,
        ];

        $view = Props::rows($answer);
        self::assertSame(2, $view['total']);
        self::assertCount(2, $view['groups'], '两个不同 owner 就是两组');

        $details = 0;
        foreach ($view['groups'] as $group) {
            foreach ($group['fields'] as $field) {
                $details += \count($field['detail']);
            }
        }
        $lines = Props::lines($answer);
        // 1 标题 + 每组一行 owner + 每字段一行 + 明细行 + 注脚行
        self::assertCount(
            1 + \count($view['groups']) + $view['total'] + $details + \count($view['notes']),
            $lines,
        );

        $text = \implode("\n", $lines);
        foreach ($view['groups'] as $group) {
            self::assertStringContainsString($group['owner'], $text);
            foreach ($group['fields'] as $field) {
                self::assertStringContainsString($field['name'], $text);
                self::assertStringContainsString($field['value'], $text);
            }
        }
    }

    /**
     * 分组只合并**相邻**的同名 owner，不重排。
     *
     * 字段顺序是反射读出来的声明顺序；为了"看起来整齐"把同一 owner 全局聚合，
     * 就是用呈现方便换掉了一个事实。变异：改成按 owner 全局聚合 ⇒ 本判据红。
     */
    public function testGroupsDoNotReorderFields(): void
    {
        $field = static fn(string $owner, string $name, int $value): array => [
            'owner' => $owner,
            'name' => $name,
            'value' => ['kind' => 'scalar', 'value' => $value],
        ];
        $answer = [
            'found' => true,
            'node' => 7,
            'widget' => 'X',
            'element' => 'Element',
            'state' => null,
            'liveFrame' => 1,
            'fields' => [$field('A', 'a1', 1), $field('B', 'b1', 2), $field('A', 'a2', 3)],
            'omitted' => 0,
            'cut' => 0,
            'cycles' => 0,
            'costMs' => 0.0,
        ];

        $view = Props::rows($answer);
        self::assertSame(['A', 'B', 'A'], \array_column($view['groups'], 'owner'), '非相邻的同名 owner 不许合并');
        self::assertSame(3, $view['total']);
        self::assertSame(['a1'], \array_column($view['groups'][0]['fields'], 'name'));
        self::assertSame(['a2'], \array_column($view['groups'][2]['fields'], 'name'));
    }

    /** 相邻同名 owner 合成一组，两个字段同属一组时 owner 只出现一次。 */
    public function testAdjacentSameOwnerMergesIntoOneGroup(): void
    {
        $answer = [
            'found' => true,
            'node' => 3,
            'widget' => 'Y',
            'element' => 'Element',
            'state' => null,
            'liveFrame' => 1,
            'fields' => [
                ['owner' => 'Long\Widget\Owner', 'name' => 'a', 'value' => ['kind' => 'scalar', 'value' => 1]],
                ['owner' => 'Long\Widget\Owner', 'name' => 'b', 'value' => ['kind' => 'scalar', 'value' => 2]],
            ],
            'omitted' => 0,
            'cut' => 0,
            'cycles' => 0,
            'costMs' => 0.0,
        ];

        $view = Props::rows($answer);
        self::assertCount(1, $view['groups']);
        self::assertSame(['a', 'b'], \array_column($view['groups'][0]['fields'], 'name'));

        $lines = Props::lines($answer);
        self::assertSame(1, \count(\array_filter($lines, static fn(string $l): bool => \trim($l) === 'Long\Widget\Owner')));
    }
}
