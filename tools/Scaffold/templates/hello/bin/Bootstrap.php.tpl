<?php
declare(strict_types=1);

namespace {{APP_NAMESPACE}};

use Drift\App\AppEntry;
use Drift\App\SingleInstance;
use Drift\App\WindowSet;
use Drift\Platform\PlatformFactory;

/**
 * 组合根：全应用唯一一份，平台实现由 `PlatformFactory::create()` 按编入的桥选。
 */
final class Bootstrap extends AppEntry
{
    private const WINDOW_WIDTH = 640;

    private const WINDOW_HEIGHT = 400;

    private const MIN_WIDTH = 420;

    private const MIN_HEIGHT = 320;

    private const APP_NAME = '{{APP_NAME}}';

    protected function start(): void
    {
        $platform = PlatformFactory::create();

        if (!SingleInstance::claim($platform, self::APP_NAME)) {
            return;
        }

        $set = new WindowSet($platform, self::APP_NAME);
        $set->open(
            'main',
            self::WINDOW_WIDTH,
            self::WINDOW_HEIGHT,
            static function (): Application {
                return new Application();
            },
        )->setMinSize(self::MIN_WIDTH, self::MIN_HEIGHT);

        $set->run();
    }
}
