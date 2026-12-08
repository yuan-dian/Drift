<?php
declare(strict_types=1);

namespace Drift\Dev\Deps;

/**
 * 依赖包的唯一平台表。
 *
 * deps-v1 只有 win-x64 一个资产；deps-v2 起每个平台一个资产，共享同一份
 * deps.lock.json 的版本锚点与 skiaRevision。加平台只在这里添一行 + 一条
 * build-only 通道（`<platform>-deps.yml`），pack/fetch/release 不改平台常量。
 *
 * ★ `sinceTag` 是「这个平台自哪个 deps tag 起随包发布」，不是"能不能构建"。
 *   两者必须分开：通道先就位、包还没发过的那段时间是真实存在的（macOS 就是），
 *   而"能不能构建"由通道文件本身回答。合并成一个布尔会逼出一个谎 —— 要么
 *   在包还不存在时宣称已发布（`version --check` 立刻红），要么在通道已就绪时
 *   仍拒绝打包。判据是"tag 的资产集"：{@see releasedAt()} 按 tag 号筛。
 */
final class Platforms
{
    public const WIN = 'win-x64';
    public const LINUX = 'linux-x64';
    public const MACOS = 'macos-arm64';

    /**
     * @return array<string, array{id:string,os:string,asset:string,skiaDir:string,libExt:string,minLibs:int,sinceTag:string}>
     */
    public static function all(): array
    {
        return [
            self::WIN => [
                'id' => self::WIN,
                'os' => 'Windows',
                'asset' => 'drift-deps-win-x64.zip',
                'skiaDir' => 'cpp/skia',
                'libExt' => 'lib',
                // = build/base.yml 实际链接的 skia .lib 数（assert-workflows 对账）。
                // deps-v1 的 20 是未裁剪时旧值；v2 裁掉 PDF/skshaper 后 harfbuzz /
                // jsonreader 不再独立产出，链接清单降到 10，这里同步。CI 真编 13 个。
                'minLibs' => 10,
                'sinceTag' => 'deps-v1',
            ],
            self::LINUX => [
                'id' => self::LINUX,
                'os' => 'Linux',
                'asset' => 'drift-deps-linux-x64.zip',
                'skiaDir' => 'cpp/skia-linux',
                'libExt' => 'a',
                'minLibs' => 10,
                'sinceTag' => 'deps-v2',
            ],
            // macOS 自 deps-v3 起随包发布：`macos-deps.yml` 已能原生产出 arm64 包，
            // 但 deps-v2 的 Release 里没有它的资产，锁里也不该有 —— 由 sinceTag 表达，
            // 不靠人手记"下次发版记得带上它"。
            self::MACOS => [
                'id' => self::MACOS,
                'os' => 'Darwin',
                'asset' => 'drift-deps-macos-arm64.zip',
                'skiaDir' => 'cpp/skia-macos',
                'libExt' => 'a',
                'minLibs' => 10,
                'sinceTag' => 'deps-v3',
            ],
        ];
    }

    /**
     * 某个 deps tag 的资产集：`sinceTag` 不晚于它的平台。
     *
     * 这是 pack / fetch / release / version 四处唯一的"该发哪些平台"判据。
     * 早于 sinceTag 的 tag 里没有那个资产，硬要它会得到 404 而不是报错。
     *
     * @return list<array{id:string,os:string,asset:string,skiaDir:string,libExt:string,minLibs:int,sinceTag:string}>
     */
    public static function releasedAt(string $depsTag): array
    {
        $tag = self::tagNumber($depsTag);
        if ($tag === null) {
            throw new \InvalidArgumentException('not a deps tag: ' . $depsTag);
        }

        return array_values(array_filter(
            self::all(),
            static fn (array $p): bool => (int) self::tagNumber($p['sinceTag']) <= $tag,
        ));
    }

    /** `deps-vN` → N；不是这个形状答 null（调用方自己决定报什么）。 */
    public static function tagNumber(string $depsTag): ?int
    {
        return preg_match('/^deps-v(\d+)$/', $depsTag, $m) === 1 ? (int) $m[1] : null;
    }

    public static function current(): string
    {
        return match (PHP_OS_FAMILY) {
            'Windows' => self::WIN,
            'Linux' => self::LINUX,
            'Darwin' => self::MACOS,
            default => throw new \RuntimeException('unsupported host OS: ' . PHP_OS_FAMILY),
        };
    }

    /**
     * @return array{id:string,os:string,asset:string,skiaDir:string,libExt:string,minLibs:int,sinceTag:string}
     */
    public static function get(string $id): array
    {
        $all = self::all();
        if (!isset($all[$id])) {
            throw new \InvalidArgumentException('unknown deps platform: ' . $id . '; known: ' . implode(', ', array_keys($all)));
        }
        return $all[$id];
    }

    /** deps-v1 是不可变单包；v2 起才允许多平台表。 */
    public static function multiPlatformTag(string $depsTag): bool
    {
        $tag = self::tagNumber($depsTag);

        return $tag !== null && $tag >= 2;
    }
}
