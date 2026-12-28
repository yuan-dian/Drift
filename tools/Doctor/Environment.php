<?php
declare(strict_types=1);

namespace Drift\Dev\Doctor;

/**
 * 构建环境的**单一真相源**：定位（MSVC / SDK / PHPX / tpc / ini）+ 体检。
 *
 * ★ 为什么要有它：这些约束此前只活在 `drift-build.php` 的 `fail()` 分支和人的脑子里
 *   （PITFALLS「PHP / tpc 硬坑」整段都是"不报错、只是没效果"）。新机器接手时，
 *   只能靠"构建失败 → 猜 → 改"逐个试出来。收成可查询的探针后，`doctor` 与
 *   `drift-build` **消费同一份定位逻辑**，不再各写一套路径推导。
 *
 * ★ 两条路径分工：
 *   · `probe()`  **只读**，逐项出 `Check`，永不写盘 —— `doctor` 用。
 *   · `prepare()` 有副作用（写 `_build/ini/php.ini`），失败抛异常 —— `drift-build` 用。
 *   两者共用私有定位方法 ⇒ 判据只写一遍。
 */
final class Environment
{
    /** composer.json 的 `require.php`；tpc 生成物也按这个底线。 */
    public const MIN_PHP = '8.4';

    /** MSVC / SDK 兜底值（自动探测失败、且未设环境变量时使用） */
    public const DEFAULT_MSVC_VERSION = '14.51.36231';
    public const DEFAULT_VS_YEAR = '18';
    public const DEFAULT_SDK_VERSION = '10.0.26100.0';

    /** 字体数量下限；库数下界不写死，从 Deps\Platforms 平台表取（deps-v2 裁剪后 13 个） */
    public const MIN_FONTS = 2;

    /**
     * tpc 最低基线：字符串不可变 + `std::writeBuffer()` / `std::readBuffer()`（CI 与源码同批）。
     *
     * ★ `--version` 区分不了 commit 级能力 ⇒ 用 git 祖先判定；
     *   旧编译器到构建期才报 `Unknown std method: writeBuffer`。
     * ★ 拿不到 git 历史不报 OK（那会假绿），报 WARN 让风险可见。
     */
    public const TPC_MIN_COMMIT = 'b2c0f870';

    /**
     * Windows 每进程环境块上限 32767 字节；留约 2.7KB 余量，免得踩边界。
     *
     * ★ 超限后 CreateProcess 截断环境块，PHP 的 curl 扩展读到残缺值就报
     *   `Unable to start curl module`，子进程 0.2s 退出 —— 现场像"命令没跑"。
     */
    private const ENV_BLOCK_BUDGET = 30000;

    /** 宿主 IDE / 智能体注入的变量前缀：构建用不到，体积却可能十几 KB。 */
    private const ENV_HOST_PREFIXES = ['CODEBUDDY_', 'WORKBUDDY_'];

    /** 裁剪环境时绝不动的项：系统运行 + 构建必需。 */
    private const ENV_MUST_KEEP = [
        'PATH', 'PATHEXT', 'COMSPEC', 'SystemRoot', 'SystemDrive', 'SystemDirectory', 'WINDIR',
        'TEMP', 'TMP', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'HOMEDRIVE', 'HOMEPATH',
        'PROGRAMDATA', 'PUBLIC', 'NUMBER_OF_PROCESSORS', 'PROCESSOR_ARCHITECTURE', 'OS',
        'PHP_HOME', 'PHPX_HOME', 'PHPRC', 'INCLUDE', 'LIB',
    ];

