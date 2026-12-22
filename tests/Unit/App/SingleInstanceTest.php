<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\ActivationPayload;
use Drift\App\SingleInstance;
use Drift\Dev\Tests\Support\HeadlessInstanceLock;
use Drift\Dev\Tests\Support\HeadlessPlatform;
use Drift\Dev\Tests\Support\SmokeTestCase;

/**
 * `SingleInstance::claim()` 的四条分支。
 *
 * ★ 这里验的是**策略**（谁继续、谁退出），跨进程互斥本身是壳的事 ——
 *   由真机探针（同一 exe 起两份）守，单测里的 `HeadlessInstanceLock` 只是内存替身。
 */
final class SingleInstanceTest extends SmokeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();   // `check()` 靠它登记当前用例

        HeadlessInstanceLock::reset();
        SingleInstance::release();
    }

    protected function tearDown(): void
    {
        SingleInstance::release();
        HeadlessInstanceLock::reset();

        parent::tearDown();
    }

    public function testPlatformWithoutLockLetsTheProcessThrough(): void
    {
        $platform = (new HeadlessPlatform())->withoutInstanceLock();

        check(
            '单实例 · 平台没接 ⇒ 放行（宁可多开，不要起不来）',
            SingleInstance::claim($platform, 'x') === true,
        );

        $this->flushChecks();
    }

    public function testFirstProcessClaimsAndSecondIsTurnedAway(): void
    {
        check('单实例 · 主实例起得来', SingleInstance::claim(new HeadlessPlatform(), 'x') === true);

        // 另一个"进程" = 新平台实例 + 同一身份。
        check('单实例 · 第二个进程被拒', SingleInstance::claim(new HeadlessPlatform(), 'x') === false);

        $this->flushChecks();
    }

    public function testDifferentIdsDoNotCollide(): void
    {
        $platform = new HeadlessPlatform();

        check(
            '单实例 · 不同应用身份互不影响（锁按 id 分，不按框架名）',
            SingleInstance::claim($platform, 'a') === true
            && SingleInstance::claim($platform, 'b') === true,
        );

        $this->flushChecks();
    }

    public function testReleaseLetsTheNextClaimIn(): void
    {
        $platform = new HeadlessPlatform();

        check('单实例 · 先占住', SingleInstance::claim($platform, 'x') === true);

        SingleInstance::release();

        check(
            '单实例 · 释放后可再拿（锁真的随句柄释放，不是"启动时写个 pid 文件"）',
            SingleInstance::claim($platform, 'x') === true,
        );

        $this->flushChecks();
    }

    public function testActivationPayloadIsDeliveredOnce(): void
    {
        $dir = \sys_get_temp_dir() . '/drift-single-' . \bin2hex(\random_bytes(4));
        \mkdir($dir, 0700, true);
        try {
            $primary = (new HeadlessPlatform())->withConfigDir($dir);
            check('单实例 · 主实例起得来', SingleInstance::claim($primary, 'app') === true);

            $secondary = (new HeadlessPlatform())->withConfigDir($dir);
            $payload = ActivationPayload::of(['/tmp/report.txt'], '/work', 'tok');
            check('单实例 · 第二实例被拒', SingleInstance::claim($secondary, 'app', $payload) === false);

            $got = SingleInstance::nextActivation();
            check(
                '单实例 · 激活载荷 args/cwd/token 原样交付',
                $got !== null && $got->args === ['/tmp/report.txt'] && $got->cwd === '/work' && $got->token === 'tok',
                $got === null ? 'null' : \json_encode($got->toArray(), \JSON_UNESCAPED_UNICODE),
            );
            check('单实例 · 载荷只消费一次', SingleInstance::nextActivation() === null);
        } finally {
            @\unlink($dir . '/app/activation.json');
            @\rmdir($dir . '/app');
            @\rmdir($dir);
        }

        $this->flushChecks();
    }

    public function testMalformedActivationPayloadIsRejected(): void
    {
        check('载荷 · 坏 cwd（数组）不当字符串', ActivationPayload::fromArray(['args' => [], 'cwd' => ['bad']]) === null);
        check('载荷 · 坏 args（非字符串元素）拒绝', ActivationPayload::fromArray(['args' => [1], 'cwd' => '/w']) === null);
        check('载荷 · 缺字段拒绝', ActivationPayload::fromArray(['args' => []]) === null);
        check('载荷 · 合法往返', ActivationPayload::fromArray(['args' => ['f'], 'cwd' => '/w'])?->cwd === '/w');
        $this->flushChecks();
    }
}
