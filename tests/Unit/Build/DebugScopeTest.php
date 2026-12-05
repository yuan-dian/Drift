<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Build;

use Drift\Dev\Build\DebugScope;
use PHPUnit\Framework\TestCase;

final class DebugScopeTest extends TestCase
{
    public function testAuditDirCatchesExtraAndMissingResidents(): void
    {
        $allowed = DebugScope::WRITE_FACE;
        $extra = DebugScope::auditDir([...$allowed, 'src/Debug/Session/Query.php'], $allowed);
        $this->assertCount(1, $extra);
        $this->assertStringContainsString('src/Debug/Session/Query.php', $extra[0]);

        $missing = DebugScope::auditDir(array_slice($allowed, 1), $allowed);
        $this->assertCount(1, $missing);
        $this->assertStringContainsString($allowed[0], $missing[0]);

        $this->assertSame([], DebugScope::auditDir($allowed, $allowed));
    }

    public function testAuditStrayRefsOnlyLooksAtCode(): void
    {
        $this->assertCount(1, DebugScope::auditStrayRefs([
            'src/Widget/Element.php' => 'new \\Drift\\DevTools\\Session\\Query();',
        ]));

        $comment = DebugScope::codeOnly("<?php\n// 审查面在 Drift\\DevTools\\Session\\Query\n");
        $this->assertSame([], DebugScope::auditStrayRefs(['src/Widget/Element.php' => $comment]));

        $docblock = DebugScope::codeOnly("<?php\n/** @see \\Drift\\DevTools\\Session\\Query */\nnew \\Drift\\Debug\\Session\\Recorder();\n");
        $this->assertSame([], DebugScope::auditStrayRefs(['src/Widget/Element.php' => $docblock]));
    }

    public function testAuditSourcesCatchesDevtoolsRoots(): void
    {
        $root = dirname(__DIR__, 3);
        $bad = ['', 'devtools', 'devtools/Session', DebugScope::normalise($root . '/examples/hello', $root, '../../devtools')];
        foreach ($bad as $source) {
            $this->assertCount(1, DebugScope::auditSources([$source]), $source);
        }

        $this->assertSame([], DebugScope::auditSources(['src', 'examples/hello', 'cpp-src/core', 'dev', 'devtools2']));
    }

    public function testAuditIgnoreCatchesLegacyEntries(): void
    {
        foreach (['src/Debug/Protocol', 'src/Debug/Session/Query.php', 'src/App/DebugSession.php', 'devtools'] as $bad) {
            $this->assertCount(1, DebugScope::auditIgnore([$bad]), $bad);
        }

        $this->assertSame([], DebugScope::auditIgnore(['build', 'tests', 'mock-server.php']));
    }

    public function testListSectionReadsTopLevelLists(): void
    {
        $yml = <<<'YAML'
sources:
  - ../../src
  - path: ../../devtools
    if: linux
ignore:
  - build
YAML;

        $this->assertSame(['../../src', '../../devtools'], DebugScope::listSection($yml, 'sources'));
        $this->assertSame(['build'], DebugScope::listSection($yml, 'ignore'));
        $this->assertNull(DebugScope::listSection($yml, 'missing'));
    }

    public function testRealRepositoryDebugScopeIsClean(): void
    {
        $root = dirname(__DIR__, 3);

        $this->assertSame([], DebugScope::auditDir(DebugScope::debugFiles($root), DebugScope::WRITE_FACE));
        $this->assertSame([], DebugScope::auditStrayRefs(DebugScope::srcCode($root)));
    }
}
