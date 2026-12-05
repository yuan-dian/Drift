<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Support;

use Drift\App\Application;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Geometry\BoxConstraints;
use Drift\Widget\Column;
use Drift\Widget\Widget;

/**
 * 判据夹具：只有一个自增计数的应用。
 *
 * ★ 住在 Support 是因为 `RecorderTest` / `NetworkTest` / `AlignTest` 三处都用它。
 *   定义留在某个测试文件尾部时，另外两处单跑报 `Class not found` —— 全量能过
 *   只是文件加载顺序的巧合。
 * ★ 取 State 走 {@see self::state()} 而不是静态 `$last`：静态字段在同进程连跑用例时
 *   会留上一个用例的实例，漏推帧的用例于是把状态写到陌生节点，症状不是报错。
 */
final class CounterApplication extends Application
{
    /** 造应用并挂上帧探针（不推帧；State 要等首帧才建出来）。 */
    public static function boot(BoxConstraints $constraints): self
    {
        $app = new self();
        $app->attach(new SurfaceProbe(), $constraints);

        return $app;
    }

    /** 树里那个 `CounterState`；未推帧时为 `null`。 */
    public function state(): ?CounterState
    {
        $hit = $this->root()?->findStateOf(CounterState::class);

        return $hit instanceof CounterState ? $hit : null;
    }

    public function buildRoot(): Widget
    {
        return Column::make()->children([new CounterProbe()]);
    }
}
