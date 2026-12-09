<?php
declare(strict_types=1);

namespace App\Hello;

use Drift\App\AppEntry;
use Drift\App\WindowSet;
use Drift\Platform\Macos\MacosPlatform;

/**
 * macOS 组合根：与 `bin/win32/Bootstrap.php` / `bin/x11/Bootstrap.php` 同构，
 * 唯一差别是平台实现。
 *
 * 共享代码零平台引用；换平台 = 换本文件（§5.1）。AOT 按平台各编一份 Mach-O。
 */
final class Bootstrap extends AppEntry
{
    private const WINDOW_WIDTH = 640;
    private const WINDOW_HEIGHT = 400;
    private const MIN_WIDTH = 420;
    private const MIN_HEIGHT = 320;
    private const APP_NAME = 'hello';

    protected function start(): void
    {
        $platform = new MacosPlatform();
        $set = new WindowSet($platform, self::APP_NAME);

        $set->open(
            'main',
            self::WINDOW_WIDTH,
            self::WINDOW_HEIGHT,
            static function (): HelloApplication {
                return new HelloApplication();
            },
        )->setMinSize(self::MIN_WIDTH, self::MIN_HEIGHT);

        $set->run();
    }
}
