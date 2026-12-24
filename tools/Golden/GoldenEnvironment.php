<?php
declare(strict_types=1);

namespace Drift\Dev\Golden;

use Drift\Rendering\CanvasCapabilities;
use Drift\Rendering\RenderBackend;

/**
 * golden 的环境口径：**基线身份 = (场景, 后端, 环境指纹)**。
 *
 * ★ 为什么基线要带指纹：像素基线的准绳是生产渲染器（Skia CPU + 真字体 + HarfBuzz
 *   整形），而这三样都可能随依赖包 / 字体资产变化。只比字节不记环境，换 Skia 版本
 *   后满屏红会被当成"代码回归"，或者更糟：有人直接 `--update` 把漂移盖过去。
 *   指纹先对账：不一致 ⇒ 明确报 `env-mismatch`（先审环境变化再重录），不混进像素 diff。
 * ★ 软光栅（`soft`）保留为无桥开发替身：纯 PHP 位图字模 + 确定性整形，不依赖依赖包；
 *   它是过渡档，参考档是 `skia`（与真机同一条生产渲染 + 文本真值）。
 * ★ 路径规则只住这一处：基线 `expected.<backend>.rgba.gz`、元数据
 *   `meta.<backend>.json`、失败现场 `actual/<backend>/` / `diff/<backend>/` /
 *   `inspect/<backend>/` —— 两个后端同场景不会互相覆盖。
 *
 * @internal 量具专用，不进公共 API
 */
final class GoldenEnvironment
{
    /** 元数据格式版本（字段增删要 +1，否则旧文件会被静默误读） */
    public const int SCHEMA = 1;

    /** 随依赖包分发的确定性字体（golden 只用这两份，不扫系统字体） */
    public const array BUNDLED_FONTS = ['NotoSansSC-Regular.ttf', 'NotoSansSC-Bold.ttf'];

    /** 后端短名（路径与 CLI 用）：`skia` / `soft` */
    public static function short(RenderBackend $backend): string
    {
        return $backend === RenderBackend::Skia ? 'skia' : 'soft';
    }

    /** 后端 profile 名（能力表与指纹用） */
    public static function profile(RenderBackend $backend): string
    {
        return $backend === RenderBackend::Skia
            ? CanvasCapabilities::PROFILE_SKIA_CPU
            : CanvasCapabilities::PROFILE_SOFT_RASTER;
    }

    public static function baselinePath(string $goldenRoot, string $scene, RenderBackend $backend): string
    {
        return $goldenRoot . '/' . $scene . '/expected.' . self::short($backend) . '.rgba.gz';
    }

    public static function metaPath(string $goldenRoot, string $scene, RenderBackend $backend): string
    {
        return $goldenRoot . '/' . $scene . '/meta.' . self::short($backend) . '.json';
    }

    public static function actualDir(string $goldenRoot, string $scene, RenderBackend $backend): string
    {
        return $goldenRoot . '/' . $scene . '/actual/' . self::short($backend);
    }

    public static function diffDir(string $goldenRoot, string $scene, RenderBackend $backend): string
    {
        return $goldenRoot . '/' . $scene . '/diff/' . self::short($backend);
    }

    public static function inspectDir(string $goldenRoot, string $scene, RenderBackend $backend): string
    {
        return $goldenRoot . '/' . $scene . '/inspect/' . self::short($backend);
    }

    /**
     * 渲染环境指纹（确定性、可跨机复现）。
     *
     * ★ 软光栅：位图字模数据就是文本形状的全部输入 ⇒ 指纹取两份字模源文件的哈希。
     * ★ Skia：字体文件哈希 + `deps.lock.json` 的 Skia 修订 + 依赖包 tag；
     *   不含 PHP 版本 / 机器名（同一依赖包 + 同一字体，不同机器应逐字节同图）。
     *
     * @return array<string, mixed>
     * @throws \RuntimeException 缺内置字体 / 缺依赖锁（不静默降级成系统字体）
     */
    public static function fingerprint(RenderBackend $backend, string $root): array
    {
        if ($backend === RenderBackend::Soft) {
            $glyphs = \hash('sha256', self::read($root . '/src/Text/CjkGlyphData.php')
                . self::read($root . '/src/Text/LatinGlyphData.php'));

            return [
                'backend' => self::profile($backend),
                'text' => 'deterministic-bitmap',
                'fonts' => 'bitmap-builtin',
                'glyphs' => $glyphs,
                'dpr' => '1.0',
            ];
        }

        $fonts = [];
        foreach (self::BUNDLED_FONTS as $name) {
            $path = $root . '/cpp/fonts/' . $name;
            if (!\is_file($path)) {
                throw new \RuntimeException('缺少内置字体 ' . $path . '（先跑 php tools/fetch-deps.php）');
            }
            $fonts[$name] = (string) \hash_file('sha256', $path);
        }

        $lock = \json_decode(self::read($root . '/deps.lock.json'), true);
        $lock = \is_array($lock) ? $lock : [];
        $revision = (string) ($lock['skiaRevision'] ?? '');
        $tag = (string) ($lock['depsTag'] ?? '');
        $version = \trim(self::read($root . '/DEPS_VERSION'));
        if ($revision === '') {
            throw new \RuntimeException('deps.lock.json 缺 skiaRevision（无法钉住参考光栅器版本）');
        }

        return [
            'backend' => self::profile($backend),
            'text' => 'native-harfbuzz',
            'fonts' => $fonts,
            'skia' => $revision,
            'deps' => $version !== '' ? $version : $tag,
            'dpr' => '1.0',
        ];
    }

    /** 指纹短 id（写进基线元数据；16 hex 足够区分环境批次） */
    public static function fingerprintId(array $fingerprint): string
    {
        return \substr(\hash('sha256', (string) \json_encode($fingerprint, \JSON_UNESCAPED_SLASHES)), 0, 16);
    }

    /**
     * 指纹差异（给 `env-mismatch` 失败消息用）：只报变了的键。
     *
     * @param array<string, mixed> $expected 基线里的
     * @param array<string, mixed> $actual 当前环境的
     * @return list<string>
     */
    public static function describeMismatch(array $expected, array $actual): array
    {
        $out = [];
        $keys = \array_unique([...\array_keys($expected), ...\array_keys($actual)]);
        foreach ($keys as $key) {
            $a = $expected[$key] ?? null;
            $b = $actual[$key] ?? null;
            if ($a === $b) {
                continue;
            }
            $out[] = $key . '：基线=' . self::shorten($a) . ' 实际=' . self::shorten($b);
        }

        return $out;
    }

    private static function shorten(mixed $value): string
    {
        $text = \is_string($value) ? $value : (string) \json_encode($value, \JSON_UNESCAPED_SLASHES);
        if (\strlen($text) > 24) {
            $text = \substr($text, 0, 12) . '…' . \substr($text, -8);
        }

        return $text;
    }

    private static function read(string $path): string
    {
        $data = @\file_get_contents($path);

        return $data === false ? '' : $data;
    }
}
