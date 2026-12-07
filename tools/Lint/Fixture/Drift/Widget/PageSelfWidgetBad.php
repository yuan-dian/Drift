<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

use Drift\Widget\Page;

/**
 * Page 子类里用 $this->widget() —— 拿到的是宿主 PageShell，不是页面自己。
 */
final class PageSelfWidgetBad extends Page
{
    public function touchesSelf(): object
    {
        return $this->widget();
    }
}
