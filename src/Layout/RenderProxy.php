<?php
declare(strict_types=1);

namespace Drift\Layout;

/**
 * 纯转发盒：唯一的孩子铺满内容盒，自己**不施加任何几何**（arch-v2 `02` §11，W5）。
 *
 * ```php
 * // `Padding` / `SizedBox` / `Center` 现在都产它 —— 内距、尺寸、居中由 `mods`
 * // 递到基类，`RenderBox::layout()` 的 ① / ② / ③ / ⑤ / ⑦ 五步施加。
 * $box = new RenderProxy();
 * ```
 *
 * ## 为什么它存在
 *
 * W5 的判据是「修饰**是字段**，不是节点」：`padding` / `width` / `height` /
 * `center` 都不是"套一层盒"，而是盒上的字段。于是"只为了施加一个内距而造出来的
 * 盒"没有存在理由 —— 但**代理盒本身**还需要一个具体类（`RenderProxyBox` 是抽象
 * 的，`ProxyElement::adoptBoxes()` 又要求盒能 `setChild()`）。
 *
 * 于是五个修饰盒**全部**收敛成"本类 + `mods`"：
 *
 * | 原类 | 原来自己做的事 | 现在由谁做 | 删于 |
 * |---|---|---|---|
 * | `RenderPadding` | `deflate` / `inflate` / 子偏移 `(padL, padT)` | 基类 ②⑤ + `paint()` 的 translate | M2-3 |
 * | `RenderSizedBox` | 逐轴夹取 + 紧约束 | `Modifier::tighten()`（①，同一套夹取规则） | M2-3 |
 * | `RenderCenter` | `loosen()` + 按上限算偏移 | 基类 ③ + ⑦（偏移按可用空间，逐字复刻旧口径） | M2-4 |
 * | `RenderFlexible` | 带 flex 份额 | `mods.grow` ⇒ `setMods()` 里 `setFlexIntent()` | M2-4 |
 * | `RenderCard` | 底 / 边 / 圆角 / 阴影 / 内距 | `Modifier::paintBehind()` + ②⑤⑦ | M2-5 |
 *
 * ★ **`Card` 回到"自己是一层盒"**（2026-10-31，走本类）：M2-5 曾把它改成
 *   `StatelessWidget`，在 `build()` 里把样式写成**子控件**的 `mods`。那条路要求
 *   孩子产盒、不产盒两种各走一条（后者得先套 `SizedBox`），还会**覆盖孩子自己的
 *   样式**。现在 `Card` 就是 `RenderProxy` + 主题默认样式（`defaultBoxStyle()`），
 *   孩子原样挂在下面 —— 与 `Padding` / `SizedBox` 同一条路，零 `instanceof` 分支。
 *
 * ⇒ **"修饰是字段，不是节点"这条判据在 W5 兑现完毕**：今天没有任何"只为施加一个
 * 修饰而存在"的 `RenderBox` 子类。
 *
 * ★ 布局（孩子铺满）由 `RenderProxyBox` 的默认实现给，本类只声明"配置自由"。
 *
 * @api
 */
final class RenderProxy extends RenderProxyBox
{
    /**
     * 零字段：内距 / 尺寸 / 居中 / flex / inset / 样式全在 `mods`，唯一的孩子原样挂在下面。
     *
     * ⇒ 新配置不需要"写进盒"（`setMods()` 已逐字段落过），复用旧盒即可 —— 也让布局
     * 缓存有机会命中。`Padding` / `Card` / `Align` / `SizedBox` 全走这里，是页面里
     * 最多的节点。
     */
    #[\Override]
    public function isConfigurationFree(): bool
    {
        return true;
    }
}
