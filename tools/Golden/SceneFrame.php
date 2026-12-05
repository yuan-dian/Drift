<?php
declare(strict_types=1);

namespace Drift\Dev\Golden;

use Drift\Widget\Element;

/**
 * 一次场景渲染的产物：**像素 + 产出它的根元素**。
 *
 * ★ 与 `Drift\App\Frame` 无关：那是帧循环，这是量具跑完一帧留下的两样东西。
 * ★ 根元素可空：canvas 原语场景直接画，没有树。带上它而不是另存一份场景表，
 *   是为了让"同一次挂载出两种产物"在类型上可见 —— 归因拿到的树一定就是
 *   产出这批像素的那一棵，不会因为重挂载而指错节点。
 *
 * @internal 量具专用，不进公共 API
 */
final class SceneFrame
{
    public function __construct(
        public readonly string $rgba,
        public readonly ?Element $root = null,
    ) {
    }
}
