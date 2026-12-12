<?php
declare(strict_types=1);

namespace Drift\Dev\Smoke\App;

use Drift\App\Application;
use Drift\State\Cell;
use Drift\Widget\Bind;
use Drift\Widget\SizedBox;
use Drift\Widget\SplitView;
use Drift\Widget\Widget;

/**
 * 分栏拖动夹具：`Bind::of(Cell, fn($f) => SplitView)`，复刻 showcase 的受控写法。
 *
 * ★ 比例住 `Cell` 而不是 State 字段：这是 `SplitView` 的真实用法（拖动每帧写值，
 *   只重建这一个 Bind 段）。夹具照抄这个形状，判据才能验到"写回 → Bind 重建 →
 *   setFraction → 松手不回弹"整条链，而不是只验盒自己记的临时值。
 *
 * @internal 测试夹具
 */
final class SplitDragApplication extends Application
{
    public Cell $fraction;

    public function __construct()
    {
        $this->fraction = Cell::of(0.3);

        parent::__construct();
    }

    public function buildRoot(): Widget
    {
        $cell = $this->fraction;

        return Bind::of($cell, static function (float $f) use ($cell): Widget {
            return SplitView::make(
                SizedBox::make()->size(10.0, 10.0),
                SizedBox::make()->size(10.0, 10.0),
            )
                ->fraction($f)
                ->dividerWidth(6.0)
                ->onChanged(static function (float $v) use ($cell): void {
                    $cell->set($v);
                });
        });
    }
}
