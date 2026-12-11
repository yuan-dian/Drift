<?php
declare(strict_types=1);

namespace Probe\AotNullsafe {

/**
 * AOT 可空调用探针 —— 实测 `$this->可空字段?->m()` 会不会静默读成 null。
 *
 * ## 背景
 *
 * 旧口径（`docs/reference/aot-constraints.md` §六、`RenderBox` / `SemanticsSpec` 的注释、
 * 项目记忆）说这个形态在 AOT 下「按运行时类名查表读属性，读到 null 是静默的」，要求
 * 先取局部变量再判空。全仓因此有 83 处该形态被当成红线绕开。
 *
 * ## 判据
 *
 * 三种形状各跑「未设值 / 已设值」两态，`?->` 的结果必须与显式判空**逐值一致**：
 *
 * | 形状 | 未设值 | 已设值 |
 * |---|---|---|
 * | 同实例私有 | NULLSAFE-NULL | INNER-OK |
 * | 跨实例 private | CROSS-NULL | INNER-OK |
 * | 继承 protected | INHERITED-NULL | INNER-OK |
 *
 * 2026-12-11 实测（tpc `-m bin`）三行全对 ⇒ 旧禁令作废（A197）。
 * 探针红才恢复「先取局部变量再判空」；别把「探针没覆盖」当成「没问题」。
 *
 * 运行：`bash probes/aot_nullsafe/build.sh && ./aot_nullsafe_probe.exe`
 */
final class Inner
{
    public function value(): string
    {
        return 'INNER-OK';
    }
}

final class Holder
{
    private ?Inner $inner = null;

    public function set(Inner $i): void
    {
        $this->inner = $i;
    }

    public function viaNullsafe(): string
    {
        return $this->inner?->value() ?? 'NULLSAFE-NULL';
    }

    public function viaExplicit(): string
    {
        $i = $this->inner;
        if ($i === null) {
            return 'EXPLICIT-NULL';
        }

        return $i->value();
    }

    public static function peekOther(Holder $other): string
    {
        return $other->inner?->value() ?? 'CROSS-NULL';
    }

    public static function peekOtherExplicit(Holder $other): string
    {
        $i = $other->inner;
        if ($i === null) {
            return 'CROSS-EXPLICIT-NULL';
        }

        return $i->value();
    }
}

class BaseHolder
{
    protected ?Inner $inner = null;

    public function set(Inner $i): void
    {
        $this->inner = $i;
    }
}

class ChildHolder extends BaseHolder
{
    public function viaInherited(): string
    {
        return $this->inner?->value() ?? 'INHERITED-NULL';
    }

    public function viaInheritedExplicit(): string
    {
        $i = $this->inner;
        if ($i === null) {
            return 'INHERITED-EXPLICIT-NULL';
        }

        return $i->value();
    }
}

function runProbe(): void
{
    $h = new Holder();
    \printf("same  before: %s / %s\n", $h->viaNullsafe(), $h->viaExplicit());
    $h->set(new Inner());
    \printf("same  after : %s / %s\n", $h->viaNullsafe(), $h->viaExplicit());
    \printf("cross       : %s / %s\n", Holder::peekOther($h), Holder::peekOtherExplicit($h));

    $c = new ChildHolder();
    \printf("inh   before: %s / %s\n", $c->viaInherited(), $c->viaInheritedExplicit());
    $c->set(new Inner());
    \printf("inh   after : %s / %s\n", $c->viaInherited(), $c->viaInheritedExplicit());
}

}

namespace {

function main(): void
{
    \Probe\AotNullsafe\runProbe();
}

}
