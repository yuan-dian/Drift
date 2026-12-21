<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 设备级光栅资源表：层瓦片 / 字形掩码 / 图像 / 路径几何共享一份字节预算与 LRU。
 *
 * 归 `CanvasSurface`（CPU 档设备）持有，窗口关闭随表面释放，不归进程。
 * 层瓦片只在第二次见到同一内容时才光栅入表，避免给一次性内容白做离屏光栅；
 * 字形、图像、路径在首次绘制时已经付出代价，直接存入，命中即复用。
 *
 * @internal
 */
final class RasterCache
{
    public const int DEFAULT_BUDGET_BYTES = 32 * 1024 * 1024;

    public const int DEFAULT_MAX_ENTRIES = 64;

    private const int PROBE_MAX = 256;

    private const int KIND_TILE = 0;
    private const int KIND_GLYPH = 1;
    private const int KIND_IMAGE = 2;
    private const int KIND_PATH = 3;

    private const array KIND_DEFAULT_ENTRIES = [
        self::KIND_TILE => 64,
        self::KIND_GLYPH => 4096,
        self::KIND_IMAGE => 64,
        self::KIND_PATH => 512,
    ];

    /** @var array<string, array{kind:int, res:DeviceResource}> 命中即移到队尾 ⇒ 队头最久未用 */
    private array $entries = [];

    /** @var array<int, array<string, bool>> kind → 首次见到的内容键 */
    private array $probes = [];

    /** @var array<int, int> */
    private array $bytesByKind = [];

    /** @var array<int, int> */
    private array $countByKind = [];

    /** @var array<int, int> */
    private array $hitsByKind = [];

    /** @var array<int, int> */
    private array $missesByKind = [];

    /** @var array<int, int> */
    private array $evictionsByKind = [];

    /** @var array<int, int> kind → 条目上限（0 = 不限制） */
    private array $limits;

    private int $bytes = 0;

    public function __construct(
        private readonly int $budgetBytes = self::DEFAULT_BUDGET_BYTES,
        ?int $maxEntries = null,
    ) {
        if ($maxEntries !== null) {
            $this->limits = [];
            foreach (self::KIND_DEFAULT_ENTRIES as $kind => $_) {
                $this->limits[$kind] = $maxEntries;
            }

            return;
        }
        $this->limits = self::KIND_DEFAULT_ENTRIES;
    }

    /** 查层瓦片：命中移到队尾并返回位图；未命中返回 null */
    public function find(string $key): ?RasterTile
    {
        $res = $this->get(self::kindTile(), $key);

        return $res instanceof RasterTile ? $res : null;
    }

    /** 层内容首次只登记，第二次才允许光栅 */
    public function admit(string $key): bool
    {
        return $this->admitKind(self::kindTile(), $key);
    }

    public function store(string $key, RasterTile $tile): bool
    {
        return $this->put(self::kindTile(), $key, $tile);
    }

    public function findGlyph(string $key): ?GlyphMask
    {
        $res = $this->get(self::kindGlyph(), $key);

        return $res instanceof GlyphMask ? $res : null;
    }

    public function storeGlyph(string $key, GlyphMask $mask): bool
    {
        return $this->put(self::kindGlyph(), $key, $mask);
    }

    public function findImageTile(string $key): ?ImageTile
    {
        $res = $this->get(self::kindImage(), $key);

        return $res instanceof ImageTile ? $res : null;
    }

    public function storeImageTile(string $key, ImageTile $tile): bool
    {
        return $this->put(self::kindImage(), $key, $tile);
    }

    public function findImageResource(string $key): ?ImageResource
    {
        $res = $this->get(self::kindImage(), $key);

        return $res instanceof ImageResource ? $res : null;
    }

    public function storeImageResource(string $key, ImageResource $image): bool
    {
        return $this->put(self::kindImage(), $key, $image);
    }

    public function findPathGeometry(string $key): ?PathGeometry
    {
        $res = $this->get(self::kindPath(), $key);

        return $res instanceof PathGeometry ? $res : null;
    }

    public function storePathGeometry(string $key, PathGeometry $geometry): bool
    {
        return $this->put(self::kindPath(), $key, $geometry);
    }

    public function findPathResource(string $key): ?PathResource
    {
        $res = $this->get(self::kindPath(), $key);

        return $res instanceof PathResource ? $res : null;
    }

    public function storePathResource(string $key, PathResource $path): bool
    {
        return $this->put(self::kindPath(), $key, $path);
    }

    private static function kindTile(): int
    {
        return self::KIND_TILE;
    }

    private static function kindGlyph(): int
    {
        return self::KIND_GLYPH;
    }

    private static function kindImage(): int
    {
        return self::KIND_IMAGE;
    }

    private static function kindPath(): int
    {
        return self::KIND_PATH;
    }

    private function admitKind(int $kind, string $key): bool
    {
        $probes = $this->probes[$kind] ?? [];
        if (isset($probes[$key])) {
            return true;
        }
        if (\count($probes) >= self::PROBE_MAX) {
            $probes = [];
        }
        $probes[$key] = true;
        $this->probes[$kind] = $probes;

        return false;
    }

