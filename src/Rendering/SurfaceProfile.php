<?php
declare(strict_types=1);

namespace Drift\Rendering;

/**
 * 段计时账本：帧段（`Frame::run()` 记 `settle` / `layout` / `beginFrame` / `paint` /
 * `present`）与壳的泵段都写这里；绘制原语另走 `$ops`。
 *
 * ★ **两个桶，别混**：`$ns` 只收 `FrameStage` 常量（帧循环的段），`$ops` 只收
 *   绘制原语（`op:*`，落在 `paint` 段**内部**）。混桶的后果见 `$ops` 注释。
 *
 * ★ **默认关闭，零开销**：`$on` 为 false 时各调用点只做一次静态 bool 读
 *   （AOT 下是一次全局读 + 分支），不取时钟、不写数组。
 *
 * ★ 放 `Rendering` 不放 `App`：`Platform` 侧与 `Frame` 都要写它，放 `App` 会让
 *   `Platform/Win32/*` 反向依赖 `App`。`beginFrame` / `present` 由 `Frame` 在调用
 *   表面首尾帧处计时并从 `paint` 扣除（`CanvasSurface` 不知道自己被谁包着）。
 * ★ 用途：M3 的分母（settle + layout + paint）不含 present，而真机上一帧的大头
 *   可能就在这里 —— 先知道 present 占比，才能判断该不该拆布局。
 *
 * @api platform 量具入口（`dev/bench` 的 M4 用它）
 */
final class SurfaceProfile
{
    /** 打开后各表面实现开始采样 */
    public static bool $on = false;

    /** @var array<string, int> 段名 → 累计纳秒 */
    public static array $ns = [];

    /** @var array<string, int> 段名 → 调用次数 */
    public static array $calls = [];

    /**
     * **绘制原语**的累计纳秒（`op:*` 段名，由 `Canvas` 实现喂）。
     *
     * ★★ 必须与 `$ns` **分开两个桶**，不能混：`$ns` 的键是 `FrameStage` 常量，
     *   而 op 的时间**落在 `paint` 段内部** —— 混进去就有两处会静默错：
     *   ① `FrameRecord::unattributedMs()` 把 `$ns` 全加起来减帧成本，op 被算两遍
     *      ⇒ 段外恒 `max(0, …)` 归零，"段外"这一行从调试报告里消失；
     *   ② 调试链的耗时表会把 `op:shape` 与 `layout` 并列，读的人以为它们是同级段。
     *   两者都不是崩溃，是**账目看起来合理但错**（最难查的那种）。
     */
    public static array $ops = [];

    /** @var array<string, int> 绘制原语 → 调用次数 */
    public static array $opCalls = [];

    /**
     * **绘制原语**累计覆盖的像素面积（只对像素类 op 记：shape / image / glyph / shadow）。
     *
     * ★ 为什么必须与耗时一起看：`op:shape 6.9µs/次` 混着全窗背景（百万像素）与
     *   16px 图标（几百像素），按次比较没有意义；除以面积才知道"每个像素多少钱"。
     * ★ 单位是**设备像素**（已乘 dpr，与真实光栅工作量同量纲）：dpr≠1 时同一笔面积
     *   是逻辑面积的 dpr² 倍，跨 dpr 比 `ms/Mpx` 需先按 dpr² 归一。
     * ★ `op:clip` / `op:layer` 不是像素操作 ⇒ 不进这个桶（面积恒 0 会让平均值失真）。
     *
     * @var array<string, int>
     */
    public static array $opArea = [];

    public static function add(string $key, int $elapsedNs): void
    {
        self::$ns[$key] = (self::$ns[$key] ?? 0) + $elapsedNs;
        self::$calls[$key] = (self::$calls[$key] ?? 0) + 1;
    }

    /**
     * 记一笔绘制原语耗时（`op:*`）。与 {@see self::add()} 分开两个桶，理由见 `$ops`。
     *
     * ★ 键名不带 `op:` 前缀也认，但调用方统一带 —— 量具里 `op:` 是"这不是帧段"的记号。
     * ★ `$area` 是这一笔覆盖的**设备像素**数（已乘 dpr，设备几何直接相乘）：只有像素类 op 传，
     *   诊断时要看的是"每百万像素多少钱"，不是"每次多少钱"。
     */
    public static function addOp(string $key, int $elapsedNs, int $area = 0): void
    {
        self::$ops[$key] = (self::$ops[$key] ?? 0) + $elapsedNs;
        self::$opCalls[$key] = (self::$opCalls[$key] ?? 0) + 1;
        if ($area > 0) {
            self::$opArea[$key] = (self::$opArea[$key] ?? 0) + $area;
        }
    }

    /**
     * 把一段代码**包起来计时并记账** —— 本仓唯一的"计一段"入口。
     *
     * ★ "取时钟 / 减时钟 / 写账"收成一处：段名要往 trace 与计时两个出口记，
     *   两处手写会漂（有 trace 没计时 ⇒ 成本算进「未归属」，且没有检查会红）。
     * ★ `try/finally`：抛异常的那一段也花了时间，漏记会让帧末差值对不上。
     *
     * @param string $stage `FrameStage` 的常量之一
     * @return mixed `$body` 的返回值（帧循环里有用：`tickAnimations()` 的"还有动画吗"）
     */
    public static function time(string $stage, \Closure $body): mixed
    {
        if (!self::$on) {
            return $body();
        }

        $t = \hrtime(true);
        try {
            return $body();
        } finally {
            self::add($stage, \hrtime(true) - $t);
        }
    }

