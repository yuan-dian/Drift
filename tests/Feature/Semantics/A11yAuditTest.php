<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Semantics;

use Drift\Input\SemanticsRole;
use Drift\Layout\RenderBox;
use Drift\Layout\RenderProxy;
use Drift\Testing\Harness;
use Drift\Widget\BuildContext;
use Drift\Widget\Button;
use Drift\Widget\Column;
use Drift\Widget\NullableChildRenderObjectWidget;
use PHPUnit\Framework\TestCase;

/**
 * 未命名交互控件审计：空名 / 可聚焦无语义要报，具名与结构角色不报。
 */
final class A11yAuditTest extends TestCase
{
    public function testNamedInteractiveControlsPassAudit(): void
    {
        $h = Harness::make(Column::make()->children([
            Button::make('Add')->onPressed(static function (): void {
            }),
        ]));

        self::assertSame([], $h->a11yAudit());
    }

    public function testUnnamedInteractiveControlIsReported(): void
    {
        $h = Harness::make(Column::make()->children([
            Button::make('')->onPressed(static function (): void {
            }),
        ]));

        $audit = $h->a11yAudit();
        self::assertCount(1, $audit);
        self::assertSame('button', $audit[0]['role']);
        self::assertSame('', $audit[0]['name']);
        self::assertSame('Button', $audit[0]['type']);
        self::assertGreaterThan(0, $audit[0]['id']);
        self::assertSame(0, $audit[0]['element']);
    }

    public function testDisabledUnnamedInteractiveControlIsReported(): void
    {
        $h = Harness::make(Column::make()->children([
            Button::make('')->disabled(true)->onPressed(static function (): void {
            }),
        ]));

        $audit = $h->a11yAudit();
        self::assertCount(1, $audit, '禁用控件仍进 UIA 树，读屏会念到，缺名照报');
        self::assertSame('button', $audit[0]['role']);
        self::assertSame('Button', $audit[0]['type']);
    }

    public function testInertInteractiveControlIsNotPublishedOrAudited(): void
    {
        $h = Harness::make(Column::make()->children([
            Button::make('Hidden')->inert(true)->onPressed(static function (): void {
            }),
            Button::make('')->inert(true)->onPressed(static function (): void {
            }),
        ]));

        self::assertSame([], $h->semantics()->nodes, 'inert 自身也不进语义树（A232）');
        self::assertSame([], $h->a11yAudit());
    }

    public function testFocusableWithoutSemanticsIsReported(): void
    {
        $h = Harness::make(Column::make()->children([
            BareFocusable::make(),
        ]));

        $audit = $h->a11yAudit();
        self::assertCount(1, $audit);
        self::assertSame(0, $audit[0]['id']);
        self::assertSame('', $audit[0]['role']);
        self::assertSame('', $audit[0]['name']);
        self::assertSame('BareFocusable', $audit[0]['type']);
        self::assertGreaterThan(0, $audit[0]['element']);
    }

    public function testFocusablesWithoutSemanticsAreDistinctAndLoggedOnMount(): void
    {
        $log = \tempnam(\sys_get_temp_dir(), 'drift-a11y-');
        self::assertNotFalse($log);
        $previous = \ini_get('error_log');
        \ini_set('error_log', $log);
        try {
            $h = Harness::make(Column::make()->children([
                BareFocusable::make(),
                BareFocusable::make(),
            ]));
            $h->pump();
            $text = (string) \file_get_contents($log);
            $rows = $h->a11yAudit();
        } finally {
            \ini_set('error_log', $previous === false ? '' : $previous);
            @\unlink($log);
        }

        self::assertCount(2, $rows);
        self::assertNotSame($rows[0]['element'], $rows[1]['element'], '多个同类控件按实例区分');
        self::assertSame(2, \substr_count($text, '[a11y]'), '挂载收尾补审：首帧焦点链未建也要报');
        self::assertStringContainsString('type=BareFocusable', $text);
    }

    public function testDisabledOrInertFocusableIsNotReported(): void
    {
        $h = Harness::make(Column::make()->children([
            BareFocusable::make()->disabled(true),
            Column::make()->inert(true)->children([BareFocusable::make()]),
        ]));

        self::assertSame([], $h->a11yAudit());
    }

    public function testStructuralRoleWithoutNameIsNotReported(): void
    {
        $h = Harness::make(Column::make()->children([
            BareFocusable::make()->semantics(SemanticsRole::Scroll),
        ]));

        self::assertSame([], $h->a11yAudit());
    }

    public function testDebugWarningIsReportedOncePerStructure(): void
    {
        $log = \tempnam(\sys_get_temp_dir(), 'drift-a11y-');
        self::assertNotFalse($log);
        $previous = \ini_get('error_log');
        \ini_set('error_log', $log);
        try {
            $h = Harness::make(Column::make()->children([
                Button::make('')->onPressed(static function (): void {
                }),
            ]));
            $h->pump();
            $text = (string) \file_get_contents($log);
        } finally {
            \ini_set('error_log', $previous === false ? '' : $previous);
            @\unlink($log);
        }

        self::assertSame(1, \substr_count($text, '[a11y]'));
    }
}

/** @internal 可聚焦但未声明语义的最小控件（审计的「可聚焦无节点」形态） */
final class BareFocusable extends NullableChildRenderObjectWidget
{
    public static function make(): self
    {
        $self = new self();
        $self->markFocusable();

        return $self;
    }

    public function createRenderObject(BuildContext $context): RenderBox
    {
        return new RenderProxy();
    }
}
