<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Core\Readable;
use Drift\Geometry\Scale;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderText;
use Drift\Widget\Traits\TextStyleResolution;
use Drift\Widget\Traits\TextStyleSetters;

/**
 * 文本控件。
 *
 * ★ 文档只教链式一种（构造器虽在，避免双表面分叉）；链式由 `TextStyleSetters` 提供。
 * ★ 角色 / 基线 / 逐轴覆盖收在一份 {@see TextStyleSpec} 里，"没设"一律是 `null`：
 *   `size()` / `bold()` 优先于 `role()`，但**只在自己被设过时才覆盖**。
 *
 * @api
 */
final class Text extends RenderBoxWidget
{
    use TextStyleSetters;
    use TextStyleResolution;

    private string $content;

    public function __construct(string $content)
    {
        parent::__construct();
        $this->content = $content;
    }

    /** 唯一入口 —— 只吃必填项 */
    public static function make(string $content): self
    {
        return new self($content);
    }

    /**
     * 内容来自 `Readable` 的版本：读点落在文本自身，不必写 `Bind` 的 builder 闭包。
     * 返回 `ReactiveText`（借一个 State 承载订阅），运行期产出普通 `Text` 子树。
     *
     * @api
     */
    public static function of(Readable $source, string $prefix = '', string $suffix = ''): ReactiveText
    {
        return ReactiveText::of($source, $prefix, $suffix);
    }

    public function content(): string
    {
        return $this->content;
    }

    /**
     * 整份接管声明（`ReactiveText` 把声明转交给它产出的 `Text`）。
     *
     * ★ 逐轴 replay 是漂移的源头：加一根轴就多一处要记得同步的复写。
     *
     * @internal
     */
    public function adoptStyleSpec(?TextStyleSpec $spec): void
    {
        $this->mutate();
        $this->textSpec = $spec;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderText(
            $this->content,
            $this->resolvedStyle($context),
            $context->metrics(),
        );
    }

    /**
     * 内容与派生样式一个不差才复用；否则交回框架造新盒。
     *
     * 不能就地改写：`paragraph` 只有 `performLayout()` 能刷新，直接换内容会画出旧字。
     *
     * ★ 派生逻辑必须与 `createRenderObject()` 同源（同一个 `resolvedStyle()`）：写成
     *   两份必然漂移 ⇒ "判等说相同、实际样式不同" ⇒ 复用出旧颜色且不报错。
     */
    #[\Override]
    public function updateRenderObject(RenderBox $box, BuildContext $context): bool
    {
        if (!$box instanceof RenderText) {
            return false;
        }

        return $box->matchesConfiguration(
            $this->content,
            $this->resolvedStyle($context),
            $context->metrics(),
            // 与 createRenderObject() 一致：`Text` 不暴露缩放，盒拿默认 1.0。
            Scale::identity(),
        );
    }
}
