<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Verify;

/**
 * V2 验证计划的**唯一事实源**：层 → step（一条判据通道）。
 *
 * ★ 为什么住 `tests/` 不住 `tools/`：runner 与清单是验证产品本身（对标 Flutter
 *   的 `dev/bots`），S4 删的是 V1 编排层 / 元判据 / 归档，不是 `tools/` 整体。
 * ★ S4 裁决（重编排不重判据）：V2 的判据**实现**继续住 `tools/`（Lint 规则、
 *   Smoke 夹具、静态对账、真机探针），本文件只声明命令，不复制 V1 编排层的逻辑；
 *   V1 的组内自证由题库取代。
 *
 * ★ 重编排不重判据：这里没有元判据递归 —— 不给每条判据配 `--selftest`，
 *   判据有没有牙由 `tests/Contracts/run-corpus.php` 的缺陷题库统一回答。
 *   `run-corpus.php --suite=v2` 直接读这份表生成通道集合，不会出现第二份清单。
 *   ★ 唯一例外是 `lintrules`：题库只覆盖 5 条静态缺陷，43 条 lint 规则的牙只能由
 *     规则集自测回答 —— 它不是元判据，是"判据的回归测试"，与 PHPUnit 同类。
 *
 * ★ 四层：
 *   static   —— 语言级静态检查 + 集合封闭（编译器没有的能力）
 *   behavior —— PHPUnit / golden / smoke，按 `tests/Unit|Feature/*` 目录分片
 *   device   —— AOT 构建，人工触发，绝不进日常闸门
 *   corpus   —— 缺陷题库对照（独立量具，见 `bin/drift verify --layer=corpus`）
 *
 * ★ tier 有序：fast ⊂ pr ⊂ full；manual 只随 --device。
 *   文档检查已按 §8.1 显式退役，V2 里**没有** `docref` / `apidoc` 的位置。
 */
final class VerifyPlan
{
    /** @var list<string> --list 的层顺序 */
    public const LAYERS = ['static', 'behavior', 'device'];

    /** @var list<string> 由低到高；pr 是 PR 行为门，full 留给手动/发版 */
    public const TIERS = ['fast', 'pr', 'full', 'manual'];

    public static function tierRank(string $tier): int
    {
        $rank = array_search($tier, self::TIERS, true);
        return $rank === false ? 0 : $rank;
    }

