<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\App;

use Drift\App\JobArgs;

/**
 * FIELDS 的 order 与构造器不一致 —— fromArgs 按位置填，第二个参数会拿到 address。
 */
final class JobFieldsBad
{
    use JobArgs;

    public const string NAME = 'fixture.job-fields-bad';

    private const array FIELDS = ['objectKeys', 'address', 'time'];

    public function __construct(
        private readonly string $objectKeys,
        private readonly string $time,
        private readonly string $address,
    ) {
    }
}
