<?php
declare(strict_types=1);

namespace Drift\Text;

/**
 * 字体文件定位：包内确定性字体优先，系统字体做覆盖回退。
 *
 * ```php
 * $files = FontLocator::fontFiles($exeDir);
 * ```
 *
 * ## 顺序（分发形态优先，命中即停）
 *
 * ① 包内字体：exe 旁 `fonts/`、`<cwd>/fonts`、`<cwd>/cpp/fonts`、仓库 `cpp/fonts`。
 *    Noto Sans SC 的常规 + 粗体两个单 face 文件，一个文件同时覆盖拉丁与 CJK。
 * ② 系统字体：Windows `C:\Windows\Fonts`、macOS `/System/Library/Fonts`、Linux `/usr/share/fonts` 等；
 *    分拉丁面与 CJK 回退面、各含常规与粗体；TTF/OTF/TTC 都收（`TtfFace` 按 faceIndex 读集合）。
 *    `faceFiles()` 另行枚举目录内全部字体面（含 TTC 每个 face），供按家族名匹配。
 * ③ 都没有 ⇒ 返回空表，调用方退回内置位图面并留诊断。
 *
 * ★ **找不到不报错**：返回 `null` / `[]`，调用方决定降级；降级要留痕
 *   （见 `TtfFace::fromFile()`）。
 * ★ 探针开关 `DRIFT_DISABLE_BUNDLED_FONTS=1` / `DRIFT_DISABLE_SYSTEM_FONTS=1`
 *   在这里读：字体发现归文本系统，桥不再有第二条链。
 *
 * @api
 */
final class FontLocator
{
    /** 包内字体：常规在前、粗体在后（字重匹配靠 `TtfFace::weight()`） */
    private const array BUNDLED_FILES = ['NotoSansSC-Regular.ttf', 'NotoSansSC-Bold.ttf'];

    /**
     * 包内候选目录（按优先级，末尾无斜杠）。
     *
     * @return list<string>
     */
    public static function candidates(): array
    {
        return self::bundledDirs(null);
    }

