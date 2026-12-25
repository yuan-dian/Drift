<?php
declare(strict_types=1);

/**
 * AOT 发布包的组成清单 —— CI 打包、完整性校验、README 说明共用这一份。
 *
 * ## 为什么必须自带运行时
 *
 * AOT exe **不是纯静态**：导入表里明确有 phpx.dll / php8ts.dll / VCRUNTIME140*.dll，
 * 而 phpx.dll 又传递依赖 GMP / MPFR / decimal 三个数字库。这些 DLL 任何 Windows
 * 或普通 PHP 发行版都不会全有；缺一个就是 0xC0000135 (STATUS_DLL_NOT_FOUND)，
 * Windows 只弹系统级"找不到 DLL"对话框，没有任何可读诊断。
 *
 * ## 为什么 php.ini 必须相对路径
 *
 * 构建期的 php.ini（`drift-build` 生成）写死构建机 PHP 的绝对路径，那是给
 * probe 注入 PHPRC 用的。分发包必须另写 `extension_dir = "ext/"`，让 phpx
 * 以 exe 所在目录解析 —— 用户解压到哪都能跑，不绑构建机路径。
 *
 * ## 字体是可选增强
 *
 * C++ 桥先查 exe 旁 `fonts/`（确定性 / 离线），再查系统字体目录；
 * 默认包可以不带 NotoSansSC。`--require-fonts` 用于校验“带字体”的确定性包。
 *
 * ## 预算门（--json / --max-mb / --baseline）
 *
 * 原有调用（只给包目录 + 目标名 + 可选 `--require-fonts`）逐字节保持兼容：只校验
 * 完整性、打印 MB。预算门另给三条机器无关断言：
 *   · `--json`            把清单 / 字节数 / 缺失项打成可断言 JSON（供 CI 归档或下游消费）
 *   · `--max-mb=<float>`  必需文件总字节超上限红（软门绝对上限，阈值由调用方给，脚本不内置）
 *   · `--baseline=<json>` 与基线比对必需文件字节 / 件数（有意增长须重录基线；漂移红）
 *     `--write-baseline=<json>` 从当前已备好的包目录写一份基线
 * 包体字节来自确定的 deps 运行时 + 目标 exe，同一工具链下与机器无关；墙钟不进本门。
 *
 * 用法： php tools/ci/aot-package-files.php <包目录> [目标名] [--require-fonts]
 *                                            [--json] [--max-mb=<float>]
 *                                            [--baseline=<json> | --write-baseline=<json>]
 */

/**
 * 包内必须有。键是包内相对路径（`/` 分隔），值是"为什么不能少"。
 * 与 CI 的 Pack AOT runtime 步骤逐项对应；新增/删除必须两边同步。
 *
 * @return array<string, string>
 */
function aotPackageRequiredFiles(string $target = 'hello'): array
{
    return [
        $target . '.exe'                => 'AOT 产物本体',
        'php.ini'                      => '运行时配置（extension_dir 必须是相对 ext/）',
        'phpx.dll'                     => 'PHPX 运行时（TypePHP 专有，导入表直接依赖）',
        'php8ts.dll'                   => 'ZendVM（ZTS 构建，导入表直接依赖）',
        'gmp-10.dll'                   => 'GMP：phpx.dll 传递依赖',
        'mpfr-6.dll'                   => 'MPFR：phpx.dll 传递依赖',
        'libmpdec-4.0.1.dll'           => 'decimal：phpx.dll 传递依赖',
        'libmpdec++-4.0.1.dll'         => 'decimal C++：phpx.dll 传递依赖',
        'vcruntime140.dll'             => 'MSVC 运行库（exe / php8ts.dll / phpx.dll 导入）',
        'vcruntime140_1.dll'           => 'MSVC 运行库（exe / phpx.dll 导入）',
        'msvcp140.dll'                 => 'MSVC C++ 运行库（phpx.dll 导入）',
        'libcrypto-3-x64.dll'          => 'openssl 扩展依赖',
        'libssl-3-x64.dll'             => 'openssl 扩展依赖',
        'libssh2.dll'                  => 'curl 扩展依赖',
        'nghttp2.dll'                  => 'curl 扩展依赖',
        'brotlidec.dll'                => 'curl 扩展依赖',
        'brotlicommon.dll'             => 'curl 扩展依赖',
        'ext/php_mbstring.dll'         => 'mbstring：编译产物与业务代码必需',
        'ext/php_openssl.dll'          => 'openssl：TLS 与摘要',
        'ext/php_curl.dll'             => 'curl：HTTP 客户端',
        'cacert.pem'                   => 'TLS 信任根（缺了 HTTPS 只能靠系统证书库）',
    ];
}

