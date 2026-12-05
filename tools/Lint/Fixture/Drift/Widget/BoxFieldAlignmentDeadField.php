<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Fixture\Drift\Widget;

/**
 * 产盒类里**完全没读**的字段 ⇒ 只该 `box-field-alignment` 报。
 *
 * `dead-widget-property` 不该报：产盒的类归 `box-field-alignment` 管，它判得更严
 * （读点必须真进盒 / 经 public 暴露 / 被 protected 子类读）。两条都判的话，
 * 这个字段会收到两条同义诊断。
 */
final class BoxFieldAlignmentDeadField
{
    private int $neverRead = 0;

    public function createRenderObject(): object
    {
        return new RenderProbeBox();
    }
}
