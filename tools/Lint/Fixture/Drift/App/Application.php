<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\App;

/**
 * 应用侧门面夹具：`showSnackbar` 与契约一致；`after` 参数名漂移（该响）；`frame` 非契约方法不报。
 *
 * @api
 */
class Application
{
    public function showSnackbar(string $text): void
    {
    }

    public function after(int $delay, \Closure $callback): int
    {
        return 0;
    }

    public function frame(): void
    {
    }
}
