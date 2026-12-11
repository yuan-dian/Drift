<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\App;

use Drift\App\JobArgs;

/**
 * 一条都不该响：FIELDS 与构造器逐项同序（含默认值参数、typed const 两种形态）。
 */
final class JobFieldsGood
{
    use JobArgs;

    public const string NAME = 'fixture.job-fields-good';

    private const array FIELDS = ['alpha', 'beta', 'gamma'];

    public function __construct(
        private readonly string $alpha,
        private readonly string $beta = '',
        private readonly string $gamma = 'x',
    ) {
    }
}
