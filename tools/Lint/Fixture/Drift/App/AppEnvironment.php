<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\App;

use Drift\Widget\Environment;

/**
 * 签名对账夹具：`after` 参数名漂移（该响）；`openFile` 缺失（该响）；`hasSnackbar` 非契约方法不报。
 *
 * @api
 */
final class AppEnvironment implements Environment
{
    public function showSnackbar(string $text): void
    {
    }

    public function after(int $delay, \Closure $callback): int
    {
        return 0;
    }

    public function hasSnackbar(): bool
    {
        return false;
    }
}
