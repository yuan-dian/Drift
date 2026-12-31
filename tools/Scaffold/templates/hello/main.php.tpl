<?php
declare(strict_types=1);

namespace {

    /**
     * 应用入口（`-m bin` 的硬要求：全局命名空间里唯一的 `main()`）。
     * 装配都在 `bin/Bootstrap.php`（组合根）。
     */
    function main(): void
    {
        (new \{{APP_NAMESPACE}}\Bootstrap())->run();
    }
}
