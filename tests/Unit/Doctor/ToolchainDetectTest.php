<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Doctor;

use Drift\Dev\Doctor\Environment;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MSVC / SDK 自动探测：按真实目录形状注入，判据与实现不同源。
 *
 * ★ 不依赖本机装了哪版 VS：临时目录造一高一低两个版本 + 一个残缺 SDK，
 *   验证「选最高完整版本」「vswhere 返回空优雅回退」「DRIFT_MSVC 优先」。
 */
final class ToolchainDetectTest extends TestCase
{
    private string $tmp = '';

    protected function tearDown(): void
    {
        putenv('DRIFT_MSVC');
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->tmp);
        }
        parent::tearDown();
    }

    #[Test]
    public function nonWindowsReturnsEmpty(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('仅非 Windows 平台走此分支');
        }
        self::assertSame(
            ['msvc' => null, 'msvcVersion' => null, 'kits' => null, 'sdkVersion' => null],
            Environment::detectToolchain(),
        );
    }

    #[Test]
    public function picksHighestCompleteMsvcAndSdk(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('探测逻辑仅 Windows 生效');
        }
        $pf86 = $this->fixture();
        $vs = str_replace('/', '\\', $this->tmp . '/vs');

        $got = Environment::detectToolchain(static fn (): string => $vs, $pf86);

        self::assertSame($this->tmp . '/vs/VC/Tools/MSVC/14.51.36231', $got['msvc']);
        self::assertSame('14.51.36231', $got['msvcVersion']);
        self::assertSame($pf86 . '/Windows Kits/10', $got['kits']);
        self::assertSame('10.0.22621.0', $got['sdkVersion'], '残缺的 10.0.26100.0 必须被跳过');
    }

    #[Test]
    public function vswhereMissingFallsBackToNullWithoutBreakingSdk(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('探测逻辑仅 Windows 生效');
        }
        $pf86 = $this->fixture();

        $got = Environment::detectToolchain(static fn (): string => '', $pf86);

        self::assertNull($got['msvc']);
        self::assertNull($got['msvcVersion']);
        self::assertSame($pf86 . '/Windows Kits/10', $got['kits']);
        self::assertSame('10.0.22621.0', $got['sdkVersion']);
    }

    #[Test]
    public function envOverrideWinsOverDetection(): void
    {
        putenv('DRIFT_MSVC=D:/custom-msvc');
        self::assertSame('D:/custom-msvc', Environment::msvcRoot());
    }

    private function fixture(): string
    {
        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/drift-toolchain-' . getmypid();
        $pf86 = $this->tmp . '/Program Files (x86)';
        $kits = $pf86 . '/Windows Kits/10';

        $this->mkdir("{$kits}/Include/10.0.22621.0/um");
        $this->mkdir("{$kits}/Include/10.0.22621.0/ucrt");
        $this->mkdir("{$kits}/Include/10.0.26100.0/um"); // 缺 ucrt / Lib，应判残缺
        $this->mkdir("{$kits}/Lib/10.0.22621.0/um/x64");

        $this->mkdir($this->tmp . '/vs/VC/Tools/MSVC/14.40.33810/bin/Hostx64/x64');
        $this->mkdir($this->tmp . '/vs/VC/Tools/MSVC/14.51.36231/bin/Hostx64/x64');
        file_put_contents($this->tmp . '/vs/VC/Tools/MSVC/14.40.33810/bin/Hostx64/x64/cl.exe', 'x');
        file_put_contents($this->tmp . '/vs/VC/Tools/MSVC/14.51.36231/bin/Hostx64/x64/cl.exe', 'x');

        return $pf86;
    }

    private function mkdir(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            self::fail("建不出 {$path}");
        }
    }
}
