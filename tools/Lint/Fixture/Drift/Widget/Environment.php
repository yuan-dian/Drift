<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 环境能力契约夹具：`showSnackbar` 对齐；`after` 参数名与实现不同；`openFile` 实现缺失。
 *
 * @api
 */
interface Environment
{
    public function showSnackbar(string $text): void;

    public function after(int $milliseconds, \Closure $callback): int;

    public function openFile(string $title): ?string;
}
