<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 错误边界的**占位**（O-12 A′：捕获后该子树显示的东西）。
 *
 * ```php
 * ErrorPlaceholder::make('Unhandled Match Error')
 * ```
 *
 * ★ 用现成控件组合（`Center` + `Text::error()`）—— 不新造渲染盒：占位自己崩的
 *   概率必须趋近零，而它越简单越接近零（O-12：占位是"最可见的那条痕迹"，
 *   不是功能）。
 *
 * ★ **消息原文上屏**：不吞、不改写 —— 用户与开发者看到同一句话（G2）。
 *
 * @api
 */
final class ErrorPlaceholder extends StatelessWidget
{
    public function __construct(
        private readonly string $message,
        private readonly ?string $source = null,
        private readonly ?string $label = null,
    ) {
        parent::__construct();
    }

    public static function make(string $message, ?string $source = null, ?string $label = null): self
    {
        return new self($message, $source, $label);
    }

    public function message(): string
    {
        return $this->message;
    }

    /** 异常的源码位置 `basename:行`；不可用时为 null（AOT release 无源码跟踪） */
    public function source(): ?string
    {
        return $this->source;
    }

    /** 出错上下文标签（页面 key / 浮层编号）；未提供时为 null */
    public function label(): ?string
    {
        return $this->label;
    }

    public function build(BuildContext $context): Widget
    {
        // 前缀走占位符而不是拼接：语序在别的语言里会翻过来（`Failed: X` / `X 出错`）
        $children = [
            Text::make($context->text('error.placeholder', '此内容出错：:message', [
                'message' => $this->message,
            ]))->error(),
        ];

        $meta = [];
        if ($this->source !== null) {
            $meta[] = $context->text('error.placeholder.source', '位置：:source', ['source' => $this->source]);
        }
        if ($this->label !== null) {
            $meta[] = $context->text('error.placeholder.label', '上下文：:label', ['label' => $this->label]);
        }
        if ($meta === []) {
            return Center::make($children[0]);
        }

        $children[] = Text::make(\implode(' · ', $meta))->caption();

        return Center::make(Column::make($children));
    }
}
