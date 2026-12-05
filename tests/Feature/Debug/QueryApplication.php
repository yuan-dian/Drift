<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Debug;

use Drift\App\Application;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Geometry\BoxConstraints;
use Drift\Widget\Column;
use Drift\Widget\Widget;

/**
 * 判据夹具：一层有状态父节点 + 一个由父产生的子节点。
 *
 * ★ 住在独立文件是因为 `QueryTest` 与 `DebugSessionTest` 都用它。定义留在
 *   `QueryTest.php` 尾部时，`DebugSessionTest` 单跑整文件 8 个用例全报 `Class not found`。
 * ★ 取 State 走 {@see self::state()} 而不是静态 `$last`：静态字段在同进程连跑用例时
 *   会留上一个用例的实例。
 */
final class QueryApplication extends Application
{
    /** 造应用并挂上帧探针（不推帧；State 要等首帧才建出来）。 */
    public static function boot(BoxConstraints $constraints): self
    {
        $app = new self();
        $app->attach(new SurfaceProbe(), $constraints);

        return $app;
    }

    /** 树里那个 `QueryState`；未推帧时为 `null`。 */
    public function state(): ?QueryState
    {
        $hit = $this->root()?->findStateOf(QueryState::class);

        return $hit instanceof QueryState ? $hit : null;
    }

    public function buildRoot(): Widget
    {
        return Column::make()->children([new QueryProbe()]);
    }
}