/** 可选字体包：放在 exe 旁 fonts/ 时走确定性渲染；默认包不带也能用系统字体。 */
function aotPackageOptionalFontFiles(): array
{
    return [
        'fonts/NotoSansSC-Regular.ttf',
        'fonts/NotoSansSC-Bold.ttf',
        'fonts/FONT-NOTICE.txt',
        'fonts/OFL.txt',
    ];
}

/** 相对路径 ini 的判据：extension_dir 不能是绝对路径（盘符 / UNC）。 */
function aotPackageIniIsPortable(string $iniText): bool
{
    if (preg_match('/^\s*extension_dir\s*=\s*"([^"]+)"/mi', $iniText, $m) !== 1) {
        return false;
    }
    $dir = $m[1];
    if ($dir === '' || $dir[0] === '/' || $dir[0] === '\\' || preg_match('/^[A-Za-z]:/', $dir) === 1) {
        return false;
    }
    foreach (['mbstring', 'openssl', 'curl'] as $ext) {
        if (preg_match('/^\s*extension\s*=\s*' . preg_quote($ext, '/') . '\s*$/mi', $iniText) !== 1) {
            return false;
        }
    }
    return true;
}

/**
 * 校验一个已备好的包目录，返回可断言的结构化报告（与 CLI 输出完全同源）。
 *
 * @return array{
 *     target: string, requiredCount: int, requiredBytes: int, requiredMb: float,
 *     fontBytes: int, hasFontDir: bool, portableIni: bool, missing: list<string>
 * }
 */
function aotPackageReport(string $dir, string $target, bool $requireFonts): array
{
    $base = rtrim($dir, '/\\');
    $missing = [];
    $total = 0;
    $bytes = 0;
    foreach (aotPackageRequiredFiles($target) as $relative => $why) {
        $path = $base . '/' . $relative;
        if (!is_file($path)) {
            $missing[] = "{$relative} —— {$why}";
            continue;
        }
        $total++;
        $bytes += (int) filesize($path);
    }

    $iniPath = $base . '/php.ini';
    $iniText = is_file($iniPath) ? (string) file_get_contents($iniPath) : '';
    $portableIni = aotPackageIniIsPortable($iniText);
    if (is_file($iniPath) && !$portableIni) {
        $missing[] = 'php.ini —— extension_dir 必须是相对 ext/，且启用 mbstring/openssl/curl';
    }

    $hasFontDir = is_dir($base . '/fonts');
    $fontMissing = [];
    $fontBytes = 0;
    foreach (aotPackageOptionalFontFiles() as $relative) {
        $path = $base . '/' . $relative;
        if (!is_file($path)) {
            $fontMissing[] = $relative;
            continue;
        }
        $fontBytes += (int) filesize($path);
    }
    if ($hasFontDir && $fontMissing !== []) {
        $missing[] = 'fonts/ 不完整：缺 ' . implode('、', $fontMissing);
    }
    if ($requireFonts && $fontMissing !== []) {
        $missing[] = '--require-fonts 指定但字体包不完整：缺 ' . implode('、', $fontMissing);
    }

    return [
        'target' => $target,
        'requiredCount' => $total,
        'requiredBytes' => $bytes,
        'requiredMb' => round($bytes / 1048576, 3),
        'fontBytes' => $fontBytes,
        'hasFontDir' => $hasFontDir,
        'portableIni' => $portableIni,
        'missing' => $missing,
    ];
}

