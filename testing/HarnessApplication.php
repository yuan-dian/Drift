<?php
declare(strict_types=1);

namespace Drift\Testing;

use Drift\App\Application;
use Drift\Widget\Widget;

/**
 * `Harness` 内部的应用壳：把一棵现成的控件树挂到真实 `Application` 链路上。
 *
 * 输入、焦点、浮层、手势、定时器与语义树都走与真窗同一条路径，不复制装配。
 *
 * @internal 只由 `Harness` 构造
 */
final class HarnessApplication extends Application
{
    public function __construct(private readonly Widget $tree)
    {
        parent::__construct();
    }

    public function buildRoot(): Widget
    {
        return $this->tree;
    }
}
