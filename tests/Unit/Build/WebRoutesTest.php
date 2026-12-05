<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Build;

use Drift\Dev\Build\WebRoutes;
use PHPUnit\Framework\TestCase;

final class WebRoutesTest extends TestCase
{
    public function testDiffRoutesCatchesDeadRouteAndBrokenLink(): void
    {
        $this->assertSame([], WebRoutes::diffRoutes(['/api/a', '/api/b'], ['/api/a', '/api/b'], []));

        $dead = WebRoutes::diffRoutes(['/api/a', '/api/b'], ['/api/a'], []);
        $this->assertCount(1, $dead);
        $this->assertStringContainsString('死路由：/api/b', $dead[0]);

        $broken = WebRoutes::diffRoutes(['/api/a'], ['/api/a', '/api/ghost'], []);
        $this->assertCount(1, $broken);
        $this->assertStringContainsString('断链：前端在调 /api/ghost', $broken[0]);
    }

    public function testExternalRoutesAndStaticPathsDoNotCountAsDead(): void
    {
        $this->assertSame(
            [],
            WebRoutes::diffRoutes(['/api/a', '/api/b'], ['/api/a'], ['/api/b' => '只给外部消费者'])
        );
        $this->assertSame([], WebRoutes::diffRoutes(['/', '/app.js'], [], []));
    }

    public function testDiffIdsCatchesMissingElement(): void
    {
        $this->assertSame([], WebRoutes::diffIds(['tree', 'hint'], ['tree', 'hint', 'stage']));

        $missing = WebRoutes::diffIds(['tree', 'ghost'], ['tree']);
        $this->assertCount(1, $missing);
        $this->assertStringContainsString("getElementById('ghost')", $missing[0]);
    }

    public function testNonEmptyGuardCatchesDegeneratedParsers(): void
    {
        $this->assertSame([], WebRoutes::auditNonEmpty(['/api/a'], ['/api/a'], ['tree']));

        $errors = WebRoutes::auditNonEmpty([], [], []);
        $this->assertCount(3, $errors);
        $this->assertStringContainsString('后端路由解析出 0 条', $errors[0]);
        $this->assertStringContainsString('前端 /api 引用解析出 0 条', $errors[1]);
        $this->assertStringContainsString('元素 id解析出 0 条', $errors[2]);
    }

    public function testAssetAuditCatchesMissingFileAndUnclassifiedRoute(): void
    {
        $exists = static fn (string $name): bool => $name === 'app.js';
        $errors = WebRoutes::auditAssets(['app.js', 'ghost.css'], ['/api/a', '/', '/app.js', '/orphan'], $exists);

        $this->assertCount(2, $errors);
        $this->assertStringContainsString('asset 缺文件：ghost.css', $errors[0]);
        $this->assertStringContainsString('未归类路由：/orphan', $errors[1]);
    }

    public function testParsersCoverBothRouteSources(): void
    {
        $php = <<<'PHP'
        <?php
        final class Web {
            public function route(string $path): void {
                if ($path === '/api/ctl') { return; }
                match ($path) {
                    '/api/tree-diff' => null,
                };
            }
            private function asset(string $name): string { return $name; }
        }
        PHP;
        $this->assertSame(['/api/ctl', '/api/tree-diff'], WebRoutes::parseRoutes($php));
        $this->assertSame([], WebRoutes::parseRoutes("<?php\n// public function route( 只是注释"));

        $js = "fetch('/api/tree-diff'); img.src = '/api/shot?serial=' + n;";
        $this->assertSame(['/api/tree-diff', '/api/shot'], WebRoutes::parseRefs($js));
        $this->assertSame(['tree', 'hint'], WebRoutes::parseIds(
            "getElementById('tree'); getElementById('hint');"
        ));
        $this->assertSame(['stage'], WebRoutes::parseHtmlIds('<div id="stage"><span id="stage"></span></div>'));
    }
}