// ── CLI：校验一个已备好的包目录 ──────────────────────────────────────
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === __FILE__) {
    $args = array_slice($_SERVER['argv'], 1);
    $opts = [];
    $positional = [];
    foreach ($args as $a) {
        if (str_starts_with($a, '--')) {
            $eq = strpos($a, '=');
            $opts[$eq === false ? $a : substr($a, 0, $eq)] = $eq === false ? true : substr($a, $eq + 1);
        } else {
            $positional[] = $a;
        }
    }
    $dir = $positional[0] ?? '';
    $target = $positional[1] ?? 'hello';
    if ($dir === '' || !is_dir($dir)) {
        fwrite(STDERR, "用法： php tools/ci/aot-package-files.php <包目录> [目标名] [--require-fonts] [--json] [--max-mb=<float>] [--baseline=<json> | --write-baseline=<json>]\n");
        exit(2);
    }

    $json = isset($opts['--json']);
    $maxMb = isset($opts['--max-mb']) ? (float) $opts['--max-mb'] : null;
    $baselinePath = isset($opts['--baseline']) ? (string) $opts['--baseline'] : null;
    $writeBaseline = isset($opts['--write-baseline']) ? (string) $opts['--write-baseline'] : null;
    if ($baselinePath !== null && $writeBaseline !== null) {
        fwrite(STDERR, "--baseline 与 --write-baseline 互斥\n");
        exit(2);
    }
    if ($maxMb !== null && (!is_finite($maxMb) || $maxMb <= 0.0)) {
        fwrite(STDERR, "--max-mb 必须是正数\n");
        exit(2);
    }

    $report = aotPackageReport($dir, $target, isset($opts['--require-fonts']));
    $failures = [];
    foreach ($report['missing'] as $item) {
        $failures[] = '缺 ' . $item;
    }
    if ($maxMb !== null && $report['requiredMb'] > $maxMb) {
        $failures[] = sprintf(
            '包体 %.2f MB 超过 --max-mb=%.2f（运行时 + 目标 exe；有意增长须更新上限）',
            $report['requiredMb'],
            $maxMb,
        );
    }

    if ($writeBaseline !== null) {
        $baseline = [
            'target' => $report['target'],
            'requiredCount' => $report['requiredCount'],
            'requiredBytes' => $report['requiredBytes'],
            'requiredMb' => $report['requiredMb'],
        ];
        file_put_contents($writeBaseline, json_encode($baseline, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
        if (!$json) {
            fwrite(STDOUT, "基线已写入：{$writeBaseline}\n");
        }
    } elseif ($baselinePath !== null) {
        if (!is_file($baselinePath)) {
            fwrite(STDERR, "基线文件不存在：{$baselinePath}\n");
            exit(2);
        }
        try {
            $base = json_decode((string) file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            fwrite(STDERR, '基线不是合法 JSON：' . $e->getMessage() . "\n");
            exit(2);
        }
        foreach (['requiredCount', 'requiredBytes'] as $key) {
            $want = $base[$key] ?? null;
            $got = $report[$key];
            if ($want !== null && $got !== $want) {
                $failures[] = sprintf(
                    '%s 基线 %s，实得 %s —— 包组成或体积漂移（deps / 目标 exe 变化须重录基线）',
                    $key,
                    var_export($want, true),
                    var_export($got, true),
                );
            }
        }
    }

    $ok = $failures === [];
    if ($json) {
        echo json_encode([
            'ok' => $ok,
            'report' => $report,
            'failures' => $failures,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    } else {
        foreach ($failures as $item) {
            fwrite(STDERR, "  ✗ {$item}\n");
        }
        if (!$ok) {
            fwrite(STDERR, 'AOT 包未过预算门：' . count($failures) . " 项\n");
            exit(1);
        }
        printf(
            "AOT 包完整：%d 件必需文件 · %.1f MB（ini 相对路径可移植）\n",
            $report['requiredCount'],
            $report['requiredBytes'] / 1048576,
        );
        fwrite(STDOUT, $report['hasFontDir']
            ? "字体：含可选 fonts/（确定性渲染）\n"
            : "字体：未附带 fonts/，走系统字体\n");
    }
    exit($ok ? 0 : 1);
}