    /**
     * 逐项体检（只读）。
     *
     * @return list<Check>
     */
    public static function probe(string $root): array
    {
        $checks = [];

        $phpOk = version_compare(PHP_VERSION, self::MIN_PHP, '>=');
        $checks[] = new Check(
            'php-version',
            'PHP 版本',
            $phpOk ? Check::OK : Check::FAIL,
            $phpOk ? PHP_VERSION : PHP_VERSION . '（需 >= ' . self::MIN_PHP . '）',
            true,
            $phpOk ? null : '换成 >= ' . self::MIN_PHP . ' 的发行版（composer.json 的 require.php）',
            ['gate', 'build'],
        );

        // ── PHPRC 派生源（坑 ②）──
        $checks[] = self::guard(
            'phprc',
            '发行版 php.ini',
            ['build'],
            function (): Check {
                $ini = self::distributionRoot() . '/php.ini';

                return is_file($ini)
                    ? new Check('phprc', '发行版 php.ini', Check::OK, $ini, true)
                    : new Check('phprc', '发行版 php.ini', Check::FAIL, "{$ini} 不存在（PHPRC 无从派生）", true,
                        '把 php.ini 放回 PHP 发行版根（tpc 不加载同目录 ini，必须靠 PHPRC）');
            },
        );

        // ── opcache：CLI 下真启用了才是坑（改了代码不生效 ⇒ 假绿）──
        $opcacheLoaded = extension_loaded('Zend OPcache');
        $enableCli = (string) ini_get('opcache.enable_cli');
        $enableCliOn = $enableCli !== '' && $enableCli !== '0';
        $checks[] = new Check(
            'opcache',
            'opcache（CLI）',
            $enableCliOn ? Check::WARN : Check::OK,
            $opcacheLoaded
                ? ('enable=' . var_export(ini_get('opcache.enable'), true)
                    . ' · enable_cli=' . ($enableCli === '' ? '(默认 0)' : var_export($enableCli, true))
                    . ($enableCliOn ? ' ⇒ CLI 已启用' : ' ⇒ CLI 未启用'))
                : '未加载 Zend OPcache',
            false,
            $enableCliOn
                ? 'CLI 开 opcache 会让"改了代码却没重编"静默假绿 ⇒ php.ini 设 opcache.enable_cli=0'
                : null,
            ['gate'],
        );

        // ── PHPX（坑 ③）──
        $checks[] = self::guard(
            'phpx',
            'PHPX_HOME',
            ['build'],
            function (): Check {
                $phpx = self::phpxHome(self::distributionRoot());
                if (!is_dir($phpx)) {
                    throw new EnvironmentException("PHPX_HOME 不存在：{$phpx}");
                }
                $missing = [];
                foreach (['include', 'lib', 'src'] as $sub) {
                    if (!is_dir("{$phpx}/{$sub}")) {
                        $missing[] = $sub;
                    }
                }

                return $missing === []
                    ? new Check('phpx', 'PHPX_HOME', Check::OK, $phpx, true)
                    : new Check('phpx', 'PHPX_HOME', Check::FAIL, $phpx . ' 缺 ' . implode('/', $missing), true,
                        '设 DRIFT_PHPX_HOME 指向完整的 phpx 根（需 include / lib / src）');
            },
        );

        // ── tpc 入口（源码树优先，见 drift-build --help）──
        $checks[] = self::guard(
            'tpc',
            'tpc 入口',
            ['build'],
            function () use ($root): Check {
                $entry = self::tpcEntry($root);

                return new Check('tpc', 'tpc 入口', Check::OK, $entry, true);
            },
        );

        // ── tpc 版本基线：入口在 ≠ 含编译期修复；旧编译器到构建期才报错 ──
        $checks[] = self::guard(
            'tpc-baseline',
            'tpc 版本基线',
            ['build'],
            function () use ($root): Check {
                return self::tpcBaselineCheck($root);
            },
        );

        // ── MSVC（坑 ④）──
        $checks[] = self::guard(
            'msvc',
            'MSVC cl.exe',
            ['build'],
            function (): Check {
                $msvc = self::msvcRoot();
                $cl = "{$msvc}/bin/Hostx64/x64/cl.exe";
                if (!is_file($cl)) {
                    throw new EnvironmentException("找不到 cl.exe：{$cl}（设 DRIFT_MSVC 覆盖）");
                }
                $version = self::msvcVersion();

                return new Check('msvc', 'MSVC cl.exe', Check::OK, "{$cl}（{$version}）", true);
            },
        );

        // ── Windows SDK（坑 ④：三件套缺一个都报得莫名其妙）──
        $checks[] = self::guard(
            'sdk',
            'Windows SDK',
            ['build'],
            function (): Check {
                $sdk = self::sdkRoot();
                $missing = [];
                foreach ([$sdk['include'] . '/um', $sdk['include'] . '/ucrt', $sdk['lib'] . '/um/x64'] as $p) {
                    if (!is_dir($p)) {
                        $missing[] = $p;
                    }
                }
                $version = $sdk['version'];
                if ($missing !== []) {
                    throw new EnvironmentException("Windows SDK {$version} 不完整：{$sdk['include']}（缺 "
                        . implode(' / ', $missing) . '）');
                }

                return new Check('sdk', 'Windows SDK', Check::OK, "{$version} @ {$sdk['kits']}", true);
            },
        );

        // ── Skia 预编译库与字体（`/cpp/` 不入库，缺了要到链接期才炸成 LNK2019）──
        $checks[] = self::skiaCheck($root);

        // ── golden 基线完整度：缺一张 = 少一张网，必须能看见 ──
        $checks[] = self::goldenCheck($root);

        // ── _build 可写（清单 / ini / manifest 都落这儿）──
        $checks[] = self::guard(
            'build-dir',
            '_build 可写',
            ['build', 'golden'],
            function () use ($root): Check {
                $dir = "{$root}/_build";
                if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
                    throw new EnvironmentException("建不了 {$dir}");
                }
                $probeFile = "{$dir}/.doctor-write-probe";
                if (@file_put_contents($probeFile, 'x') === false) {
                    throw new EnvironmentException("{$dir} 不可写");
                }
                @unlink($probeFile);

                return new Check('build-dir', '_build 可写', Check::OK, $dir, true);
            },
        );

