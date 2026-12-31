<?php
declare(strict_types=1);

namespace {{APP_NAMESPACE}};

use Drift\App\Application as BaseApplication;
use Drift\Widget\Center;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * 应用只写三样：`buildRoot()` / `title()` / `commands()`。
 * 平台实现由组合根交给 `PlatformFactory` 选择，这里不认识平台名。
 */
final class Application extends BaseApplication
{
    public function buildRoot(): Widget
    {
        return Center::make(Text::make('{{APP_NAME}}')->title());
    }

    public function title(): string
    {
        return '{{APP_NAME}}';
    }
}
