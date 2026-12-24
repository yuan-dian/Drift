<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Dev\Golden;

use Drift\Dev\Golden\GoldenEnvironment;
use Drift\Rendering\RenderBackend;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * golden 环境指纹与基线路径规则（`GoldenEnvironment`）。
 *
 * ★ 为什么值得测：基线身份 = (场景, 后端, 环境指纹)。路径拼错会让两个后端互相覆盖；
 *   指纹少取一个输入（字模 / 字体 / Skia 修订）则环境变了还照绿 —— 两者都是静默失效。
 */
final class GoldenEnvironmentTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/drift-golden-env-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Text', 0777, true);
        mkdir($this->root . '/cpp/fonts', 0777, true);
        file_put_contents($this->root . '/src/Text/CjkGlyphData.php', '<?php // cjk v1');
        file_put_contents($this->root . '/src/Text/LatinGlyphData.php', '<?php // latin v1');
        foreach (GoldenEnvironment::BUNDLED_FONTS as $i => $name) {
            file_put_contents($this->root . '/cpp/fonts/' . $name, 'font-' . $i);
        }
        file_put_contents($this->root . '/deps.lock.json', json_encode([
            'skiaRevision' => 'rev-a',
            'depsTag' => 'deps-v9',
        ]));
        file_put_contents($this->root . '/DEPS_VERSION', "deps-v9\n");
    }

    protected function tearDown(): void
    {
        if ($this->root === '' || !is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    #[Test]
    public function baselinePathsAreDistinctPerBackend(): void
    {
        $skia = GoldenEnvironment::baselinePath('golden', 'page/X', RenderBackend::Skia);
        $soft = GoldenEnvironment::baselinePath('golden', 'page/X', RenderBackend::Soft);
        self::assertSame('golden/page/X/expected.skia.rgba.gz', $skia);
        self::assertSame('golden/page/X/expected.soft.rgba.gz', $soft);
        self::assertNotSame($skia, $soft);
        self::assertSame('golden/page/X/meta.skia.json', GoldenEnvironment::metaPath('golden', 'page/X', RenderBackend::Skia));
        self::assertStringEndsWith('/actual/skia', GoldenEnvironment::actualDir('golden', 'page/X', RenderBackend::Skia));
        self::assertStringEndsWith('/diff/soft', GoldenEnvironment::diffDir('golden', 'page/X', RenderBackend::Soft));
        self::assertStringEndsWith('/inspect/skia', GoldenEnvironment::inspectDir('golden', 'page/X', RenderBackend::Skia));
    }

    #[Test]
    public function softFingerprintTracksGlyphData(): void
    {
        $before = GoldenEnvironment::fingerprint(RenderBackend::Soft, $this->root);
        self::assertSame('soft-raster', $before['backend']);
        self::assertSame('deterministic-bitmap', $before['text']);

        file_put_contents($this->root . '/src/Text/CjkGlyphData.php', '<?php // cjk v2');
        $after = GoldenEnvironment::fingerprint(RenderBackend::Soft, $this->root);

        self::assertNotSame($before['glyphs'], $after['glyphs']);
        self::assertNotSame(
            GoldenEnvironment::fingerprintId($before),
            GoldenEnvironment::fingerprintId($after),
        );
    }

    #[Test]
    public function skiaFingerprintTracksFontsAndSkiaRevision(): void
    {
        $before = GoldenEnvironment::fingerprint(RenderBackend::Skia, $this->root);
        self::assertSame('skia-cpu', $before['backend']);
        self::assertSame('native-harfbuzz', $before['text']);
        self::assertSame('rev-a', $before['skia']);
        self::assertSame('deps-v9', $before['deps']);
        self::assertIsArray($before['fonts']);

        file_put_contents($this->root . '/cpp/fonts/NotoSansSC-Regular.ttf', 'font-changed');
        $fontChanged = GoldenEnvironment::fingerprint(RenderBackend::Skia, $this->root);
        self::assertNotSame(
            GoldenEnvironment::fingerprintId($before),
            GoldenEnvironment::fingerprintId($fontChanged),
        );

        file_put_contents($this->root . '/deps.lock.json', json_encode([
            'skiaRevision' => 'rev-b',
            'depsTag' => 'deps-v9',
        ]));
        $revChanged = GoldenEnvironment::fingerprint(RenderBackend::Skia, $this->root);
        self::assertNotSame(
            GoldenEnvironment::fingerprintId($fontChanged),
            GoldenEnvironment::fingerprintId($revChanged),
        );
    }

    #[Test]
    public function skiaFingerprintFailsLoudlyWithoutBundledFontOrRevision(): void
    {
        unlink($this->root . '/cpp/fonts/NotoSansSC-Bold.ttf');
        try {
            GoldenEnvironment::fingerprint(RenderBackend::Skia, $this->root);
            self::fail('缺内置字体必须抛异常，不能静默退回系统字体');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('NotoSansSC-Bold.ttf', $e->getMessage());
        }

        file_put_contents($this->root . '/cpp/fonts/NotoSansSC-Bold.ttf', 'font-1');
        file_put_contents($this->root . '/deps.lock.json', json_encode(['depsTag' => 'deps-v9']));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('skiaRevision');
        GoldenEnvironment::fingerprint(RenderBackend::Skia, $this->root);
    }

    #[Test]
    public function describeMismatchReportsOnlyChangedKeys(): void
    {
        $a = ['backend' => 'skia-cpu', 'text' => 'native-harfbuzz', 'fonts' => ['a' => '1'], 'skia' => 'rev-a'];
        $b = ['backend' => 'skia-cpu', 'text' => 'native-harfbuzz', 'fonts' => ['a' => '2'], 'skia' => 'rev-b'];
        $lines = GoldenEnvironment::describeMismatch($a, $b);
        self::assertCount(2, $lines);
        self::assertStringStartsWith('fonts：', $lines[0]);
        self::assertStringStartsWith('skia：', $lines[1]);
        self::assertSame([], GoldenEnvironment::describeMismatch($a, $a));
    }
}