    /**
     * 在候选目录里找第一份存在的 `$fileName`。
     *
     * @param list<string>|null $dirs 显式目录（`null` ⇒ `candidates()`；测试用）
     */
    public static function find(string $fileName, ?array $dirs = null): ?string
    {
        $list = $dirs ?? self::candidates();

        foreach ($list as $dir) {
            $path = $dir . DIRECTORY_SEPARATOR . $fileName;

            if (\is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * 可注册为真实字体面的文件（按优先级）：包内字体 → 系统字体。
     *
     * @param string|null $exeDir exe 所在目录（组合根给；分发形态把 `fonts/` 放 exe 旁）
     * @return list<string>
     */
    public static function fontFiles(?string $exeDir = null): array
    {
        $bundled = self::bundledFonts($exeDir);

        return $bundled !== [] ? $bundled : self::systemFonts();
    }

    /**
     * 枚举全部字体面：包内目录在前，系统字体目录在后（路径排序、确定性）。
     *
     * @return list<array{0: string, 1: int}> `[路径, faceIndex]`
     */
    public static function faceFiles(?string $exeDir = null): array
    {
        $out = [];
        $seen = [];
        $paths = self::scanFontFiles(self::bundledDirs($exeDir));
        if (!self::disabled('DRIFT_DISABLE_SYSTEM_FONTS')) {
            $paths = [...$paths, ...self::scanFontFiles(self::systemDirs())];
        }
        foreach ($paths as $path) {
            $count = TtfFace::faceCount($path);
            for ($i = 0; $i < $count; $i++) {
                $key = $path . '#' . $i;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = [$path, $i];
            }
        }

        return $out;
    }

    /**
     * 目录（递归 ≤2 层）内 `.ttf` / `.otf` / `.ttc`，排序去重。
     *
     * @param list<string> $dirs
     * @return list<string>
     */
    private static function scanFontFiles(array $dirs): array
    {
        $out = [];
        foreach ($dirs as $dir) {
            self::scanDir($dir, 2, $out);
        }
        $out = \array_values(\array_unique($out));
        \sort($out);

        return $out;
    }

    /** @param list<string> $out */
    private static function scanDir(string $dir, int $depth, array &$out): void
    {
        if ($depth < 0 || !\is_dir($dir)) {
            return;
        }
        $entries = @\scandir($dir);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (\is_dir($path)) {
                self::scanDir($path, $depth - 1, $out);
                continue;
            }
            $ext = \strtolower(\pathinfo($entry, PATHINFO_EXTENSION));
            if ($ext === 'ttf' || $ext === 'otf' || $ext === 'ttc') {
                $out[] = $path;
            }
        }
    }

    /** @return list<string> */
    private static function bundledFonts(?string $exeDir): array
    {
        $dirs = self::bundledDirs($exeDir);
        if ($dirs === []) {
            return [];
        }

        $out = [];
        foreach (self::BUNDLED_FILES as $fileName) {
            $path = self::find($fileName, $dirs);
            if ($path !== null) {
                $out[] = $path;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function bundledDirs(?string $exeDir): array
    {
        if (self::disabled('DRIFT_DISABLE_BUNDLED_FONTS')) {
            return [];
        }

        $dirs = [];
        if ($exeDir !== null && $exeDir !== '') {
            $dirs[] = $exeDir . DIRECTORY_SEPARATOR . 'fonts';
        }

        $cwd = \getcwd();
        if ($cwd !== false && $cwd !== '') {
            $dirs[] = $cwd . DIRECTORY_SEPARATOR . 'fonts';
            $dirs[] = $cwd . DIRECTORY_SEPARATOR . 'cpp' . DIRECTORY_SEPARATOR . 'fonts';
        }

        // src/Text → 仓库根（`__DIR__` 两级的上一级）
        $dirs[] = \dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'cpp' . DIRECTORY_SEPARATOR . 'fonts';

        return $dirs;
    }

    /** @return list<string> */
    private static function systemFonts(): array
    {
        if (self::disabled('DRIFT_DISABLE_SYSTEM_FONTS')) {
            return [];
        }

        $dirs = self::systemDirs();
        $out = [];
        foreach (self::systemGroups() as $names) {
            $path = self::findAny($names, $dirs);
            if ($path !== null && !\in_array($path, $out, true)) {
                $out[] = $path;
            }
        }

        return $out;
    }

    /** @return list<string> 系统字体目录（按平台，按优先级） */
    private static function systemDirs(): array
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $root = \getenv('WINDIR');
            if ($root === false || $root === '') {
                $root = \getenv('SystemRoot');
            }
            if ($root === false || $root === '') {
                $root = 'C:\\Windows';
            }

            return [$root . '\\Fonts'];
        }

        if (\PHP_OS_FAMILY === 'Darwin') {
            return ['/System/Library/Fonts/Supplemental', '/System/Library/Fonts', '/Library/Fonts'];
        }

        $dirs = [
            '/usr/share/fonts/truetype/dejavu',
            '/usr/share/fonts/truetype/liberation',
            '/usr/share/fonts/truetype/noto',
            '/usr/share/fonts/truetype/droid',
            '/usr/share/fonts/opentype/noto',
            '/usr/share/fonts/opentype',
            '/usr/share/fonts/truetype',
            '/usr/share/fonts',
            '/usr/local/share/fonts',
        ];
        $home = \getenv('HOME');
        if ($home !== false && $home !== '') {
            $dirs[] = $home . '/.fonts';
            $dirs[] = $home . '/.local/share/fonts';
        }

        return $dirs;
    }

    /**
     * 系统字体候选文件名：拉丁常规、拉丁粗体、CJK 常规、CJK 粗体。
     *
     * @return list<list<string>>
     */
    private static function systemGroups(): array
    {
        return match (\PHP_OS_FAMILY) {
            'Windows' => [
                ['segoeui.ttf', 'arial.ttf', 'calibri.ttf', 'tahoma.ttf'],
                ['segoeuib.ttf', 'arialbd.ttf', 'calibrib.ttf', 'tahomabd.ttf'],
                ['Deng.ttf', 'simhei.ttf'],
                ['Dengb.ttf', 'simhei.ttf'],
            ],
            'Darwin' => [
                ['Arial.ttf', 'Helvetica.ttf'],
                ['Arial Bold.ttf'],
                ['Arial Unicode.ttf'],
                ['Arial Unicode.ttf'],
            ],
            default => [
                ['DejaVuSans.ttf', 'LiberationSans-Regular.ttf', 'NotoSans-Regular.ttf', 'Arial.ttf'],
                ['DejaVuSans-Bold.ttf', 'LiberationSans-Bold.ttf', 'NotoSans-Bold.ttf'],
                ['NotoSansCJKsc-Regular.otf', 'DroidSansFallbackFull.ttf'],
                ['NotoSansCJKsc-Bold.otf', 'DroidSansFallbackFull.ttf'],
            ],
        };
    }

    /**
     * @param list<string> $names 候选文件名（按优先级）
     * @param list<string> $dirs 候选目录（按优先级）
     */
    private static function findAny(array $names, array $dirs): ?string
    {
        foreach ($dirs as $dir) {
            foreach ($names as $name) {
                $path = $dir . DIRECTORY_SEPARATOR . $name;
                if (\is_file($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /** 探针开关只认 "1"（与桥的老口径一致，避免拼写差异悄悄关掉判据） */
    private static function disabled(string $name): bool
    {
        return \getenv($name) === '1';
    }
}
