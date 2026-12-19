<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Rendering;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Rendering\CanvasCapabilities;
use Drift\Rendering\CapabilityLevel;
use Drift\Rendering\CapabilityTable;
use Drift\Rendering\RasterCanvas;
use Drift\Rendering\SkiaCanvas;

/**
 * 能力表契约：`CanvasCapabilities::PROFILES` 是唯一事实源，每个 profile 列全所有 op。
 *
 * ★ 档位相对参考语义（Skia CPU）判定，不再是"Raster / Skia 两列布尔"。
 * ★ 新增 op 不登记、profile 漏列、档位写错、后端 profile 名不符都会红。
 */
final class CanvasCapabilityContractTest extends SmokeTestCase
{
    public function testRegistryCoversEveryOpInEveryProfile(): void
    {
        $ops = $this->opNames();

        check(
            'CanvasCapabilities · 至少登记了 soft-raster / skia-cpu / skia-gpu 三个 profile',
            array_key_exists(CanvasCapabilities::PROFILE_SOFT_RASTER, CanvasCapabilities::PROFILES)
                && array_key_exists(CanvasCapabilities::PROFILE_SKIA_CPU, CanvasCapabilities::PROFILES)
                && array_key_exists(CanvasCapabilities::PROFILE_SKIA_GPU, CanvasCapabilities::PROFILES),
            'profiles=' . implode(',', array_keys(CanvasCapabilities::PROFILES)),
        );

        check(
            'CanvasCapabilities · 每个 profile 都列全所有 OP_*（漏列即红）',
            $this->coversAllOps(CanvasCapabilities::PROFILES, $ops),
            'ops=' . implode(',', $ops),
        );

        check(
            'CanvasCapabilities · 档位只用 exact / approximate / unsupported',
            $this->levelsValid(CanvasCapabilities::PROFILES),
            'invalid level in PROFILES',
        );

        $notes = array_keys(CanvasCapabilities::NOTES);
        sort($notes);
        check(
            'CanvasCapabilities · 每个 OP_* 都有降级 / 语义说明',
            $notes === $ops,
            'notes=' . implode(',', $notes),
        );
        foreach (CanvasCapabilities::NOTES as $op => $note) {
            check(
                "CanvasCapabilities · {$op} 的说明非空",
                trim($note) !== '',
                'empty note',
            );
        }

        $this->flushChecks();
    }

