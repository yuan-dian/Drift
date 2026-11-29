<?php
declare(strict_types=1);

namespace Drift\DevTools\Inspect;

use Drift\Geometry\Rect;
use Drift\Geometry\Scale;
use Drift\Rendering\Canvas;
use Drift\Rendering\ColorToken;
use Drift\Rendering\Paint;
use Drift\Text\Paragraph;
use Drift\Text\TextMetricsProvider;
use Drift\Text\TextRole;
use Drift\Text\TextStyle;
use Drift\Theme\ThemeData;

/**
 * 叠加层上的小标签：`320×48` 这种"值就在框边上"的读数。
 *
 * ## 为什么要有缓存上限
 *
 * 度量器（`DeterministicMetricsProvider`）按 `(文本, 样式, 宽度, 缩放)` 缓存
 * 段落，**没有上限**，且它的 `clearCache()` 不在接口上。叠加层一旦每帧标
 * "当前尺寸"，拖窗口时会每秒灌进几十上百个新键 —— 那是"用了没定界"，与
 * 文件刷盘那条纪律同源。所以这里自己兜一层：超过 `CACHE_MAX` 整体清空。
 *
 * 清空而不做 LRU：标签文本的种类本来就少（尺寸 + 几个间距值），清空之后下一帧
 * 重新排一次，代价远小于维护访问序。
 *
 * ## 为什么不擦掉度量器里那些键
 *
 * 碰不到。`TextMetricsProvider` 接口只暴露 `layout` / `advance`，`clearCache()`
 * 是实现的私有便利 —— 从这里清它会连带清掉应用自己的段落缓存，下一帧整页重排，
 * 用一次"看不见的卡顿"换一个"看不见的内存峰值"，不划算。
 *
 * 真正的定界在调用方：{@see Inspector} 只在**几何稳定的帧**才标文字，拖窗口
 * 与动画期间一个键都不新增。这一层只是最后一道闸。
 *
 * @internal 叠加层绘制细节；`src` 不认识它
 */
final class Label
{
    /** 缓存条目上限：满了整体清空，不做 LRU（见类注释） */
    private const int CACHE_MAX = 128;

    private const float PAD_X = 4.0;

    private const float PAD_Y = 1.0;

    /** 标签与框的间距：贴着框线等于挡住"框在哪" */
    private const float OFFSET = 3.0;

    /** @var array<string, Paragraph> */
    private array $cache = [];

    /** 去尾零：`48.0` → `48`，`12.5` → `12.5`。与 HUD 的数字口径同一条。 */
    public static function value(float $v): string
    {
        $text = \number_format($v, 1, '.', '');

        return \str_ends_with($text, '.0') ? \substr($text, 0, -2) : $text;
    }

    /** 尺寸文案。`×` 而不是 `x`：它是乘号，不是字母。 */
    public static function size(float $w, float $h): string
    {
        return self::value($w) . '×' . self::value($h);
    }

    /**
     * 选中框的强调描边：在已有 2px 描边**外侧**再拉一圈 1px 底色。
     *
     * 单独一条 Warning 描边在浅色内容上会糊掉（也是 `Palette` 选 token 不照抄
     * Chrome 的原因）。外圈底色把它"托"出来，任何背景上都看得见，且不改变框的形状。
     */
    public static function halo(Rect $r): Rect
    {
        return new Rect($r->left - 2.0, $r->top - 2.0, $r->width + 4.0, $r->height + 4.0);
    }

    /**
     * 四角 L 形角标：`[[x1,y1,x2,y2], ...]`，共 8 段。
     *
     * 纯几何，不碰画布 —— 判据可以直接比坐标，不需要像素。
     *
     * @return list<array{0: float, 1: float, 2: float, 3: float}>
     */
    public static function corners(Rect $r, float $len): array
    {
        $l = $r->left;
        $t = $r->top;
        $rt = $r->right();
        $b = $r->bottom();
        $n = \max(1.0, \min($len, \min($r->width, $r->height) / 2.0));

        return [
            [$l, $t, $l + $n, $t], [$l, $t, $l, $t + $n],
            [$rt, $t, $rt - $n, $t], [$rt, $t, $rt, $t + $n],
            [$l, $b, $l + $n, $b], [$l, $b, $l, $b - $n],
            [$rt, $b, $rt - $n, $b], [$rt, $b, $rt, $b - $n],
        ];
    }

    /**
     * 画一个带底小标签，返回它实际落位的矩形。
     *
     * 落位规则：默认贴在框的**上方外侧**（左对齐）；上面放不下就翻到框内上方；
     * 横向越过视口右缘就左移回来。放不下就不画 —— 比画到画布外被裁掉诚实。
     *
     * @param Rect $viewport 用来夹取，`null` 表示不限（判据用）
     */
    public function paint(
        Canvas $canvas,
        Rect $anchor,
        string $text,
        ThemeData $theme,
        TextMetricsProvider $metrics,
        ?Rect $viewport = null,
    ): ?Rect {
        $style = $theme->textStyle(TextRole::Caption);
        $paragraph = $this->paragraph($text, $style, $metrics);
        $w = $paragraph->width + self::PAD_X * 2.0;
        $h = $paragraph->height + self::PAD_Y * 2.0;

        $x = $anchor->left;
        $y = $anchor->top - $h - self::OFFSET;
        if ($y < 0.0) {
            $y = $anchor->top + self::OFFSET;
        }
        if ($viewport !== null) {
            $x = \max(0.0, \min($x, $viewport->width - $w));
            $y = \max(0.0, \min($y, $viewport->height - $h));
        }

        $box = new Rect($x, $y, $w, $h);
        // 实底：半透明会被它正下方的内容读穿，数字随背景深浅时隐时现。
        $canvas->drawRect($box, Paint::fill($theme->color(ColorToken::Pane)->withAlpha(232)), 3.0);
        $canvas->drawParagraph($paragraph, Paint::fill($theme->color(ColorToken::Text)), $x + self::PAD_X, $y + self::PAD_Y);

        return $box;
    }

    /** 当前缓存条目数（判据用，不属于对外契约） */
    public function cachedCount(): int
    {
        return \count($this->cache);
    }

    private function paragraph(string $text, TextStyle $style, TextMetricsProvider $metrics): Paragraph
    {
        if (isset($this->cache[$text])) {
            return $this->cache[$text];
        }
        if (\count($this->cache) >= self::CACHE_MAX) {
            $this->cache = [];
        }

        return $this->cache[$text] = $metrics->layout($text, $style, \INF, Scale::of(1.0));
    }
}
