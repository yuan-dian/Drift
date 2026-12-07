<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 物理路径在 `Geometry/`，namespace 却声明成 `Widget` —— 目录移动后漏改声明的样子。
 */
final class NamespaceMismatchBad
{
}
