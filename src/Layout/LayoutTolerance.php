<?php
declare(strict_types=1);

namespace Drift\Layout;

use Drift\Errors;

/**
 * 窗口帧的布局宽容：空间不够时裁剪、留痕，不中止进程。
 *
 * 客户区是用户的，用户把窗口拖小是合法状态，"装不下"是呈现问题，不是编程错误。
 * 严格性按"这一层有没有窗口"分界：纯布局（`RenderBox::layout()`）仍中止，测试与
 * golden 走这一侧，所以写错布局照样红；只有窗口帧（`Application::frame()`）裁剪。
 *
 * 每次裁剪调 {@see clipped()} 留一条 DIAGNOSTIC，同类只报一次（否则拖动时每像素一条
 * 会刷满日志）。
 *
 * @internal 只由 `Application` 的两个帧入口在 try/finally 里翻转
 */
final class LayoutTolerance
{
    /**
     * 当前这次布局的可用空间是否来自**窗口客户区**。
     *
     * `true` ⇒ `RenderFlex` / `RenderDock` 的 `Overflow::Report` 与 `RenderBox`
     * 的 C6 校验一律降级为裁剪（并留一条 diagnostic）。
     *
     * ★ 为什么是进程级静态开关而不是参数：`RenderBox::layout()` 是全树入口，
     *   参数要逐层透传（每个容器的每个子盒），而校验点在最内层；调用链上没有任何
     *   一处天然持有"这是不是窗口帧"。`Errors` 本身就是进程级语义，这里同构。
     */
    public static bool $windowDriven = false;

    /**
     * 尺寸比较的浮点容差（百分之一像素）。
     *
     * 等分 N 份再求和会累积误差（7 列等分 344px 得 `344.00000000000006`），裸 `>`
     * 会把它误判成溢出；真溢出（≥ 0.5px）不受影响。
     */
    public const float EPSILON = 0.01;

    /** @var array<string, true> 已留痕的裁剪（键 = 触发者类名） */
    private static array $noted = [];

    /**
     * 在"窗口帧"语义下跑一段布局（**唯一**的置位入口）。
     *
     * @template T
     *
     * @param \Closure():T $layout
     *
     * @return T
     */
    public static function withinWindow(\Closure $layout): mixed
    {
        $previous = self::$windowDriven;
        self::$windowDriven = true;

        try {
            return $layout();
        } finally {
            self::$windowDriven = $previous;
        }
    }

    /**
     * 记一次"因窗口太小而裁剪"。
     *
     * @param string $scope 触发者（类名）
     * @param string $message 人话：**发生了什么 / 这不是崩溃 / 怎么恢复 / 若想换行该怎么改**
     */
    public static function clipped(string $scope, string $message): void
    {
        self::noted($scope, $message, "\n（同一处裁剪只报告一次，避免拖动时每像素一条把日志刷满）");
    }

    /**
     * 记一条"同一处只报一次"的布局诊断（不限窗口裁剪）。
     *
     * 去重键是"类名 + 消息"：只按类名会把第一处之后同类的其余情形全吞掉。
     * 同一处每帧消息逐字相同 ⇒ 仍只报一次，拖动不刷屏。
     *
     * @param string $tail 附在消息末尾的口径说明（裁剪与塌陷的说明不同，别互相借用）
     */
    public static function noted(string $scope, string $message, string $tail = ''): void
    {
        $key = $scope . "\0" . $message;
        if (isset(self::$noted[$key])) {
            return;
        }

        self::$noted[$key] = true;

        Errors::report($message . $tail, Errors::DIAGNOSTIC);
    }

    /** @internal 测试清场（每条用例都要从"没报过"开始，否则第二条恒真） */
    public static function reset(): void
    {
        self::$noted = [];
        self::$windowDriven = false;
    }
}
