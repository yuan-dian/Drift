<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Scale;
use Drift\Geometry\Size;
use Drift\Rendering\Canvas;
use Drift\Rendering\Paint;
use Drift\Text\Paragraph;
use Drift\Text\TextMetricsProvider;
use Drift\Text\TextStyle;

/**
 * 文本盒（§13.1 / §8）。
 *
 * ★ **问度量，不问平台**：`TextMetricsProvider` 在造盒时注入（§14.2），所以同一份
 *   Widget 树在测试里喂固定度量 ⇒ 布局可复现、golden 可比对。
 *
 * ★ 断行依赖可用宽度 ⇒ `performLayout()` 按约束的 maxWidth 度量一次并留下 paragraph；
 *   `contentIntrinsicHeight()` 是父盒问固有高度的另一条路径，按传入宽度再度量一次。
 *   度量器自带以 maxWidth 为键的缓存，两条路径不会重复算。
 *
 * @api
 */
final class RenderText extends RenderBox
{
    private ?Paragraph $paragraph = null;

    /**
     * `color` 从 `style` 取 ⇒ 一支 Paint 跟着盒活，跨帧复用。
     *
     * ★ 早先这里缓存的是一个 `DisplayList`：每帧 reset → 录 1 条 `drawParagraph`
     *   → replay 回真画布 —— 纯绕路（`analysis/17` §5.1 点名过）。录制没有缓存语义，
     *   只是把"直接画"变成"记下来再画一遍"。
     */
    private ?Paint $paint = null;

    public function __construct(
        private readonly string $content,
        private readonly TextStyle $style,
        private readonly TextMetricsProvider $metrics,
        private readonly Scale $scale = new Scale(1.0),
    ) {
    }

    /**
     * 新配置与本盒**完全等价**吗（内容 / 样式 / 度量源 / 缩放）？
     *
     * 只做全同判定、不做就地改写：`paragraph` 是 `performLayout()` 的产物，就地换内容
     * 会让盒带着上一轮的段落到 `paint()`（静默画旧字）。
     *
     * ★ 每项都先比身份再比值：`Text` 的派生样式来自 `ThemeData::textStyle()` 的缓存，
     *   普通文本相邻两帧拿到的是**同一个实例** ⇒ 一次身份比较即可，不必逐字段。
     *   身份不等时才回落值比较（显式写了 `->size()` / `->color()` 的文本走这条）。
     * ★ `metrics` 只比身份：换度量器就是换排版结果，必须造新盒。
     */
    public function matchesConfiguration(
        string $content,
        TextStyle $style,
        TextMetricsProvider $metrics,
        Scale $scale,
    ): bool {
        return $this->content === $content
            && ($this->style === $style || $this->style->equals($style))
            && $this->metrics === $metrics
            && $this->scale->equals($scale);
    }

    /** @internal 冒烟 / 调试：当前渲染的文本内容 */
    public function content(): string
    {
        return $this->content;
    }

    /** @internal 冒烟 / 调试：解析后的字号（角色 → 主题表 → 这里） */
    public function styleSize(): float
    {
        return $this->style->size;
    }

    /** @internal 冒烟 / 调试：解析后的完整样式（颜色也在里面，实例可比较身份） */
    public function style(): TextStyle
    {
        return $this->style;
    }

    /** @internal 冒烟 / 调试：maxLines 真的限住了几行 */
    public function lineCount(): int
    {
        return $this->paragraph?->lineCount() ?? 0;
    }

    /**
     * 首行基线（相对**盒顶**）。
     *
     * 没排版过（还没 `layout()`）或空文本 ⇒ `null`：基线的语义是"文字的底线"，
     * 空白盒没有那条线，`0.0` 会把它摆到盒顶。
     */
    #[\Override]
    public function baseline(): ?float
    {
        $paragraph = $this->paragraph;

        if ($paragraph === null || $paragraph->lines === []) {
            return null;
        }

        // 段落的坐标系是**内容盒**（`paint()` 已按 padding 平移）⇒ 基线要加回内容原点。
        // 漏了这步：带内边距的文本在基线行里整体偏下 `padTop`，且锚点也算小同样多。
        return $this->contentOriginY() + $paragraph->lines[0]->baseline;
    }

    protected function performLayout(BoxConstraints $constraints): Size
    {
        $maxWidth = $constraints->hasBoundedWidth() ? $constraints->maxWidth : INF;

        $this->paragraph = $this->metrics->layout($this->content, $this->style, $maxWidth, $this->scale);

        return new Size($this->paragraph->width, $this->paragraph->height);
    }

    protected function contentIntrinsicWidth(float $height): float
    {
        return $this->metrics->advance($this->content, $this->style, $this->scale);
    }

    protected function contentIntrinsicHeight(float $width): float
    {
        $paragraph = $this->metrics->layout(
            $this->content,
            $this->style,
            is_infinite($width) ? INF : $width,
            $this->scale,
        );

        return $paragraph->height;
    }

    public function visitChildren(callable $visitor): void
    {
    }

    protected function paintContent(Canvas $canvas): void
    {
        if ($this->paragraph === null || $this->paragraph->lineCount() === 0) {
            return;
        }

        $color = TextPaint::color($this->style);
        $canvas->drawParagraph($this->paragraph, $this->paint ??= Paint::fill($color), 0.0, 0.0);
    }
}