    /**
     * @return array<string, array{
     *     id: string,
     *     layer: string,
     *     tier: string,
     *     class: string,
     *     label: string,
     *     command: list<string>
     * }>
     */
    public static function steps(string $root, string $app = 'hello'): array
    {
        $php = PHP_BINARY;
        // 与 `bin/drift probe` 同一个开关：找不到 python 时设 DRIFT_PYTHON。
        // 这里不探测可用性 —— 探针自己会以 2 收场（没测到），不在这里提前判死。
        $python = (string) (\getenv('DRIFT_PYTHON') ?: 'python');

        return [
            'lint' => [
                'id'      => 'lint',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => 'lint 规则集（含 S4 迁入的 project-name；条数看 tools/lint.php --list）',
                'command' => [$php, $root . '/tools/lint.php'],
            ],
            // 规则集的回归测试：全仓 lint 证明"当前代码干净"，这一条证明"规则真能咬"。
            // ★ 从前它只活在 `php tools/lint.php --selftest` 这句手敲命令里 —— CI 不跑、
            //   `verify` 不跑，等于判据的牙没人回答。
            'lintrules' => [
                'id'      => 'lintrules',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => 'lint 规则集自测：每条规则都有「该响」夹具（注册表 / 期望表 / 产出三向对账）',
                'command' => [$php, $root . '/tools/lint.php', '--selftest'],
            ],
            // @api 是**承诺**，承诺得可验证。基线记的是符号 => 签名，任何差异
            // （含新增）都要显式跑 `--api-snapshot` 更新 —— 从前只有一份 markdown
            // 靠人读，"改了什么会破坏别人"没有机器回答（A208）。
            'apiface' => [
                'id'      => 'apiface',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => '@api 面与基线一致（符号 => 签名；破坏性变更须更新基线并记 CHANGELOG Breaking）',
                'command' => [$php, $root . '/tools/lint.php', '--api-check'],
            ],
            // 生成页是签进仓库的产物：与 `@api` 面同源渲染，改标注 / docblock 后不刷新
            // 就过期。判据只在 `tools/api-doc.php --check`（生成与比对同一份生成器）。
            'apidoc' => [
                'id'      => 'apidoc',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => '生成式 API 参考与源码一致（docs/reference/api/*.md 过期须跑 php tools/api-doc.php --write）',
                'command' => [$php, $root . '/tools/api-doc.php', '--check'],
            ],
            'workflows' => [
                'id'      => 'workflows',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                // 与 verify.yml 同一份脚本：不进计划就只能靠 CI 发现漂移（A28 删类时红过一次）。
                'label'   => 'CI workflow 结构判据（与 verify.yml 同一份脚本）',
                'command' => [$php, $root . '/.github/scripts/assert-workflows.php'],
            ],
            // 静态守门器也走清单：从前这两条直接写在 verify.yml 的独立 step 里，
            // `verify --list` 看不到、fast 档不跑、缺陷题库也不生成通道（它读本表）。
            // 判据实现住 tools/，这里只登记入口 —— 与 S4「重编排不重判据」同口径。
            'debugscope' => [
                'id'      => 'debugscope',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => '调试面物理边界（src/Debug 驻留面 + devtools 编译隔离）',
                'command' => [$php, $root . '/tools/check-debug-scope.php'],
            ],
            'webroutes' => [
                'id'      => 'webroutes',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => 'Web 调试页前后端清单对账（路由 / asset / id）',
                'command' => [$php, $root . '/tools/check-web-routes.php'],
            ],
            'i18n' => [
                'id'      => 'i18n',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => '内置文案对账（键双向 / 占位符逐名 / 家族连续）',
                'command' => [$php, $root . '/tools/i18n.php'],
            ],
            'sceneset' => [
                'id'      => 'sceneset',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'set',
                'label'   => '场景集合三向封闭',
                'command' => [$php, $root . '/tools/scene-set-check.php', '--json'],
            ],
            // ── S4：V1 tooling 组的 5 对静态对账，主判据提升为 V2 static step ──
            //   ★ 组内 `--selftest`（变异自证）不搬：V2 的判据可信度只由题库回答，
            //     不再给每条判据配一个自证（设计稿 §5）。脚本本身一行未改。
            'abi' => [
                'id'      => 'abi',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => 'ABI 契约静态对账',
                'command' => [$php, $root . '/tools/abi-check.php'],
            ],
            'cppbridge' => [
                'id'      => 'cppbridge',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => 'C++ 桥接结构对账',
                'command' => [$php, $root . '/tools/cpp-bridge-check.php'],
            ],
            'dxdiag' => [
                'id'      => 'dxdiag',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => 'DX 退化判据对账',
                'command' => [$php, $root . '/tools/diagnostic-check.php'],
            ],
            'errshape' => [
                'id'      => 'errshape',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => '错误码贯通接线',
                'command' => [$php, $root . '/tools/error-shape-check.php'],
            ],
            'version' => [
                'id'      => 'version',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => '版本真相源一致性',
                'command' => [$php, $root . '/tools/version.php', '--check'],
            ],
            'genversion' => [
                'id'      => 'genversion',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => '版本派生副本接线',
                'command' => [$php, $root . '/tools/gen-version.php', '--check'],
            ],
            'devshell' => [
                'id'      => 'devshell',
                'layer'   => 'static',
                'tier'    => 'fast',
                'class'   => 'static',
                'label'   => '开发态壳红线（src/ 不进 sources）',
                'command' => [$php, $root . '/tools/drift-dev.php', '--selftest'],
            ],
            'theme' => [
                'id'      => 'theme',
                'layer'   => 'behavior',
                'tier'    => 'fast',
                'class'   => 'behavior',
                'label'   => '语义 token 有真实消费者（feature 切片）',
                'command' => [...self::phpunitBase($root), $root . '/tests/Feature/Table/ThemeMetricTest.php'],
            ],
            // 机器无关量软门：idle 零工作、固定合成树结构规模、src/cpp-src 体积代理。
            // 墙钟帧时跨机器 / 跨 AOT 波动大，只在 tools/Bench 观测，不进本门；
            // 真实 AOT 包体字节由 tools/ci/aot-package-files.php 在 CI 打包段守。
            'budget' => [
                'id'      => 'budget',
                'layer'   => 'behavior',
                'tier'    => 'fast',
                'class'   => 'budget',
                'label'   => '性能与包体预算门（机器无关量：idle 零工作 / 结构规模 / 源码体积；墙钟只观测）',
                'command' => [$php, $root . '/tools/ci/budget-gate.php', '--check'],
            ],
            'ir' => [
                'id'      => 'ir',
                'layer'   => 'behavior',
                'tier'    => 'fast',
                'class'   => 'ir',
                'label'   => 'IR 快照（绘制命令流结构，锚点从像素上移）',
                'command' => [$php, $root . '/tests/Verify/ir-snapshot.php'],
            ],
            'unit' => [
                'id'      => 'unit',
                'layer'   => 'behavior',
                'tier'    => 'fast',
                'class'   => 'unit',
                'label'   => 'PHPUnit unit 全量',
                'command' => [...self::phpunitBase($root), '--testsuite=unit'],
            ],
            'feature' => [
                'id'      => 'feature',
                'layer'   => 'behavior',
                'tier'    => 'pr',
                'class'   => 'behavior',
                'label'   => 'PHPUnit feature 全量（最贵，也最不可替代）',
                'command' => [...self::phpunitBase($root), '--testsuite=feature'],
            ],
            // 整页像素基线。★ 从 `full` 升到 `pr`（2026-12-13）：这笔曾在
            //   `full` 里红了 4 天没人看见——`65712496` 有意改了 Card 的边框/圆角
            //   口径、`bf0d4496` 改了骨架，两笔都只跑了 fast/pr，于是 35 页里 5 页
            //   的基线一路过期到下一轮才被发现。**"只有发版才跑"的判据等于没有
            //   判据**：它的失效形态是"没人知道它红了"，不是"它没红"。
            //   成本实测约 10s（35 页无头出图），低于 `feature` 全量（2min），进 pr 值。
            'pages' => [
                'id'      => 'pages',
                'layer'   => 'behavior',
                'tier'    => 'pr',
                'class'   => 'pixel',
                'label'   => '整页像素基线（逐页独立把 RGBA 算出来，逐字节比）',
                'command' => [$php, $root . '/tools/golden-raster.php', '--check', '--pages', '--json'],
            ],
            'smoke' => [
                'id'      => 'smoke',
                'layer'   => 'behavior',
                'tier'    => 'pr',
                'class'   => 'behavior',
                'label'   => '行为 smoke（渲染 / 布局 / 输入 / 异步）',
                'command' => [$php, $root . '/tools/smoke.php'],
            ],
            // 重开判据：不比对基线，只要求"三次重开得到同一份因果与结构"。
            // 它咬的是跨会话残留（单例没清、静态缓存跨页漂），不是像素或数值阈值。
            'reopen' => [
                'id'      => 'reopen',
                'layer'   => 'behavior',
                'tier'    => 'full',
                'class'   => 'behavior',
                'label'   => '重开同一页三次：因果 / 结构 / 录下的脚本逐值相同（--assert）',
                'command' => [$php, $root . '/devtools/bin/debug-loop.php', '--page=table', '--runs=3', '--assert'],
            ],
            'aot' => [
                'id'      => 'aot',
                'layer'   => 'device',
                'tier'    => 'manual',
                'class'   => 'aot',
                'label'   => 'AOT 真机构建（需 MSVC + SDK；真机探针走 bin/drift probe）',
                'command' => [$php, $root . '/tools/drift-build.php', $app, '--full'],
            ],
            // 真窗口五判据走 **dev 壳**（改 PHP 不用重编译）：这一档补的是
            // "AOT 才暴露、解释器看不见"的那一层（DPI 感知 / shutdown 崩溃 / 首帧空白），
            // 成本从 200s 构建降到启动一次。
            // ★ 用 `--dev` 不用 `--dev-runner`：后者会重拼 PATH（把 typephp-windows-x64
            //   的运行时排到系统 PHP 前面），本机实测壳加载到错版本 DLL 后秒退。
            // 无 dev.exe / 无桌面 ⇒ 判据返回 2（没测到），不是红。
            'window' => [
                'id'      => 'window',
                'layer'   => 'device',
                'tier'    => 'manual',
                'class'   => 'aot',
                'label'   => '真机窗口五判据（dev 壳，改 PHP 不用重编译）',
                'command' => [$python, $root . '/tools/probe-window.py', $app, '--dev'],
            ],
            // ── S4：需 MSVC / WIC 或较贵的判据挂 device/manual，绝不进日常闸门 ──
            'sym' => [
                'id'      => 'sym',
                'layer'   => 'device',
                'tier'    => 'manual',
                'class'   => 'device',
                'label'   => '崩溃符号翻译（合成 map 自证）',
                'command' => [$php, $root . '/tools/rva2sym.php', '--selftest'],
            ],
            'crashctx' => [
                'id'      => 'crashctx',
                'layer'   => 'device',
                'tier'    => 'manual',
                'class'   => 'device',
                'label'   => '原生崩溃日志附上 PHP 黑匣子 sidecar',
                'command' => [$php, $root . '/tools/crash-context-selftest/run.php'],
            ],
            'decode' => [
                'id'      => 'decode',
                'layer'   => 'device',
                'tier'    => 'manual',
                'class'   => 'device',
                'label'   => '图片通道序（WIC 缩放器不认 RGBA）',
                'command' => [$php, $root . '/tools/decode-selftest/run.php'],
            ],
            'bridge' => [
                'id'      => 'bridge',
                'layer'   => 'device',
                'tier'    => 'manual',
                'class'   => 'device',
                'label'   => 'Skia / 文本桥并发绘制（多线程像素与整形输出一致）',
                'command' => [$php, $root . '/tools/skia-bridge-selftest/run.php'],
            ],
            // ★ 原 `m2`（M2 conformance，W1–W8）已退役（2026-12-04）：静态那半场
            //   （W1–W3）迁进 `lint` 的三条规则 —— 从 manual 提到 **fast**；
            //   运行时那半场（W4–W8）迁进 `smoke` —— 从 manual 提到 **pr**。
            //   判据的形状决定归属，它不该是一个挂在 device 档的独立 runner。
        ];

    }