    public static function reset(): void
    {
        self::$ns = [];
        self::$calls = [];
        self::$ops = [];
        self::$opCalls = [];
        self::$opArea = [];
    }

    /**
     * 段名 → 每次调用**平均**纳秒（累计 / 次数）。
     *
     * 是平均不是中位（`$total / $calls`）；中位对长尾更稳，但这里只用平均。
     *
     * @return array<string, int> 纳秒（不是 µs —— 换算见 {@see self::formatNs()}）
     */
    public static function perCall(): array
    {
        $out = [];
        foreach (self::$ns as $key => $total) {
            $n = self::$calls[$key] ?? 0;
            $out[$key] = $n > 0 ? (int) \round((float) $total / (float) $n) : 0;
        }

        return $out;
    }

    /**
     * 纳秒 → 人读单位。**全仓唯一的 ns→文本换算**。
     *
     * ★★ 为什么必须有它：`frame-tax-probe` 自己写过
     *   `round($v / 1000.0, 2) . 'ms'`，而 `$v` 是**纳秒** ⇒ 每个分段被印成真值的
     *   **1000 倍**：`anim=972.92ms` 其实是 `972.92µs`。于是同一段输出里
     *   "稳态帧 985.7µs / anim 段 972.92ms" 自相矛盾，**却没人发现** —— 而
     *   "该不该做 M5"正是拿这张表判的（差三个数量级）。
     *   ⇒ 换算收成一处，与 `Scale::deviceX()` 同一条纪律（同一件事写两遍必然漂移）；
     *     并配 {@see self::selfTest()} 让契约自己证一次（`probe_pixels.px()` 的教训：
     *     共享件迁移后必须自带契约自检）。
     */
    public static function formatNs(int $ns): string
    {
        if ($ns < 1000) {
            return $ns . 'ns';
        }
        if ($ns < 1000000) {
            return \round($ns / 1000.0, 2) . 'µs';
        }

        return \round($ns / 1000000.0, 2) . 'ms';
    }

    /**
     * **量具契约自检**：本类只有两条语义，两条都要能被证伪。
     *
     * ① 单位：三档边界逐位对上（把除数写错 1000 倍，这里立刻红）；
     * ② 聚合：`perCall()` 是**平均**（同一段两次 2µs 与一次 4µs 不可区分，
     *    但"两次 2µs"必须给 2µs 而不是 4µs —— 后者是"累计"冒充"每次"）。
     *
     * ★ 不污染现场：跑前快照、跑后还原（调用方可能正拿着自己的采样）。
     *
     * @return list<string> 失败项（空数组 = 通过）
     */
    public static function selfTest(): array
    {
        $fail = [];

        $units = [
            [0, '0ns'],
            [999, '999ns'],
            [1000, '1µs'],
            [1500, '1.5µs'],
            [972920, '972.92µs'],
            [1000000, '1ms'],
            [1500000, '1.5ms'],
        ];
        foreach ($units as [$ns, $want]) {
            $got = self::formatNs($ns);
            if ($got !== $want) {
                $fail[] = \sprintf('单位：formatNs(%d) = "%s"，期望 "%s"', $ns, $got, $want);
            }
        }

        $ns0 = self::$ns;
        $calls0 = self::$calls;
        $ops0 = self::$ops;
        $opCalls0 = self::$opCalls;
        self::reset();
        self::add('probe', 2000);
        self::add('probe', 2000);
        $per = self::perCall();
        // ★ 变量名必须与上面那个 `$got` 分开：AOT 的类型推断是
        //   **方法内单一定型**的，同一个 `$got` 先被赋 `string`（`formatNs` 的返回）
        //   再被赋 `int` ⇒ `Cannot re-assign $got from php::Int to php::Str`。
        //   与 `MEMORY` 里"`foreach` key 复用已定型变量"是同一条坑的另一种形态。
        $gotInt = (int) ($per['probe'] ?? -1);
        if ($gotInt !== 2000) {
            $fail[] = \sprintf(
                '聚合：两次 2000ns 的 perCall 应是 2000（平均），实得 %d —— 累计冒充了"每次"',
                $gotInt,
            );
        }

        // ③ 两个桶互不串门：`op:*` 混进段账会让 `FrameRecord::unattributedMs()` 把
        //   paint 内部耗时算两遍 ⇒ 段外恒归零（静默错账，不是崩溃）。
        self::addOp('op:probe', 500);
        $leaked = (int) (self::$calls['op:probe'] ?? 0);
        if ($leaked !== 0) {
            $fail[] = \sprintf(
                '分桶：addOp 写进了段账（%d 次）—— 调试链会把 paint 内部耗时再算一遍，段外恒归零',
                $leaked,
            );
        }
        $opCalls = (int) (self::$opCalls['op:probe'] ?? 0);
        if ($opCalls !== 1 || (int) (self::$ops['op:probe'] ?? 0) !== 500) {
            $fail[] = \sprintf('分桶：addOp 没记到 op 桶（次数 %d、耗时 %d）', $opCalls, (int) (self::$ops['op:probe'] ?? 0));
        }

        self::$ns = $ns0;
        self::$calls = $calls0;
        self::$ops = $ops0;
        self::$opCalls = $opCalls0;

        return $fail;
    }
}
