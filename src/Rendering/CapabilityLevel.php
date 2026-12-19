<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 后端对某个 op 的支持档位：exact / approximate / unsupported。
 *
 * ★ 只描述语义与降级，不描述像素是否逐字节一致（那是后端 profile 的确定性口径）。
 * ★ `Approximate` 的具体偏差登记在 `CanvasCapabilities::NOTES`。
 *
 * @api
 */
enum CapabilityLevel: string
{
    case Exact = 'exact';
    case Approximate = 'approximate';
    case Unsupported = 'unsupported';
}
