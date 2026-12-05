<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Debug;

use Drift\DevTools\Debug\Thresholds;
use Drift\DevTools\Session\SessionQueries;
use Drift\DevTools\View\Web;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * Web 内存面板判据：后端走查询面、前端只画不算。
 *
 * 内存是 L2 内省（A55）—— 不进包、不进指纹。这里最怕的不是画错一行，而是把
 * "这个会话没有活树可问"画成"活树里没有对象"：两种空在屏幕上长得一样，
 * 结论却相反。所以判据既钉载荷原样带出，也钉前端对两种空分开说。
 */
final class WebMemoryTest extends SmokeTestCase
{
    /**
     * @param array<string, array<string, mixed>> $answers
     * @return array{0: Web, 1: SessionQueries}
     */
    private function web(array $answers): array
    {
        $queries = new class($answers) implements SessionQueries {
            /** @var list<array{0: string, 1: array<string, mixed>}> */
            public array $calls = [];

            /** @param array<string, array<string, mixed>> $answers */
            public function __construct(private readonly array $answers)
            {
            }

            public function query(string $name, array $args = []): array
            {
                $this->calls[] = [$name, $args];

                return $this->answers[$name] ?? [];
            }
        };

        return [new Web($queries, 'fake', Thresholds::default(), __DIR__), $queries];
    }

    /** @return array<string, mixed> */
    private function body(array $response): array
    {
        $decoded = \json_decode($response['body'], true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function functionOf(string $js, string $name): string
    {
        $start = \strpos($js, $name);
        self::assertIsInt($start, "找不到 {$name}");
        $end = \strpos($js, "\nasync function ", $start + 1);
        if ($end === false) {
            $end = \strpos($js, "\nfunction ", $start + 1);
        }
        self::assertIsInt($end, "找不到 {$name} 的结尾");

        return \substr($js, $start, $end - $start);
    }

    public function testMemoryRouteForwardsTheQueryVerbatim(): void
    {
        $sample = [
            'found' => true,
            'frame' => 7,
            'limit' => 40,
            'process' => ['usage' => 1024, 'peak' => 2048, 'gc' => ['roots' => 3, 'collected' => 5]],
            'live' => [
                'objects' => 9,
                'elements' => 4,
                'types' => 2,
                'rows' => [['kind' => 'widget', 'type' => 'Text', 'objects' => 3, 'maxAge' => 6, 'fresh' => 1]],
                'omitted' => 0,
            ],
            'isEvidence' => false,
        ];
        [$web, $queries] = $this->web(['memory' => $sample]);

        $res = $web->route('GET', '/api/memory', ['limit' => 12]);
        check('内存路由有回执', $res['status'] === 200, (string) $res['status']);
        $seen = $queries->calls;
        check('走查询面且透传 limit', \count($seen) === 1
            && ($seen[0][0] ?? '') === 'memory'
            && ($seen[0][1]['limit'] ?? 0) === 12, \json_encode($seen));
        check('载荷逐值原样带出', $this->body($res) === $sample, $res['body']);
    }

    public function testUnavailableIsNotAnEmptyTree(): void
    {
        $js = (string) \file_get_contents(\dirname(__DIR__, 3) . '/devtools/View/web/app.js');
        $render = $this->functionOf($js, 'function renderMemory()');
        $load = $this->functionOf($js, 'async function loadMemory()');

        check('读取失败留 null 而不是空表', \str_contains($load, 'state.memory = null'), $load);
        check('null 说成不支持（需要活树）', \str_contains($render, '这个会话不支持内存内省（需要活树）'), $render);
        check('found=false 保留后端理由', \str_contains($render, 'answer.reason'), $render);
        check('有数据才画表', \str_contains($render, 'const rows = live.rows') && \str_contains($render, 'el(\'table\')'), $render);
        check('前端不排序（顺序来自查询层）', !\str_contains($render, '.sort('), $render);
        check('前端不重算阈值', !\str_contains($render, 'maxAge >') && !\str_contains($render, 'fresh <'), $render);
    }

    public function testPanelDeclaresItsNonEvidenceBoundary(): void
    {
        $html = (string) \file_get_contents(\dirname(__DIR__, 3) . '/devtools/View/web/index.html');
        $js = (string) \file_get_contents(\dirname(__DIR__, 3) . '/devtools/View/web/app.js');

        check('面板容器在', \str_contains($html, 'id="memrows"'), 'index.html 没有内存面板');
        check('计数在', \str_contains($html, 'id="memcount"'), 'index.html 没有内存计数');
        check('非证据免责行常驻', \str_contains($html, '不是证据、不进指纹'), $html);
        check('刷新链接上内存', \str_contains($js, 'loadAsync(), loadMemory()'), '内存面板不会随刷新更新');
        check('页面读的是新路由', \str_contains($js, "get('/api/memory?limit=40')"), 'app.js 没有内存接线');
    }
}
