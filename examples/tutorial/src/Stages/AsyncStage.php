<?php
declare(strict_types=1);

namespace App\Tutorial\Stages;

use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\ButtonVariant;
use Drift\Widget\Column;
use Drift\Widget\Row;
use Drift\Widget\Spacer;
use Drift\Widget\Spinner;
use Drift\Widget\State;
use Drift\Widget\StatefulWidget;
use Drift\Widget\Text;
use Drift\Widget\Widget;

/**
 * ④ 异步 —— 两态与线程亲和。
 *
 * ★ `$this->application()` **这个方法不存在**（§4.3 禁 `Widget → App`），
 *   而 tpc 不校验方法存在性 ⇒ 写错了照样编译通过、smoke 也全绿、
 *   `Errors.log` 里什么都没有，真机一点就崩。这条在示例台上真的咬过一次
 *   （`SnackbarPage`，2026-10-23）。
 *   本段不需要组合根递门面：`State::after()` 是框架托管的能力（经管线落到
 *   本窗 `PumpHost`），随 State 卸载自动取消，切走再回来不会被旧回调改状态。
 *
 * ## 这就是真应用的形状
 *
 * `loading → 结果到达` 两态，中间那条线由**异步**提供：本例用 `State::after()`
 * （定时器）；真异步（IO / 子进程）换成 `Job` + `submit()`，**形状完全一样** ——
 * 发出去时 `setState(loading)`，`onDone` 里 `setState(ready)`。
 *
 * ★ `after()` 的回调在 **UI 线程**上跑（所以能直接 `setState`）；
 *   `Job::run()` 才是后台线程，它**不许碰** Widget / Element / State（§5.3）。
 */
final class AsyncStage extends StatefulWidget
{
    public static function make(): self
    {
        return new self();
    }

    #[\Override]
    public function createState(): State
    {
        return new AsyncState();
    }
}

final class AsyncState extends State
{
    private bool $loading = false;

    private string $result = '（还没加载）';

    #[\Override]
    public function build(BuildContext $ctx): Widget
    {
        return Column::make()->spacing(8.0)->children([
            Text::make('④ 异步（State::after 零接线）')->heading(),
            Text::make('loading → 结果到达。State::after() 随卸载自动取消，无需组合根接线。')
                ->caption(),
            Text::make('★ $this->application() 这个方法并不存在（§4.3），而 tpc 不校验它。')
                ->caption(),

            Row::make()->spacing(8.0)->children([
                Button::make('开始加载')
                    ->variant(ButtonVariant::Primary)
                    ->onPressed(function (): void {
                        $this->load();
                    }),
                Spacer::make(),
            ]),

            $this->statusLine(),
        ]);
    }

    /** 两态一行：加载中转圈，否则显示结果 */
    private function statusLine(): Widget
    {
        if ($this->loading) {
            return Row::make()->spacing(8.0)->children([
                Spinner::make()->diameter(16.0),
                Text::make('加载中…（700ms 后结果到达）')->caption(),
            ]);
        }

        return Text::make($this->result)->body();
    }

    private function load(): void
    {
        $this->setState(function (): void {
            $this->loading = true;
        });

        $this->after(700, function (): void {
            // ★ 回调在 UI 线程 ⇒ 可以直接 setState，且随本 State 卸载自动取消。
            //   真异步换 `Job` + `TaskHost`：`Job::run()` 在后台线程，
            //   它只许算数据，碰 Widget/Element/State 会破坏单线程亲和（§5.3）。
            $this->setState(function (): void {
                $this->loading = false;
                $this->result = '结果到了：42（700ms 后送达）';
            });
        });
    }
}
