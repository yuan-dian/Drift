<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Async\AsyncValue;
use Drift\Errors;

/**
 * `AsyncView` 的 State：读源 → `fold()` 四支 → 交给同一个 diff。
 *
 * 依赖采集与订阅在基座 `State` / `StatefulElement` 里（所有 State 共用一套），
 * 所以这里没有任何订阅代码 —— 与 `BindState` 同一条结构。
 *
 * @api
 */
final class AsyncViewState extends State
{
    public function build(BuildContext $ctx): Widget
    {
        $view = $this->widget();
        if (!$view instanceof AsyncView) {
            // 框架不变量：StatefulElement 按 get_class 配对，配错不可能发生
            Errors::report('AsyncViewState 只能配 AsyncView（框架内部不变量被破坏）');

            return SizedBox::make();
        }

        $raw = $view->source()->get();
        if (!$raw instanceof AsyncValue) {
            Errors::report(
                'AsyncView 的源必须返回 AsyncValue（收到 ' . \get_debug_type($raw) . '）',
                Errors::DIAGNOSTIC,
            );

            return Text::make($ctx->text('async.unavailable', '异步状态不可用'))->error();
        }

        // 默认支在**这里**现造：内置文案要按 ctx 的语言解析，构造期拿不到 ctx。
        return $raw->fold([
            'idle' => $view->idleBuilder() ?? self::idleArm($ctx),
            'loading' => $view->loadingBuilder() ?? self::loadingArm($ctx),
            'data' => $view->dataBuilder(),
            'error' => $view->errorBuilder() ?? self::errorArm($ctx, $view->retryAction()),
        ]);
    }

    /** @return \Closure(AsyncValue): Widget */
    private static function idleArm(BuildContext $ctx): \Closure
    {
        $text = $ctx->text('async.idle', '尚未加载');

        return static fn (AsyncValue $v): Widget => Center::make(Text::make($text)->caption());
    }

    /** @return \Closure(AsyncValue): Widget */
    private static function loadingArm(BuildContext $ctx): \Closure
    {
        $text = $ctx->text('async.loading', '加载中…');

        return static fn (AsyncValue $v): Widget => Center::make(
            Column::make()->spacing(12.0)->children([
                Spinner::make()->diameter(28.0),
                Text::make($text)->caption(),
            ])
        );
    }

    /**
     * 错误支的默认形状：`retryOn()` 给了动作就多一个重试按钮。
     *
     * ★ 这里不判"调用方是否显式给过 error()"——调用点用 `??` 分流，
     *   比另存一个布尔更不容易漂。
     *
     * @return \Closure(AsyncValue): Widget
     */
    private static function errorArm(BuildContext $ctx, ?\Closure $retry): \Closure
    {
        $fallback = $ctx->text('async.error', '加载失败');

        if ($retry === null) {
            return static fn (AsyncValue $v): Widget => Center::make(
                Text::make($v->message() !== '' ? $v->message() : $fallback)->error()
            );
        }

        $label = $ctx->text('async.retry', '重试');

        return static fn (AsyncValue $v): Widget => Center::make(
            Column::make()->spacing(12.0)->children([
                ErrorPlaceholder::make($v->message() !== '' ? $v->message() : $fallback),
                Button::make($label)->onPressed($retry),
            ])
        );
    }
}
