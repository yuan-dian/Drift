<?php
declare(strict_types=1);

namespace Drift\Widget\Traits;

use Drift\Rendering\Color;
use Drift\Rendering\ColorToken;
use Drift\Text\FontWeight;
use Drift\Text\TextRole;
use Drift\Text\TextStyle;
use Drift\Widget\BuildContext;

/**
 * 文本样式解析：主题角色 + 显式覆盖合成一份 `TextStyle`。
 *
 * ★ 只有一处派生：`Text` / `ReactiveText` / `LiveText` 共用。写成三份必漂移 ——
 *   判等说相同、实际样式不同 ⇒ 复用出旧样式且不报错。
 * ★ 优先级固定：`style()` 整份替换角色样式；颜色按 `style()->argb` → 角色色 →
 *   `tone()` → `color()` 逐级补；`size()` / `bold()` / `maxLines()` 最后覆盖。
 *
 * @internal
 */
trait TextStyleResolution
{
    abstract protected function explicitStyle(): ?TextStyle;

    abstract protected function explicitColor(): ?Color;

    abstract protected function toneToken(): ?ColorToken;

    abstract protected function explicitSize(): ?float;

    abstract protected function explicitBold(): ?bool;

    abstract protected function maxLinesValue(): int;

    abstract protected function ellipsizeValue(): bool;

    private function resolvedStyle(BuildContext $context, TextRole $role): TextStyle
    {
        $theme = $context->theme();

        // 显式 style() 整份替换角色样式；没给就用角色的（缓存实例 ⇒ 身份短路）
        $style = $this->explicitStyle() ?? $theme->textStyle($role);

        // 换字号不该把字变黑：显式样式没带色时继承角色色
        if ($style->argb === -1) {
            $style = $style->withArgb($theme->textColor($role)->toArgb());
        }

        $tone = $this->toneToken();
        if ($tone !== null) {
            $style = $style->withArgb($theme->color($tone)->toArgb());
        }

        $color = $this->explicitColor();
        if ($color !== null) {
            $style = $style->withArgb($color->toArgb());
        }

        $size = $this->explicitSize();
        if ($size !== null) {
            $style = $style->withSize($size);
        }

        $style = $style
            ->withMaxLines($this->maxLinesValue())
            ->withEllipsize($this->ellipsizeValue());

        $bold = $this->explicitBold();
        if ($bold !== null) {
            $style = $style->withWeight($bold ? FontWeight::Bold : FontWeight::Regular);
        }

        return $style;
    }
}