    private function get(int $kind, string $key): ?DeviceResource
    {
        $id = $kind . "\0" . $key;
        if (!isset($this->entries[$id])) {
            $this->missesByKind[$kind] = ($this->missesByKind[$kind] ?? 0) + 1;

            return null;
        }
        $entry = $this->entries[$id];
        unset($this->entries[$id]);
        $this->entries[$id] = $entry;
        $this->hitsByKind[$kind] = ($this->hitsByKind[$kind] ?? 0) + 1;

        return $entry['res'];
    }

    private function put(int $kind, string $key, DeviceResource $res): bool
    {
        $bytes = $res->bytes();
        if ($this->budgetBytes > 0 && $bytes > $this->budgetBytes) {
            return false;
        }
        $id = $kind . "\0" . $key;
        if (isset($this->entries[$id])) {
            $old = $this->entries[$id]['res'];
            unset($this->entries[$id]);
            $oldBytes = $old->bytes();
            $this->bytes -= $oldBytes;
            $this->bytesByKind[$kind] = ($this->bytesByKind[$kind] ?? 0) - $oldBytes;
            $this->countByKind[$kind] = ($this->countByKind[$kind] ?? 0) - 1;
            $old->release();
        }
        $this->entries[$id] = ['kind' => $kind, 'res' => $res];
        $this->bytes += $bytes;
        $this->bytesByKind[$kind] = ($this->bytesByKind[$kind] ?? 0) + $bytes;
        $this->countByKind[$kind] = ($this->countByKind[$kind] ?? 0) + 1;
        $this->evict($kind);

        return isset($this->entries[$id]);
    }

    private function evict(int $kind): void
    {
        while ($this->budgetBytes > 0 && $this->bytes > $this->budgetBytes) {
            if (!$this->evictOldest(-1)) {
                break;
            }
        }
        $limit = $this->limits[$kind] ?? 0;
        while ($limit > 0 && ($this->countByKind[$kind] ?? 0) > $limit) {
            if (!$this->evictOldest($kind)) {
                break;
            }
        }
    }

    private function evictOldest(int $onlyKind): bool
    {
        $victimId = null;
        foreach ($this->entries as $id => $entry) {
            if ($onlyKind >= 0 && $entry['kind'] !== $onlyKind) {
                continue;
            }
            $victimId = $id;
            break;
        }
        if ($victimId === null) {
            return false;
        }
        $entry = $this->entries[$victimId];
        unset($this->entries[$victimId]);
        $res = $entry['res'];
        $kind = $entry['kind'];
        $bytes = $res->bytes();
        $this->bytes -= $bytes;
        $this->bytesByKind[$kind] = ($this->bytesByKind[$kind] ?? 0) - $bytes;
        $this->countByKind[$kind] = ($this->countByKind[$kind] ?? 0) - 1;
        $this->evictionsByKind[$kind] = ($this->evictionsByKind[$kind] ?? 0) + 1;
        $res->release();

        return true;
    }

    /** 清空全部资源（设备释放 / 窗口关闭）；计数保留，便于读完整生命周期 */
    public function clear(): void
    {
        foreach ($this->entries as $entry) {
            $entry['res']->release();
        }
        $this->entries = [];
        $this->probes = [];
        $this->bytes = 0;
        $this->bytesByKind = [];
        $this->countByKind = [];
    }

    public function hits(?string $kind = null): int
    {
        if ($kind !== null) {
            return $this->hitsByKind[self::kindOf($kind)] ?? 0;
        }

        return \array_sum($this->hitsByKind);
    }

    public function misses(?string $kind = null): int
    {
        if ($kind !== null) {
            return $this->missesByKind[self::kindOf($kind)] ?? 0;
        }

        return \array_sum($this->missesByKind);
    }

    public function evictions(?string $kind = null): int
    {
        if ($kind !== null) {
            return $this->evictionsByKind[self::kindOf($kind)] ?? 0;
        }

        return \array_sum($this->evictionsByKind);
    }

    public function bytes(?string $kind = null): int
    {
        if ($kind !== null) {
            return $this->bytesByKind[self::kindOf($kind)] ?? 0;
        }

        return $this->bytes;
    }

    public function count(?string $kind = null): int
    {
        if ($kind !== null) {
            return $this->countByKind[self::kindOf($kind)] ?? 0;
        }

        return \count($this->entries);
    }

    public function budgetBytes(): int
    {
        return $this->budgetBytes;
    }

    public function resetStats(): void
    {
        $this->hitsByKind = [];
        $this->missesByKind = [];
        $this->evictionsByKind = [];
    }

    private static function kindOf(string $kind): int
    {
        if ($kind === 'glyph') {
            return self::kindGlyph();
        }
        if ($kind === 'image') {
            return self::kindImage();
        }
        if ($kind === 'path') {
            return self::kindPath();
        }

        return self::kindTile();
    }
}
