<?php
declare(strict_types=1);

namespace Drift\Rendering;

use Drift\Geometry\DamageRegion;

/**
 * 每帧不可变场景：一张命令流 + 本帧损伤区。
 *
 * 可回放到任意画布（真实表面 / 测试录制面 / 预览），按损伤矩形裁剪重放。
 * 录制期间不碰表面，损伤在重放前确定（P3「Scene 可重放」的落点）。
 *
 * @api
 */
final readonly class Scene
{
    public function __construct(
        public DisplayList $displayList,
        public DamageRegion $damage,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->displayList->count() === 0;
    }

    /**
     * 重放场景。`$clipToDamage = false` 或整帧损伤时直接整棵回放；
     * 局部帧按损伤矩形并集裁剪重放（一次遍历，未损伤像素保持不动）。
     */
    public function replay(Canvas $canvas, bool $clipToDamage = true): void
    {
        if (!$clipToDamage || $this->damage->isFull()) {
            $this->displayList->replay($canvas);

            return;
        }
        $canvas->pushClipRegion($this->damage);
        $this->displayList->replay($canvas);
        $canvas->popClip();
    }
}