        return $checks;
    }

    /**
     * 定位 + 副作用（写 `_build/ini/php.ini`）+ 拼 tpc 的 env。
     *
     * ★ `$withToolchain=false` 给 `drift-codegen`（`--dry` 只走翻译层，用假 cl.exe
     *   ⇒ 真 MSVC/SDK 不是它的前置）。若在这里也强制要真工具链，那条门会凭空多出
     *   一台机器的依赖 —— 判据必须跟着消费者走，不能一刀切。
     *
     * @throws EnvironmentException 任一必需项不满足
     */
    public static function prepare(string $root, bool $withToolchain = true): PreparedEnv
    {
        $distRoot = self::distributionRoot();

        // 坑 ②：tpc 不加载同目录 php.ini ⇒ 复制一份到 PHPRC 并修正 extension_dir
        $iniDir = self::writePrivateIni($root);
        if ($iniDir === null) {
            throw new EnvironmentException(
                "找不到发行版 php.ini：{$distRoot}/php.ini（PHPRC 无从派生）",
            );
        }

        // 坑 ③
        $phpxHome = self::phpxHome($distRoot);
        if (!is_dir($phpxHome)) {
            throw new EnvironmentException("PHPX_HOME 不存在：{$phpxHome}");
        }

        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        $env['PHP_HOME'] = $distRoot;
        $env['PHPX_HOME'] = $phpxHome;
        $env['PHPRC'] = self::win($iniDir);

        $msvcVersion = '';
        $sdkVersion = '';

        if ($withToolchain) {
            // 缺包在链接期只会报 LNK2019，看不出「去取依赖包」——在动手前就问清楚
            $skia = self::skiaCheck($root);
            if (!$skia->ok()) {
                throw new EnvironmentException(
                    "{$skia->detail}；先取依赖包：{$skia->fix}",
                );
            }

            // 坑 ④：cl.exe 要 INCLUDE / LIB / PATH 三件套（vcvars64.bat 干的就是这个），
            //       而 bash 里没法 `call` 它 ⇒ 直接按 MSVC/SDK 目录拼。
            $msvc = self::msvcRoot();
            if (!is_file("{$msvc}/bin/Hostx64/x64/cl.exe")) {
                throw new EnvironmentException(
                    "找不到 cl.exe：{$msvc}/bin/Hostx64/x64/cl.exe（设 DRIFT_MSVC 覆盖）",
                );
            }
            $sdk = self::sdkRoot();
            $sdkInclude = $sdk['include'];
            $sdkLib = $sdk['lib'];
            $sdkVersion = $sdk['version'];
            if (!is_dir("{$sdkInclude}/um") || !is_dir("{$sdkLib}/um/x64")) {
                throw new EnvironmentException(
                    "Windows SDK {$sdkVersion} 不完整：{$sdkInclude}（设 DRIFT_KITS / DRIFT_SDK_VERSION 覆盖）",
                );
            }

            $env['INCLUDE'] = implode(';', [
                self::win("{$msvc}/include"),
                self::win("{$sdkInclude}/ucrt"),
                self::win("{$sdkInclude}/shared"),
                self::win("{$sdkInclude}/um"),
            ]);
            $env['LIB'] = implode(';', [
                self::win("{$msvc}/lib/x64"),
                self::win("{$sdkLib}/ucrt/x64"),
                self::win("{$sdkLib}/um/x64"),
            ]);
            // PATH 里必须同时有 cl.exe（MSVC bin）与 rc.exe（SDK bin）—— 后者缺了 tpc 报
            // "找不到 rc.exe"，看不出是 PATH 的问题（PITFALLS 坑 ④）。
            $env['PATH'] = implode(';', [
                self::win("{$msvc}/bin/Hostx64/x64"),
                self::win("{$sdk['kits']}/bin/{$sdkVersion}/x64"),
                (string) ($env['PATH'] ?? ''),
            ]);
            $msvcVersion = self::msvcVersion();
        }

        // ★ 必须在 INCLUDE / LIB / PATH 都拼好之后裁：那三项是构建必需，
        //   先裁会把它们按体积剔掉。
        [$env, $envPruned] = self::pruneEnv($env);

        return new PreparedEnv(
            $env,
            $distRoot,
            $phpxHome,
            $iniDir,
            self::tpcEntry($root),
            $msvcVersion,
            $sdkVersion,
            $envPruned,
        );
    }

    /**
     * 裁剪传给子进程的环境，保证环境块不超 Windows 上限。
     *
     * ★ 为什么必须裁：宿主（IDE / 智能体）注入的 `CODEBUDDY_MCP_CONFIG` 一条就
     *   15KB，287 个变量加起来 34KB > 32767 ⇒ CreateProcess 截断 ⇒ PHP 的 curl
     *   扩展初始化失败，tpc 0.2s 退出。现象是"构建命令什么都没干就失败"，而
     *   同样的命令在干净 shell 里正常 —— 差别只在环境块大小。
     *
     * @param array<string, string> $env
     * @return array{0: array<string, string>, 1: array<string, int>} [裁剪后 env, 剔除项 => 字节]
     */
    private static function pruneEnv(array $env): array
    {
        $removed = [];

        // ① 宿主前缀：构建用不到，先整片去掉（不依赖体积，可预期）
        //   ★ 比较一律大写：Windows 环境变量不区分大小写，Git Bash 传下来的是
        //     `SYSTEMROOT`，而白名单里写的是 `SystemRoot` —— 严格比较会把系统
        //     变量当成"可剔项"。
        foreach (array_keys($env) as $name) {
            $upper = strtoupper($name);
            foreach (self::ENV_HOST_PREFIXES as $prefix) {
                if (str_starts_with($upper, $prefix)) {
                    $removed[$name] = strlen((string) $env[$name]);
                    unset($env[$name]);
                    break;
                }
            }
        }

        // ② 兜底：仍超预算就按体积从大到小剔，绝不碰 ENV_MUST_KEEP
        $protected = array_flip(array_map('strtoupper', self::ENV_MUST_KEEP));
        $byLength = [];
        foreach ($env as $name => $value) {
            if (!isset($protected[strtoupper($name)])) {
                $byLength[$name] = strlen((string) $value);
            }
        }
        arsort($byLength);
        foreach ($byLength as $name => $length) {
            if (self::envBlockSize($env) <= self::ENV_BLOCK_BUDGET) {
                break;
            }
            $removed[$name] = $length;
            unset($env[$name]);
        }

        return [$env, $removed];
    }

    /** Windows 环境块字节数：`name=value\0` 逐项 + 结尾 `\0` */
    private static function envBlockSize(array $env): int
    {
        $size = 1;
        foreach ($env as $name => $value) {
            $size += strlen($name) + 1 + strlen((string) $value) + 1;
        }

        return $size;
    }

    // ─────────────────────────── 定位（probe / prepare 共用，只写一遍） ───────────────────────────

    /** 反斜杠化的 Windows 路径（PHP 是原生 Windows 程序，不认 `/d/...`） */
    private static function win(string $path): string
    {
        return str_replace('/', '\\', $path);
    }

    private static function envOr(string $name, string $fallback): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    /** PHP 发行版根（= 当前 php.exe 所在目录）；ini 与 ext/ 都从它派生 */
    public static function distributionRoot(): string
    {
        $phpBinary = PHP_BINARY;
        if ($phpBinary === '') {
            throw new EnvironmentException('PHP_BINARY 为空 —— 无法定位 PHP 发行版根');
        }

        return self::win(dirname(self::win($phpBinary)));
    }

    /** PHPX 根（`DRIFT_PHPX_HOME` 优先，否则发行版根下的 `phpx/`） */
    public static function resolvePhpxHome(): string
    {
        return self::phpxHome(self::distributionRoot());
    }

    private static function phpxHome(string $distRoot): string
    {
        return self::envOr('DRIFT_PHPX_HOME', $distRoot . '/phpx');
    }

    /** 自动探测结果缓存（仅真实探测；注入 runner 不写缓存） */
    private static ?array $detectedToolchain = null;

    /**
     * 自动探测本机 MSVC / Windows SDK（仅 Windows；失败项返回 null）。
     *
     * 优先级：DRIFT_* 环境变量 > vswhere / Windows Kits 探测 > 兜底常量。
     *
     * @return array{msvc: ?string, msvcVersion: ?string, kits: ?string, sdkVersion: ?string}
     */
    public static function detectToolchain(?callable $runner = null, ?string $programFilesX86 = null): array
    {
        $empty = ['msvc' => null, 'msvcVersion' => null, 'kits' => null, 'sdkVersion' => null];
        if (PHP_OS_FAMILY !== 'Windows') {
            return $empty;
        }
        $pf86 = str_replace('\\', '/', $programFilesX86 ?? (string) getenv('ProgramFiles(x86)'));
        if ($pf86 === '') {
            return $empty;
        }
        $kits = null;
        $sdkVersion = null;
        foreach ([$pf86, str_replace('\\', '/', (string) getenv('ProgramFiles'))] as $programFiles) {
            if ($programFiles === '') {
                continue;
            }
            $candidate = $programFiles . '/Windows Kits/10';
            $version = self::highestVersion(
                glob("{$candidate}/Include/*", GLOB_ONLYDIR) ?: [],
                static fn (string $dir): bool => is_dir("{$dir}/um")
                    && is_dir("{$dir}/ucrt")
                    && is_dir("{$candidate}/Lib/" . basename($dir) . '/um/x64'),
            );
            if ($version !== null) {
                $kits = $candidate;
                $sdkVersion = $version;
                break;
            }
        }

        $vswhere = $pf86 . '/Microsoft Visual Studio/Installer/vswhere.exe';
        $vs = $runner !== null ? $runner($vswhere) : self::vswhereInstallPath($vswhere);
        $msvc = null;
        $msvcVersion = null;
        if (is_string($vs) && $vs !== '') {
            $vs = str_replace('\\', '/', $vs);
            $msvcVersion = self::highestVersion(
                glob("{$vs}/VC/Tools/MSVC/*", GLOB_ONLYDIR) ?: [],
                static fn (string $dir): bool => is_file("{$dir}/bin/Hostx64/x64/cl.exe"),
            );
            if ($msvcVersion !== null) {
                $msvc = "{$vs}/VC/Tools/MSVC/{$msvcVersion}";
            }
        }

        return [
            'msvc' => $msvc,
            'msvcVersion' => $msvcVersion,
            'kits' => $kits,
            'sdkVersion' => $sdkVersion,
        ];
    }

    /** @param list<string> $dirs */
    private static function highestVersion(array $dirs, callable $valid): ?string
    {
        $versions = [];
        foreach ($dirs as $dir) {
            $dir = str_replace('\\', '/', $dir);
            if ($valid($dir)) {
                $versions[] = basename($dir);
            }
        }
        usort($versions, 'version_compare');

        return $versions === [] ? null : $versions[count($versions) - 1];
    }

    private static function vswhereInstallPath(string $vswhere): ?string
    {
        if (!is_file($vswhere)) {
            return null;
        }
        $process = @proc_open(
            [$vswhere, '-latest', '-products', '*', '-requires',
                'Microsoft.VisualStudio.Component.VC.Tools.x86.x64', '-property', 'installationPath'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return null;
        }
        $out = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $line = trim(explode("\n", str_replace("\r\n", "\n", $out))[0]);

        return $line === '' ? null : $line;
    }

    private static function detected(): array
    {
        return self::$detectedToolchain ??= self::detectToolchain();
    }

    public static function msvcVersion(): string
    {
        return self::envOr('DRIFT_MSVC_VERSION', self::detected()['msvcVersion'] ?? self::DEFAULT_MSVC_VERSION);
    }

    /**
     * MSVC 的安装根（`.../VC/Tools/MSVC/<版本>`）。
     *
     * ★ 公开的理由：调用 `cl.exe` 的**第三方**（如 `tools/build-grab.php`）
     *   必须拿到绝对路径才能启动它 —— Windows 上 `proc_open` 按**父进程**的 PATH
     *   找可执行文件，`prepare()` 塞进子进程 env 的 PATH 对它不起作用，
     *   于是 `cl.exe` 会报"系统找不到指定的文件"。让它们从 `INCLUDE` 里反推路径，
     *   等于把"MSVC 装在哪"这件事复制出去第二份 —— 这里只留一份。
     */
    public static function msvcRoot(): string
    {
        $msvc = self::envOr('DRIFT_MSVC', '');
        if ($msvc !== '') {
            return $msvc;
        }

        return self::detected()['msvc'] ?? 'D:/Microsoft Visual Studio/' . self::DEFAULT_VS_YEAR
            . '/Community/VC/Tools/MSVC/' . self::msvcVersion();
    }

    /**
     * @return array{kits: string, version: string, include: string, lib: string}
     */
    public static function sdkRoot(): array
    {
        $detected = self::detected();
        $kits = self::envOr('DRIFT_KITS', $detected['kits'] ?? 'D:/Windows Kits/10');
        $version = self::envOr('DRIFT_SDK_VERSION', $detected['sdkVersion'] ?? self::DEFAULT_SDK_VERSION);

        return [
            'kits' => $kits,
            'version' => $version,
            'include' => "{$kits}/Include/{$version}",
            'lib' => "{$kits}/Lib/{$version}",
        ];
    }

    /** tpc 入口：**源码树优先**（发行版 `tpc.exe` 缺编译期修复，只作兜底） */
    public static function tpcEntry(string $root): string
    {
        $entry = self::envOr('DRIFT_TPC_ENTRY', '');
        if ($entry === '') {
            // 唯一默认：与本仓**同级**的 `typephp/`（`D:/TypePHP/Drift2` ⇒ `D:/TypePHP/typephp`）。
            // ★ 不再额外写死一个绝对路径兜底：它在本机与上一行同值（纯冗余），
            //   换机器则是一条永远不成立的猜测 —— 失败了还得靠报错文案去查（2026-11-11）。
            $sibling = dirname($root) . '/typephp/bin/tpc.php';
            if (is_file($sibling)) {
                $entry = $sibling;
            }
        }
        if ($entry === '' || !is_file($entry)) {
            throw new EnvironmentException(
                '找不到 tpc 入口 —— 设 DRIFT_TPC_ENTRY=D:/…/typephp/bin/tpc.php',
            );
        }

        return $entry;
    }

    /**
     * tpc 源码树是否包含最低基线（见 TPC_MIN_COMMIT）。
     *
     * ★ `--version` 区分不了 commit 级编译期能力，
     *   所以走 `git merge-base --is-ancestor`：0=含基线，1=不含，其他=无法判定。
     * ★ 拿不到 git / 非 git 树 / 基线不在该仓库 ⇒ WARN（可见但不误伤构建）。
     *   ★ 绝不因"没测到"报 OK —— 那是本仓最典型的静默假绿。
     * ★ git 调用隔离在 gitAncestor()，测试可注入，判据与实现不同源。
     * ★ 源码树根也可注入：三态用例不必在机器上安装 tpc 源码树。
     */
    public static function tpcBaselineCheck(string $root, ?callable $ancestor = null, ?string $tree = null): Check
    {
        $tree ??= dirname(dirname(self::tpcEntry($root))); // <tree>/bin/tpc.php ⇒ 源码树根

        if (!is_dir($tree . '/.git')) {
            return new Check('tpc-baseline', 'tpc 版本基线', Check::WARN,
                "{$tree} 不是 git 源码树，无法核对基线 " . self::TPC_MIN_COMMIT, false,
                '用 git clone 的 tpc 源码树（doctor 只验入口，不验版本）', ['build']);
        }

        $probe = $ancestor ?? static fn (string $t, string $c): int => self::gitAncestor($t, $c);
        $rc = $probe($tree, self::TPC_MIN_COMMIT);

        if ($rc === 0) {
            return new Check('tpc-baseline', 'tpc 版本基线', Check::OK,
                'HEAD 含基线 ' . self::TPC_MIN_COMMIT, true, null, ['build']);
        }
        if ($rc === 1) {
            return new Check('tpc-baseline', 'tpc 版本基线', Check::FAIL,
                'HEAD 不含基线 ' . self::TPC_MIN_COMMIT . '（旧编译器到构建期才报错）', true,
                '更新 typephp 源码树到含 ' . self::TPC_MIN_COMMIT . ' 的 commit', ['build']);
        }

        return new Check('tpc-baseline', 'tpc 版本基线', Check::WARN,
            "无法判定基线（git 返回 {$rc}；可能该仓库无此 commit）", false,
            '确认源码树完整且含 ' . self::TPC_MIN_COMMIT, ['build']);
    }

    /** `git merge-base --is-ancestor <commit> HEAD`：0=是，1=否，128+=错误 */
    public static function gitAncestor(string $tree, string $commit): int
    {
        // ★ tpcEntry() 返回反斜杠路径（PHP_BINARY 派生），Windows 下 escapeshellarg
        //   会把 `\` 双写 ⇒ git -C 找不到路径、rc=1 被误判成"不含基线"（假红）。
        //   先统一成正斜杠（git 认），再转义。
        $tree = str_replace('\\', '/', $tree);
        if (!is_dir($tree)) {
            return 128;
        }
        // ★ PHP exec() 在 Windows 走 cmd.exe，stderr 重定向必须是 `2>NUL`：
        //   bash 风格的 `2>/dev/null` 会让 cmd.exe 解析失败、rc=1 被误判成"不含基线"。
        $cmd = 'git -C ' . escapeshellarg($tree) . ' merge-base --is-ancestor '
            . escapeshellarg($commit) . ' HEAD 2>NUL';
        $rc = 0;
        exec($cmd, $_, $rc);

        return $rc;
    }

    /**
     * 私有 php.ini（`_build/ini/php.ini`）—— tpc 不加载同目录 ini，必须靠 `PHPRC` 指过去。
     *
     * ★ 所有消费者共用**同一份**（`drift-build` / `drift-codegen`）：此前各写一份
     *   （`_build/ini` 与 `_codegen/ini`），内容相同却两处派生 ⇒ 一处改了另一处不知道。
     * ★ 源 ini 缺失返回 `null`（不设 PHPRC，让 tpc 用自己的默认）—— `drift-codegen`
     *   只需要"尽量修好"，不像 `drift-build` 那样必须成功。
     */
    public static function writePrivateIni(string $root): ?string
    {
        $distRoot = self::distributionRoot();
        $source = $distRoot . '/php.ini';
        if (!is_file($source)) {
            return null;
        }

        $iniDir = $root . '/_build/ini';
        if (!is_dir($iniDir) && !mkdir($iniDir, 0777, true) && !is_dir($iniDir)) {
            throw new EnvironmentException("建不了 {$iniDir}");
        }

        $text = (string) file_get_contents($source);
        // 三处 `extension_dir` 都可能是相对路径（含 `;extension_dir = "ext"` 注释形态）⇒ 全改成绝对
        $patched = preg_replace(
            '/^\s*;?\s*extension_dir\s*=\s*.*$/mi',
            'extension_dir = "' . $distRoot . '/ext/"',
            $text,
        );
        if ($patched === null || $patched === $text) {
            throw new EnvironmentException(
                "patch extension_dir 失败（{$source}）—— 宁可门没跑，也别悄悄用错的 ini",
            );
        }
        file_put_contents($iniDir . '/php.ini', $patched);

        return $iniDir;
    }

    // ────────────────────────────────────────── 辅助 ──────────────────────────────────────────

    /**
     * 定位失败 → FAIL 检查项（而不是让整轮体检中断）。
     *
     * @param string[] $affects
     * @param callable(): Check $fn
     */
    private static function guard(string $id, string $label, array $affects, callable $fn): Check
    {
        try {
            return $fn();
        } catch (EnvironmentException $e) {
            return new Check($id, $label, Check::FAIL, $e->getMessage(), true, null, $affects);
        }
    }

    /**
     * Skia 预编译库与字体是否就位。
     *
     * ★ `/cpp/` 整个目录在 `.gitignore` 里，clone 后本就没有。不体检的话，缺包要一直
     *   等到链接期才炸成 `LNK2019`，而那条报错完全看不出「去取依赖包」——README 里
     *   把它叫「最大的隐藏门槛」就是指这个。这里把它提前成一条可执行的指引。
     */
    private static function skiaCheck(string $root): Check
    {
        // ★ 目录名与后缀都跟平台表走。写死 `cpp/skia` + `.lib` 在 Linux / macOS 上恒判
        //   残缺（那份产物是 `.a`，还落在 cpp/skia-linux / cpp/skia-macos）—— 判据错红
        //   之后，"去取依赖包"这条指引会把人指到错的地方。
        //   Platforms 由 doctor.php → version.php 已 require_once，不要重复 require。
        $platform = \Drift\Dev\Deps\Platforms::get(\Drift\Dev\Deps\Platforms::current());
        $ext = $platform['libExt'];
        $libs = glob("{$root}/{$platform['skiaDir']}/out/Release-x64/*.{$ext}") ?: [];
        $fonts = glob("{$root}/cpp/fonts/*.ttf") ?: [];
        // ★ 下界也跟平台表走（= base.yml 实际链接的 skia 库数）。写死 20 是 deps-v1
        //   未裁剪时代的值，v2 裁完只有 13 个 ⇒ doctor 误判残缺、卡死 AOT 真机门。
        $minLibs = $platform['minLibs'];
        $libOk = count($libs) >= $minLibs;
        $fontOk = count($fonts) >= self::MIN_FONTS;

        if ($libOk && $fontOk) {
            return new Check(
                'skia',
                'Skia 依赖包',
                Check::OK,
                count($libs) . " 个 .{$ext} · " . count($fonts) . ' 个字体',
                true,
            );
        }

        $missing = [];
        if (!$libOk) {
            $missing[] = ".{$ext} " . count($libs) . '/' . $minLibs;
        }
        if (!$fontOk) {
            $missing[] = '字体 ' . count($fonts) . '/' . self::MIN_FONTS;
        }

        return new Check(
            'skia',
            'Skia 依赖包',
            Check::FAIL,
            implode(' · ', $missing) . '（/cpp/ 不入库，clone 后本就没有）',
            true,
            'php tools/fetch-deps.php（资产未发布时用 --url，私有 fork 先设 GITHUB_TOKEN）',
            ['build'],
        );
    }

    /**
     * golden 基线完整度。
     *
     * ★ 只查"目录在、基线在"这一层：真正的场景清单要跑 `golden-raster.php` 才知道
     *   （页面是自动发现的）。这里抓的是"基线被删了一半却还在跑 --check"这类
     *   结构性问题 —— 那种情况下 `--check` 会因 `no-baseline` 而失败，但没人知道
     *   是"网少了一张"还是"代码真错了"。
     */
    private static function goldenCheck(string $root): Check
    {
        $dir = "{$root}/golden";
        if (!is_dir($dir)) {
            return new Check('golden', 'golden 基线', Check::WARN, "{$dir} 不存在", false,
                '跑 php tools/golden-raster.php --update 生成基线', ['golden']);
        }

        $scenes = [];
        foreach (glob("{$dir}/*", GLOB_ONLYDIR) ?: [] as $entry) {
            if (basename($entry) === 'page') {
                // page/ 是容器：真正的场景在下一层
                foreach (glob("{$entry}/*", GLOB_ONLYDIR) ?: [] as $pageDir) {
                    $scenes[] = $pageDir;
                }
                continue;
            }
            $scenes[] = $entry;
        }
        if ($scenes === []) {
            return new Check('golden', 'golden 基线', Check::WARN, "{$dir} 下无场景目录", false,
                '跑 php tools/golden-raster.php --update 生成基线', ['golden']);
        }

        // 基线按后端分开存（`expected.<backend>.rgba.gz` + `meta.<backend>.json`）：
        // 缺基线 / 缺环境指纹都算结构不完整，不在这里判像素。
        $missing = [];
        $noMeta = [];
        $backends = [];
        foreach ($scenes as $scene) {
            $files = glob($scene . '/expected.*.rgba.gz') ?: [];
            if ($files === []) {
                $missing[] = basename($scene);
                continue;
            }
            foreach ($files as $file) {
                $short = substr(basename($file), strlen('expected.'), -strlen('.rgba.gz'));
                $backends[$short] = true;
                if (!is_file($scene . '/meta.' . $short . '.json')) {
                    $noMeta[] = basename($scene) . '.' . $short;
                }
            }
        }

        if ($missing !== []) {
            return new Check('golden', 'golden 基线', Check::WARN,
                count($scenes) . ' 个场景中 ' . count($missing) . ' 个缺基线（'
                . implode('/', array_slice($missing, 0, 5)) . (count($missing) > 5 ? '…' : '') . '）',
                false, 'php tools/golden-raster.php --update --backend=skia|soft 补齐（★ 更新前先看 diff 图）', ['golden']);
        }
        if ($noMeta !== []) {
            return new Check('golden', 'golden 基线', Check::WARN,
                count($noMeta) . ' 份基线缺环境指纹 meta（'
                . implode('/', array_slice($noMeta, 0, 5)) . (count($noMeta) > 5 ? '…' : '') . '）',
                false, 'php tools/golden-raster.php --update --backend=<backend> 重录', ['golden']);
        }

        $kinds = implode('/', array_keys($backends));
        return new Check('golden', 'golden 基线', Check::OK, count($scenes) . " 个场景基线齐全（{$kinds}）", false, null, ['golden']);
    }
}
