#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * `debug-node` —— 节点卡：一个节点的八段事实（身份 / 几何 / 约束 / 因果 / 绘制 /
 * 网络 / 属性 / 源码），每段自报"有 / 空 / 未采集 / 出错"。
 *
 * 与网页节点卡读同一个查询（`nodeContext`），只是渲染不同 —— 两个出口给两套
 * 说法会让"同一个节点"在终端与浏览器上得出不同结论。
 *
 * 用法：
 *   php devtools/bin/debug-node.php --page=table --frames=1 --click=400,300 --node=2
 *   php devtools/bin/debug-node.php ... --node=2 --frame=3 --sections=geometry,source
 *   php devtools/bin/debug-node.php ... --node=2 --json
 *
 * 参数：
 *   --node=N       必填：节点 id
 *   --frame=N      省略 = 最后一帧；几何/绘制会回退到最近一次采样并标 `stale`
 *   --sections=a,b 只问这几段（默认全要）
 *   其余驱动参数同 debug-report
 *
 * @internal 未进 VerifyPlan
 */

require __DIR__ . '/../autoload.php';

use Drift\DevTools\Cli\SessionScope;
use Drift\DevTools\View\NodeCard;

SessionScope::open('node', $argv)->run(static function (SessionScope $scope): int {
    $args = $scope->args;
    $node = $args->int('node');
    if ($node <= 0) {
        \fwrite(\STDERR, "用法：debug-node --page=<路由id> --node=N [--frame=N] [--sections=a,b] [--json]\n");

        return 2;
    }

    $frame = $args->int('frame');

    // 0 表示"没点名帧"：传 0 会被 NodeContext 当成"没有帧"，而省略才是"最后一帧"。
    $answer = $scope->query('nodeContext', [
        'node' => $node,
        'frame' => $frame > 0 ? $frame : null,
        'sections' => $args->str('sections') ?? '',
    ]);
    $scope->emit($answer, NodeCard::lines(...));

    return 0;
});
