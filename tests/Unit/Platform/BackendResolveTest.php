<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Platform;

use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Rendering\RenderBackend;

/**
 * 后端解析：偏好（应用要什么）× 可用性（环境有什么）。
 *
 * 两条静默失败都值得单独立项：只认偏好 ⇒ 纯 PHP 下默认 Skia 调不存在的桥；
 * 只认可用性 ⇒ 显式 Soft 被吞掉，golden 拿到不确定性后端。后端身份用 enum，
 * 写错名字在类型层面不存在；探测用可注入的闭包，测试不必真删桥。
 */
final class BackendResolveTest extends SmokeTestCase
{
    /** @return array<string, array{0: ?RenderBackend, 1: bool, 2: RenderBackend}> */
    private static function table(): array
    {
        return [
            '默认 + 有桥' => [null, true, RenderBackend::Skia],
            '默认 + 无桥' => [null, false, RenderBackend::Soft],
            '显式 skia + 有桥' => [RenderBackend::Skia, true, RenderBackend::Skia],
            '显式 skia + 无桥' => [RenderBackend::Skia, false, RenderBackend::Soft],
            '显式 soft + 有桥' => [RenderBackend::Soft, true, RenderBackend::Soft],
            '显式 soft + 无桥' => [RenderBackend::Soft, false, RenderBackend::Soft],
        ];
    }

    public function testResolveTable(): void
    {
        check(
            'Platform · 前置：默认后端不是 Soft（否则"显式 Soft"两行对该值恒真）',
            RenderBackend::DEFAULT !== RenderBackend::Soft,
            '默认实际 ' . RenderBackend::DEFAULT->value,
        );

        foreach (self::table() as $label => [$preference, $available, $expected]) {
            $probe = static fn (): bool => $available;
            $actual = RenderBackend::resolve($preference, $probe);
            check(
                'Platform · ' . $label . ' ⇒ ' . $expected->value,
                $actual === $expected,
                '入参 ' . ($preference === null ? 'null' : $preference->value)
                    . ' + 桥' . ($available ? '在' : '不在')
                    . '，实际 ' . $actual->value,
            );
        }
    }

    public function testProbeIsCalledOnlyWhenSkiaIsWanted(): void
    {
        $calls = 0;
        $probe = static function () use (&$calls): bool {
            ++$calls;

            return false;
        };

        RenderBackend::resolve(RenderBackend::Skia, $probe);
        check('Platform · 显式 Skia 会问一次桥', $calls === 1, 'calls=' . $calls);

        $calls = 0;
        RenderBackend::resolve(RenderBackend::Soft, $probe);
        check('Platform · 显式 Soft 不问桥', $calls === 0, 'calls=' . $calls);
    }

    public function testUnknownValueIsRejected(): void
    {
        $error = '';
        try {
            RenderBackend::from('vulkan');
        } catch (\ValueError $e) {
            $error = $e->getMessage();
        }

        check('Platform · 未知后端名由 ValueError 拒绝，不静默降级', $error !== '', '没有抛 ValueError');
    }

    public function testDefaultIsSkia(): void
    {
        check(
            'Platform · 默认后端是 Skia',
            RenderBackend::DEFAULT === RenderBackend::Skia,
            '实际 ' . RenderBackend::DEFAULT->value,
        );
    }
}
