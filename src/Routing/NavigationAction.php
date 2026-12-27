<?php
declare(strict_types=1);

namespace Drift\Routing;

/**
 * 一次导航尝试的动作类型（守卫据此区分「进入」与「离开」）。
 *
 * @api
 */
enum NavigationAction: string
{
    case Push = 'push';

    case Pop = 'pop';

    case Forward = 'forward';

    case Replace = 'replace';

    case Reset = 'reset';
}
