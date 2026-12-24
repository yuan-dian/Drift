<?php
declare(strict_types=1);

namespace Drift\Dev;

/**
 * Skia / 文本桥并发自检的驱动：编译 + 运行（供闸门调用）。
 *
 * ```
 * php tools/skia-bridge-selftest/run.php
 * ```
 *
 * 为什么是独立可执行程序：PHP 侧单线程调不出并发；桥里却有进程级缓存与函数内
 * 复用缓冲，多线程渲染（GPU / 异步光栅前置）一上来就会撞数据竞争。
 *
 * 退出码：0 全过；1 判据失败或源码编不过；2 本机没 Win32 工具链 / 没 Skia 依赖包（没测到）。
 */

use Drift\Dev\Doctor\Environment;
use Drift\Dev\Doctor\EnvironmentException;

require_once __DIR__ . '/../autoload.php';

/**
 * @param list<string> $cmd
 * @param array<string, string> $env
 * @return array{0: int, 1: string}
 */
function skiaBridgeRun(array $cmd, string $cwd, array $env): array
{
    $process = proc_open(
        $cmd,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
        $env,
        ['bypass_shell' => true],
    );
    if (!is_resource($process)) {
        return [127, '启动失败：' . implode(' ', $cmd)];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out . $err];
}

function skiaBridgeMain(): int
{
    if (PHP_OS_FAMILY !== 'Windows') {
        fwrite(STDERR, "skia-bridge-selftest：本驱动只配了 Win32 工具链，非 Windows 跳过\n");

        return 2;
    }

    $root = dirname(__DIR__, 2);
    $skiaRoot = $root . '/cpp/skia';
    $skiaLibDir = $skiaRoot . '/out/Release-x64';
    if (!is_file($skiaLibDir . '/skia.lib') || !is_file($skiaLibDir . '/harfbuzz.lib')) {
        fwrite(STDERR, "skia-bridge-selftest：没有 Skia 依赖包（先跑 php tools/fetch-deps.php），跳过\n");

        return 2;
    }
    $font = $root . '/cpp/fonts/NotoSansSC-Regular.ttf';
    if (!is_file($font)) {
        fwrite(STDERR, "skia-bridge-selftest：没有内置字体 {$font}（先跑 php tools/fetch-deps.php），跳过\n");

        return 2;
    }

    try {
        $prepared = Environment::prepare($root);
    } catch (EnvironmentException $e) {
        fwrite(STDERR, "skia-bridge-selftest：工具链不全，跳过（{$e->getMessage()}）\n");

        return 2;
    }

    $buildDir = $root . '/_build/skia-bridge-selftest';
    if (!is_dir($buildDir) && !mkdir($buildDir, 0777, true) && !is_dir($buildDir)) {
        fwrite(STDERR, "skia-bridge-selftest：建不出构建目录 {$buildDir}\n");

        return 1;
    }
    $exe = $buildDir . '/skia-bridge-selftest.exe';
    $sources = [
        __DIR__ . '/main.cc',
        __DIR__ . '/shim/phpx.h',
        $root . '/cpp-src/skia/drift_skia.cc',
        $root . '/cpp-src/skia/drift_text.cc',
    ];
    $built = is_file($exe) ? (int) filemtime($exe) : 0;
    $needBuild = $built === 0;
    foreach ($sources as $source) {
        if (is_file($source) && (int) filemtime($source) > $built) {
            $needBuild = true;
            break;
        }
    }

    if ($needBuild) {
        $cl = Environment::msvcRoot() . '/bin/Hostx64/x64/cl.exe';
        if (!is_file($cl)) {
            fwrite(STDERR, "skia-bridge-selftest：找不到 cl.exe（{$cl}）\n");

            return 2;
        }
        $command = [
            $cl, '/nologo', '/std:c++20', '/utf-8', '/EHsc', '/O2', '/MT', '/wd4267',
            '/DGR_GL_FUNCTION_TYPE=__stdcall',
            '/I' . __DIR__ . '/shim',
            '/I' . $skiaRoot,
            __DIR__ . '/main.cc',
            $root . '/cpp-src/skia/drift_skia.cc',
            $root . '/cpp-src/skia/drift_text.cc',
            '/Fe:' . $exe,
            '/link',
            '/LIBPATH:' . $skiaLibDir,
            'skia.lib', 'harfbuzz.lib', 'skcms.lib', 'expat.lib', 'freetype2.lib',
            'libpng.lib', 'zlib.lib', 'libjpeg.lib', 'libwebp.lib', 'wuffs.lib',
            'bentleyottmann.lib',
            'user32.lib', 'gdi32.lib', 'advapi32.lib', 'shell32.lib', 'imm32.lib',
            'windowscodecs.lib', 'opengl32.lib', 'msimg32.lib', 'dwrite.lib',
            'gdiplus.lib', 'ole32.lib',
        ];
        [$code, $output] = skiaBridgeRun($command, $buildDir, $prepared->env);
        if ($code !== 0) {
            fwrite(STDERR, "skia-bridge-selftest：编译失败\n{$output}\n");

            return 1;
        }
    }

    [$code, $output] = skiaBridgeRun([$exe, $font], $buildDir, $prepared->env);
    echo $output;

    return $code === 0 ? 0 : 1;
}

exit(skiaBridgeMain());