    public function testProfilesResolveToTables(): void
    {
        foreach (CanvasCapabilities::PROFILES as $profile => $row) {
            $table = CanvasCapabilities::forProfile($profile);
            check(
                "CanvasCapabilities · {$profile} 解析成同名能力表",
                $table->profile() === $profile,
                'profile=' . $table->profile(),
            );
            foreach ($row as $op => $level) {
                $expected = CapabilityLevel::from($level);
                check(
                    "CanvasCapabilities · {$profile} / {$op} 档位 = {$level}",
                    $table->level($op) === $expected
                        && $table->supports($op) === ($expected !== CapabilityLevel::Unsupported)
                        && $table->isExact($op) === ($expected === CapabilityLevel::Exact),
                    'actual=' . $table->level($op)->value,
                );
            }
        }

        $threw = false;
        try {
            CanvasCapabilities::forProfile('no-such-profile');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        check('CanvasCapabilities · 未知 profile 抛异常（写错名字不许静默降级）', $threw, 'no throw');

        $table = new CapabilityTable('probe', ['path' => CapabilityLevel::Exact]);
        check(
            'CapabilityTable · 未登记的 op 视为 unsupported',
            $table->level('shadow') === CapabilityLevel::Unsupported
                && !$table->supports('shadow')
                && !$table->isExact('shadow'),
            'level=' . $table->level('shadow')->value,
        );
        $same = new CapabilityTable('probe', ['path' => CapabilityLevel::Exact]);
        $other = new CapabilityTable('probe', ['path' => CapabilityLevel::Approximate]);
        check(
            'CapabilityTable · 同表同指纹、改档位指纹变',
            $table->equals($same) && !$table->equals($other)
                && $table->fingerprint() !== $other->fingerprint(),
            'fp=' . $table->fingerprint(),
        );

        $this->flushChecks();
    }

    public function testBackendsMatchTheirProfile(): void
    {
        $raster = (new RasterCanvas(8, 8))->capabilities();
        check(
            'CanvasCapabilities · Raster 声明 soft-raster 且与登记表一致',
            $raster->profile() === CanvasCapabilities::PROFILE_SOFT_RASTER
                && $raster->equals(CanvasCapabilities::forProfile(CanvasCapabilities::PROFILE_SOFT_RASTER)),
            'profile=' . $raster->profile(),
        );
        check(
            'CanvasCapabilities · Raster 缺 shadow、其余 op 可用（近似档）',
            !$raster->supports(CanvasCapabilities::OP_SHADOW)
                && $raster->supports(CanvasCapabilities::OP_BACKDROP)
                && !$raster->isExact(CanvasCapabilities::OP_PATH),
            'path=' . $raster->level(CanvasCapabilities::OP_PATH)->value,
        );

        $skia = (new SkiaCanvas(8, 8))->capabilities();
        check(
            'CanvasCapabilities · Skia 声明 skia-cpu 且与登记表一致',
            $skia->profile() === CanvasCapabilities::PROFILE_SKIA_CPU
                && $skia->equals(CanvasCapabilities::forProfile(CanvasCapabilities::PROFILE_SKIA_CPU)),
            'profile=' . $skia->profile(),
        );
        check(
            'CanvasCapabilities · Skia 全 op 可用且都是 exact（参考语义）',
            $skia->supports(CanvasCapabilities::OP_SHADOW)
                && $skia->isExact(CanvasCapabilities::OP_SHADOW)
                && $skia->isExact(CanvasCapabilities::OP_PATH),
            'shadow=' . $skia->level(CanvasCapabilities::OP_SHADOW)->value,
        );

        $gpu = CanvasCapabilities::forProfile(CanvasCapabilities::PROFILE_SKIA_GPU);
        check(
            'CanvasCapabilities · skia-gpu 与 skia-cpu 档位一致（只差执行档位，不差能力）',
            $gpu->levels() == $skia->levels(),
            'gpu=' . $gpu->fingerprint(),
        );

        $this->flushChecks();
    }

    public function testContractIsNotATautology(): void
    {
        $ops = $this->opNames();

        $missing = CanvasCapabilities::PROFILES;
        unset($missing[CanvasCapabilities::PROFILE_SOFT_RASTER][CanvasCapabilities::OP_SHADOW]);
        check(
            '变异自检 · 某 profile 漏一个 op ⇒ 覆盖判据必须红',
            !$this->coversAllOps($missing, $ops),
        );

        $bad = CanvasCapabilities::PROFILES;
        $bad[CanvasCapabilities::PROFILE_SOFT_RASTER][CanvasCapabilities::OP_SHADOW] = 'mostly';
        check(
            '变异自检 · 档位写成未知值 ⇒ 合法档位判据必须红',
            !$this->levelsValid($bad),
        );

        $this->flushChecks();
    }

    /** @return list<string> */
    private function opNames(): array
    {
        $ops = [];
        foreach ((new \ReflectionClass(CanvasCapabilities::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'OP_') && \is_string($value)) {
                $ops[] = $value;
            }
        }
        sort($ops);

        return $ops;
    }

    /** @param array<string, array<string, string>> $profiles
     *  @param list<string> $ops
     */
    private function coversAllOps(array $profiles, array $ops): bool
    {
        foreach ($profiles as $row) {
            $keys = array_keys($row);
            sort($keys);
            if ($keys !== $ops) {
                return false;
            }
        }

        return $profiles !== [];
    }

    /** @param array<string, array<string, string>> $profiles */
    private function levelsValid(array $profiles): bool
    {
        $valid = array_map(static fn (CapabilityLevel $l): string => $l->value, CapabilityLevel::cases());
        foreach ($profiles as $row) {
            foreach ($row as $level) {
                if (!\in_array($level, $valid, true)) {
                    return false;
                }
            }
        }

        return true;
    }
}
