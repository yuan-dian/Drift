<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Core\Readable;
use Drift\Errors;
use Drift\Widget\Traits\TextStyleSetters;

/**
 * 内容来自 `Readable` 的文本：**读点就在自己这一层**，不需要包一层 builder 闭包。
 *
 * ```php
 * Text::of($this->count, '计数 ')->body()      // 取代 Bind::make(fn (BuildContext $ctx) => Text::make(...))
 * ```
 *
 * ★ 它是 `Bind` 的专用形态，不是第二个机制：依赖采集与订阅仍在 `State` /
 *   `StatefulElement` 里，本类只负责"在 build 里读一次、拼好字符串、套上样式"。
 * ★ 每次重建只重跑这一个 State（≈3 个元素），页面与兄弟节点不动。
 * ★ 样式与 `Text` 一一对应（同一个 `TextStyleSetters`）：声明整份转交，不逐轴复写。
 *
 * @api
 */
final class ReactiveText extends StatefulWidget
{
    use TextStyleSetters;

    private Readable $source;
    private string $prefix;
    private string $suffix;

    public function __construct(Readable $source, string $prefix = '', string $suffix = '')
    {
        parent::__construct();
        $this->source = $source;
        $this->prefix = $prefix;
        $this->suffix = $suffix;
    }

    /** @api */
    public static function of(Readable $source, string $prefix = '', string $suffix = ''): self
    {
        return new self($source, $prefix, $suffix);
    }

    public function source(): Readable { return $this->source; }
    public function prefix(): string { return $this->prefix; }
    public function suffix(): string { return $this->suffix; }

    public function createState(): State
    {
        return new ReactiveTextState();
    }
}

/**
 * `ReactiveText` 的 State：唯一职责是在 build 里 `get()` 一次。
 *
 * @internal
 */
final class ReactiveTextState extends State
{
    public function build(BuildContext $ctx): Widget
    {
        $widget = $this->widget();
        if (!$widget instanceof ReactiveText) {
            Errors::report('ReactiveTextState 只能配 ReactiveText（框架内部不变量被破坏）');

            return SizedBox::make();
        }

        $text = Text::make($widget->prefix() . (string) $widget->source()->get() . $widget->suffix());
        $text->adoptStyleSpec($widget->textStyleSpec());

        return $text;
    }
}
