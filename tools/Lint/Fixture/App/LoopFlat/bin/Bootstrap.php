<?php
declare(strict_types=1);

/**
 * @internal lint 夹具：**手写消息循环**的组合根（`app-bootstrap-loop` 的"该响"一侧）。
 *
 * ★ 与 `Loop/bin/win32/Bootstrap.php` 同一份反例，只是路径是新形态
 *   `bin/Bootstrap.php`（A263 单份组合根）—— 证明路径正则对新旧两种形态都生效。
 *
 * ★ 不要"修好"这个文件：它是**反例**。真实组合根在 `apps/<name>/bin/Bootstrap.php`，
 *   它们都走 `WindowSet`。
 */

$platform = new \Drift\Platform\Win32\Win32Platform();
$handle = $platform->window()->createWindow('反例', 320, 240);
$app->attach($platform->surface($handle)?->surface(), $platform->screen($handle)->viewport());

while (true) {
    if ($platform->waitEvents(-1.0) === \Drift\Platform\WakeReason::Quit) {
        break;
    }

    // ← 少了 `$platform->pumpEvents();`：事件永远进不了 input() 队列
    $app->frame($platform->now(), $platform->screen($handle)->viewport());
}
