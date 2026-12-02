<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Semantics;

use Drift\Dev\Smoke\App\SemShiftApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;

/**
 * 语义节点 id（平台动作的寻址方式）。
 *
 * ★ 为什么是 id 而不是下标：平台侧 provider 在**构造那一刻**记下节点标识，读屏可以
 *   把它攥在手里跨很多次推送再 `Invoke()`。下标会随增删漂移，那时点的是**别的**
 *   控件；id 是节点自己的身份（`Element::$semanticsId`，单调、不复用），找不到就拒。
 * ★ 前提是控件带 `Key`：Element 身份 = (类型, Key, 位置)，不带 Key 时插入会让兄弟
 *   位置整体挪一格、旧 Element 被贴上另一个标签 —— 那时"同一个控件"在框架里不
 *   存在（见夹具注释）。本文件判的是"带 Key 时 id 正确"。
 */
final class SemanticsNodeIdTest extends SmokeTestCase
{
    /** 结构变（前面插两个）⇒ 原有节点的 id 不变，而它们的下标都变了 */
    public function testIdSurvivesInsertionBeforeIt(): void
    {
        $app = new SemShiftApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));
        [$idsBefore, $atBefore] = $this->nodesOf($app);

        $app->host?->setExtra(true);
        $app->frame(16.0, BoxConstraints::tight(new Size(320.0, 240.0)));
        [$idsAfter, $atAfter] = $this->nodesOf($app);

        check(
            '语义 id · 前面插两个节点 ⇒ 原有节点的 id 不变（下标整体挪两格）',
            $atBefore['确定'] === 1
                && $atAfter['确定'] === 3
                && $idsAfter['取消'] === $idsBefore['取消']
                && $idsAfter['确定'] === $idsBefore['确定']
                && $idsAfter['插队甲'] > 0,
            'at=' . json_encode($atBefore) . '->' . json_encode($atAfter)
                . ' id=' . json_encode($idsBefore) . '->' . json_encode($idsAfter),
        );
    }

    /** 下标漂移之后，按旧 id 激活仍命中**原来那个**控件 */
    public function testInvokeByIdHitsTheOriginalControl(): void
    {
        $app = new SemShiftApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));
        [$idsBefore] = $this->nodesOf($app);

        $app->host?->setExtra(true);
        $app->frame(16.0, BoxConstraints::tight(new Size(320.0, 240.0)));
        [, $atAfter] = $this->nodesOf($app);

        $ok = $app->invokeSemanticsNode($idsBefore['确定']);

        // ★ 四条一起看：真的激活了、激活的是「确定」、下标**确实**挪过（少了这条，
        //   "下标没变"的实现也能绿）、而且 id 与下标**不相等**（少了这条，
        //   "把 id 当下标用"的实现会蒙对 —— 首轮发号是 1,2,3，插两个之后才对不上）。
        check(
            '语义 id · 下标 1→3 之后按旧 id 激活 ⇒ 仍命中「确定」（不是邻居）',
            $ok === true
                && $app->host?->pressed === ['ok']
                && $atAfter['确定'] === 3
                && $idsBefore['确定'] !== 3,
            'ok=' . var_export($ok, true) . ' pressed=' . json_encode($app->host?->pressed)
                . ' id=' . $idsBefore['确定'] . ' at=' . json_encode($atAfter),
        );
    }

    /** 不存在的 id ⇒ 拒绝，且不退回"按下标猜一个近的" */
    public function testUnknownIdIsRefused(): void
    {
        $app = new SemShiftApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));
        [$ids] = $this->nodesOf($app);

        $far = $app->invokeSemanticsNode($ids['确定'] + 1000);
        $zero = $app->invokeSemanticsNode(0);

        check(
            '语义 id · 不存在的 id / 0 ⇒ false 且什么都没激活（不退回下标解析）',
            $far === false && $zero === false && $app->host?->pressed === [],
            'far=' . var_export($far, true) . ' zero=' . var_export($zero, true)
                . ' pressed=' . json_encode($app->host?->pressed),
        );
    }

    /**
     * 卸载再插回 ⇒ 拿**新** id，且比旧的大。
     *
     * ★ 这条钉"单调、不复用"：旧 id 还留在读屏手里，复用它就是"点到了新控件"。
     *   用 `spl_object_id` 当 id 会在这里红（地址被回收再分配，号既不新也不单调）。
     */
    public function testRetiredIdIsNotReused(): void
    {
        $app = new SemShiftApplication();
        $app->attach(new SurfaceProbe(), BoxConstraints::tight(new Size(320.0, 240.0)));
        $c = BoxConstraints::tight(new Size(320.0, 240.0));

        $app->host?->setExtra(true);
        $app->frame(16.0, $c);
        [$first] = $this->nodesOf($app);

        $app->host?->setExtra(false);
        $app->frame(32.0, $c);
        $app->host?->setExtra(true);
        $app->frame(48.0, $c);
        [$second] = $this->nodesOf($app);

        check(
            '语义 id · 卸载再插回 ⇒ 新节点拿新 id（单调，不复用）',
            $first['插队甲'] > 0 && $second['插队甲'] > $first['插队甲'],
            'id=' . $first['插队甲'] . ' -> ' . $second['插队甲'],
        );
    }

    /**
     * @return array{0: array<string, int>, 1: array<string, int>} 名字 ⇒ id / 名字 ⇒ 前序下标
     */
    private function nodesOf(SemShiftApplication $app): array
    {
        $ids = [];
        $at = [];
        foreach ($app->semanticsTree()->nodes as $i => $node) {
            $ids[$node->name] = $node->id;
            $at[$node->name] = $i;
        }

        return [$ids, $at];
    }
}
