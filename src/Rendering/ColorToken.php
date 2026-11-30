<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Rendering\Color;

/**
 * 语义颜色角色：控件只说角色（`->error()`），不说颜色；换肤改这张表，不改调用点。
 *
 * ★ 是枚举不是字符串键：拼错是编译错，字符串键要等运行期才发现。
 * ★ 三档底色不重叠：`Pane` 画布底（最暗）、`Chrome` 外壳底（中间）、
 *   `Surface` 面板底（最亮，亮于画布 ⇒ 浮起来）。暗色表里 `Accent`/`Danger`
 *   各提亮一档，否则"深蓝压深灰"看不清。
 * ★ 状态色成对：`Success`/`Warning`/`Info`/`Danger` 是前景，`*Surface` 是容器底；
 *   只给一个色，调用方会各自配底、又散回 hex。
 *
 * @api
 */
enum ColorToken
{
    /** 画布底（最暗一档；窗口 / 页面背景板） */
    case Pane;
    /** 面板底（最亮一档；卡片 / 弹层 / 内容底） */
    case Surface;
    /** 外壳 / 顶条 / 按钮默认底（中间档） */
    case Chrome;
    /** 正文文字 */
    case Text;
    /** 次要文字 */
    case Muted;
    /** 边框与分割线 */
    case Border;
    /** 强调（链接 / 选中） */
    case Accent;
    /** 破坏性操作 / 失败 */
    case Danger;
    /** 成功前景 */
    case Success;
    /** 成功容器底 */
    case SuccessSurface;
    /** 警告前景（进行中状态也用这一档橙色） */
    case Warning;
    /** 警告容器底 */
    case WarningSurface;
    /** 信息前景 */
    case Info;
    /** 信息容器底 */
    case InfoSurface;
    /** 失败容器底 */
    case DangerSurface;
    /** 悬停态底 */
    case Hover;
    /** 按下态底 */
    case Pressed;
    /** 实心底上的悬停提亮：`Hover` 换底色会掺灰发浑，这档半透明叠加只提亮不改色相。 */
    case OverlayHover;
    /** 实心底上的按下提亮（比 `OverlayHover` 更重）。 */
    case OverlayPressed;
    /** 模态遮罩：压暗身下的整片背景 */
    case Scrim;

    public function lightValue(): Color
    {
        return match ($this) {
            self::Pane    => Color::fromRgb(0xE9, 0xEB, 0xEF),
            self::Surface => Color::fromRgb(0xFF, 0xFF, 0xFF),
            self::Chrome  => Color::fromRgb(0xF3, 0xF3, 0xF3),
            self::Text    => Color::fromRgb(0x1F, 0x23, 0x28),
            self::Muted   => Color::fromRgb(0x6E, 0x77, 0x81),
            self::Border  => Color::fromRgb(0xD8, 0xDE, 0xE4),
            self::Accent  => Color::fromRgb(0x09, 0x69, 0xDA),
            self::Danger  => Color::fromRgb(0xD1, 0x24, 0x2F),
            self::DangerSurface => Color::fromRgb(0xFF, 0xEB, 0xEE),
            self::Success => Color::fromRgb(0x2E, 0x7D, 0x32),
            self::SuccessSurface => Color::fromRgb(0xE8, 0xF5, 0xE9),
            self::Warning => Color::fromRgb(0xE6, 0x51, 0x00),
            self::WarningSurface => Color::fromRgb(0xFF, 0xF3, 0xE0),
            self::Info    => Color::fromRgb(0x15, 0x65, 0xC0),
            self::InfoSurface => Color::fromRgb(0xE3, 0xF2, 0xFD),
            self::Hover   => Color::fromRgb(0xEC, 0xF0, 0xF5),
            self::Pressed => Color::fromRgb(0xDF, 0xE6, 0xEF),
            // 叠加档两套主题同值：提亮量相对底色，底色已随主题变。
            self::OverlayHover   => Color::fromRgba(255, 255, 255, 40),
            self::OverlayPressed => Color::fromRgba(255, 255, 255, 70),
            self::Scrim          => Color::fromRgba(0, 0, 0, 90),
        };
    }

    public function darkValue(): Color
    {
        return match ($this) {
            self::Pane    => Color::fromRgb(0x1E, 0x1E, 0x1E),
            self::Surface => Color::fromRgb(0x33, 0x33, 0x33),
            self::Chrome  => Color::fromRgb(0x2B, 0x2B, 0x2B),
            self::Text    => Color::fromRgb(0xE6, 0xE6, 0xE6),
            self::Muted   => Color::fromRgb(0x9A, 0xA0, 0xA6),
            self::Border  => Color::fromRgb(0x3C, 0x3C, 0x3C),
            self::Accent  => Color::fromRgb(0x4C, 0x9A, 0xFF), // 提亮一档
            self::Danger  => Color::fromRgb(0xF8, 0x51, 0x49), // 同上
            self::DangerSurface => Color::fromRgb(0x47, 0x23, 0x2A),
            self::Success => Color::fromRgb(0x66, 0xD2, 0x8A),
            self::SuccessSurface => Color::fromRgb(0x20, 0x37, 0x2A),
            self::Warning => Color::fromRgb(0xF5, 0xB8, 0x5A),
            self::WarningSurface => Color::fromRgb(0x3A, 0x2F, 0x1D),
            self::Info    => Color::fromRgb(0x8A, 0xB4, 0xFF),
            self::InfoSurface => Color::fromRgb(0x20, 0x32, 0x4A),
            self::Hover   => Color::fromRgb(0x33, 0x33, 0x33),
            self::Pressed => Color::fromRgb(0x3F, 0x3F, 0x3F),
            self::OverlayHover   => Color::fromRgba(255, 255, 255, 40),
            self::OverlayPressed => Color::fromRgba(255, 255, 255, 70),
            self::Scrim          => Color::fromRgba(0, 0, 0, 90),
        };
    }

    /**
     * 高对比度取值；`null` = 该角色没有高对比形态（`withHighContrast()` 跳过）。
     *
     * `Hover` / `Pressed` 的 HC 形态通常是描边而非换底色，硬给值只会两者都变全黑、
     * 无法区分。
     */
    public function highContrastValue(): ?Color
    {
        return match ($this) {
            self::Pane    => Color::fromRgb(0xFF, 0xFF, 0xFF),
            self::Surface => Color::fromRgb(0xFF, 0xFF, 0xFF),
            self::Chrome  => Color::fromRgb(0xFF, 0xFF, 0xFF),
            self::Text    => Color::fromRgb(0x00, 0x00, 0x00),
            self::Muted   => Color::fromRgb(0x00, 0x00, 0x00),
            self::Border  => Color::fromRgb(0x00, 0x00, 0x00),
            self::Accent  => Color::fromRgb(0x00, 0x00, 0xCC),
            self::Danger  => Color::fromRgb(0xCC, 0x00, 0x00),
            self::DangerSurface => Color::white(),
            self::Success => Color::fromRgb(0x00, 0x70, 0x2C),
            self::SuccessSurface => Color::white(),
            self::Warning => Color::fromRgb(0x8A, 0x4B, 0x00),
            self::WarningSurface => Color::white(),
            self::Info    => Color::fromRgb(0x00, 0x00, 0xCC),
            self::InfoSurface => Color::white(),
            self::Hover, self::Pressed => null,
            self::OverlayHover, self::OverlayPressed => null,
            // HC 下背景纯白/纯黑，90 的遮罩压不住。
            self::Scrim   => Color::fromRgba(0, 0, 0, 160),
        };
    }
}
