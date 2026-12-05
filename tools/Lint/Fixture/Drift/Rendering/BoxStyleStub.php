<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Rendering;

/**
 * BoxStyle 的隔离替身：夹具里 `use Drift\Rendering\BoxStyle` 指向它。
 * 投影只改 namespace 声明，use 原样 ⇒ 物理前缀必须投影成 `Drift\Rendering`。
 */
final class BoxStyle
{
}