    /**
     * 分片 = `tests/Unit/*` 与 `tests/Feature/*` 的一级子目录，只用于增量选跑。
     *
     * ★ 分片结果**不能当验收报告**（与 `--defect` / `--probe` 裁剪同红线）：
     *   `--shard` 只回答「我改的这块还绿吗」，覆盖率由 `--full` + corpus 回答。
     *
     * @return array<string, array{
     *     id: string,
     *     layer: string,
     *     tier: string,
     *     class: string,
     *     label: string,
     *     command: list<string>
     * }>
     */
    public static function shards(string $root): array
    {
        $out = [];
        foreach (['unit' => 'tests/Unit', 'feature' => 'tests/Feature'] as $kind => $rel) {
            foreach (glob($root . '/' . $rel . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $name = basename($dir);
                $id   = $kind . ':' . $name;
                $out[$id] = [
                    'id'      => $id,
                    'layer'   => 'behavior',
                    'tier'    => $kind === 'feature' ? 'pr' : 'fast',
                    'class'   => 'behavior',
                    'label'   => '分片 ' . $rel . '/' . $name,
                    'command' => [...self::phpunitBase($root), $dir],
                ];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function phpunitBase(string $root): array
    {
        return [
            PHP_BINARY,
            $root . '/vendor/bin/phpunit',
            '-c', $root . '/phpunit.xml',
            '--no-coverage',
            '--do-not-cache-result',
        ];
    }
}
