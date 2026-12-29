<?php
declare(strict_types=1);

/**
 * drift-lint 的量具双向自检（§20 纪律 1）。
 *
 * 每条规则都配一组夹具：既验"该响会响"（已知错误），也验"不该响不误响"
 * （已知正确）。没有这层的 lint 只能证明"跑了"，不能证明"测得准"。
 *
 * ★ 这条纪律现在由代码守着：期望表里缺一条、或写成空数组，都算"没验过"并报红 ——
 *   从前 `?? []` 会把"忘了配"与"确认过不该响"压成同一个 ok，规则加进来静默空转。
 *
 * @return bool 全部通过为 true
 */

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Linter;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rules\UiTextLiteral;

function drift_lint_selftest(string $root, Linter $linter): bool
{
    $fixtures = $root . '/tools/Lint/Fixture';
    // 夹具用隔离命名空间（A142），扫描时投影回它扮演的核心 FQN：
    // 物理 namespace `Drift\Dev\Lint\Fixture\Drift\Widget` ⇒ 量具看到 `Drift\Widget`。
    // 夹具根 composer.json 的 psr-4 目录（src/、apps/）是投影后的逻辑路径，不是物理目录；
    // 别去「修」它对上 Drift/、App/，否则 namespace-mismatch 夹具会失去射程。
    $project = Project::scan(
        $fixtures,
        [],
        ['Drift', 'App'],
        ['Drift\\Dev\\Lint\\Fixture\\' => ''],
        ['Drift/' => 'src/', 'App/' => 'apps/'],
    );
    $diagnostics = $linter->run($project);

    $actual = [];
    foreach ($diagnostics as $diagnostic) {
        $actual[$diagnostic->rule][] = $diagnostic->file . ':' . $diagnostic->severity;
    }

    // 每条规则的"已知错误"用例 —— 文件:严重度
    $expected = [
        // 输入得先是 PHP（2026-12-06）：夹具是一个**真的不解析**的文件 ——
        //   `SyntaxBad.php` 用箭头函数带 `use`，其余规则在空 token 上静默跳过。
        //   `SyntaxGood.php` 一条都不该响，钉住"合法箭头函数不误报"。
        'syntax' => [
            'src/Widget/SyntaxBad.php:' . Diagnostic::ERROR,
        ],
        // 2026-11-10 补两条（fail-closed + `Core` 入层）：
        //   ★ `src/Net/Rogue.php` 验「未登记段默认报红」—— 从前是静默跳过；
        //   ★ `src/Core/UsesWidget.php` 验「Core 不得反向拽 Widget」；
        //   ★ `src/Widget/UsesRogue.php` 验 to 侧同样 fail-closed —— 只守 from 侧的话，
        //     引用新段的那条路径会重新变成盲区；
        //   ★ `src/Widget/UsesCore.php` 一条都不该有 —— 它钉住「Widget 已放行 Core」，
        //     撤掉 ALLOWED 里那条放行，这条夹具与全仓 lint 都该立刻变红。
        'dependency-direction' => [
            'src/Geometry/Bad.php:' . Diagnostic::ERROR,
            'src/Widget/UsesTheme.php:' . Diagnostic::ERROR,
            'src/Widget/UsesCommands.php:' . Diagnostic::ERROR,
            'src/Core/UsesWidget.php:' . Diagnostic::ERROR,
            'src/Net/Rogue.php:' . Diagnostic::ERROR,
            'src/Widget/UsesRogue.php:' . Diagnostic::ERROR,
            // 子命名空间禁边：Widget→Skia 画布、App→Win32 实现都该响；
            // `Rendering/UsesSkiaGood.php` 一条都不该有（允许层内引用不误报）。
            'src/Widget/UsesSkia.php:' . Diagnostic::ERROR,
            'src/App/UsesWin32.php:' . Diagnostic::ERROR,
            // 跨 OS 互引仍响；同 OS 实现互引（UsesWin32Self.php）不该响。
            'src/Platform/Win32/UsesMacos.php:' . Diagnostic::ERROR,
        ],
        'internal-leak' => [
            'apps/Bad.php:' . Diagnostic::ERROR,
            'apps/Exempt.php:' . Diagnostic::WARN,
            // `WorkerProcess` 不是 @api（2026-11-22）：`app-worker-role` 认出常见写法，
            // 认不出的（别名 / 相对限定名）由这层兜。这条期望就是"第二层真的存在"。
            'apps/WorkerRoleBad.php:' . Diagnostic::ERROR,
            // 方法级（`07` §2.2 ②，W7 第 40 步）：三种可解析接收者各一条。
            // ★ `apps/MethodGood.php` 一条都不该有 —— 它验的是三件"看着像但不是"：
            //   调 @api 方法 / 调自己覆写的同名方法 / 接收者是 `foo()->m()`（不猜）。
            'apps/MethodBad.php:' . Diagnostic::WARN,
            'apps/MethodBad.php:' . Diagnostic::WARN,
            'apps/MethodBad.php:' . Diagnostic::WARN,
        ],
        // 物理在 `Geometry/`、namespace 却写 `Widget`：目录移动后漏改声明的样子。
        //   ★ 从前这里是 `[]`，而且不是"忘了配"：夹具 `composer.json` 的 psr-4 dir 写的是
        //     物理目录（`Drift/`），而 `path()` 是投影后的 `src/…` ⇒ `expectedNamespace()`
        //     恒为 null，这条规则在夹具世界里**根本没有射程**。dir 与投影对齐后才测得出来。
        'namespace-mismatch' => [
            'src/Geometry/NamespaceMismatchBad.php:' . Diagnostic::ERROR,
        ],
        // 2026-11-04 补夹具（此前一直是空数组 ⇒ 只验过"能报"，没验过"不误报"）。
        // 5 条 = `\Generator` 返回类型 1 + `yield` 2 + `eval` 1 + `getenv()` 1。
        // ★ `apps/NanoGood.php` 一条都不该有：它钉的是 `Fiber` 已解禁
        //   （属性类型 / `new` / 静态调用三处）+ `getenv` 作方法名不误报。
        'nano-hygiene' => [
            'apps/NanoBad.php:' . Diagnostic::ERROR,
            'apps/NanoBad.php:' . Diagnostic::ERROR,
            'apps/NanoBad.php:' . Diagnostic::ERROR,
            'apps/NanoBad.php:' . Diagnostic::ERROR,
            'apps/NanoBad.php:' . Diagnostic::ERROR,
        ],
        // 没人 use 的 trait：既是死代码，也让编译器为一个空文件白跑一遍。
        'orphan-trait' => [
            'src/Widget/OrphanTraitBad.php:' . Diagnostic::ERROR,
        ],
        // §16.6.3 第二批（2026-10-15 按优先级补）
        'dead-command' => [
            'apps/CommandFixture.php:' . Diagnostic::ERROR,
            'apps/CommandFixture.php:' . Diagnostic::ERROR,
        ],
        // 2 条 = 类体属性 1 + 构造器提升参数 1。
        // ★ 2026-11-12 补提升形态（+1）：`readBody()` 有意跳过方法体，提升参数在参数表里，
        //   从前整类看不见 ⇒ `__construct(private SessionSignal $s)` + `build()` 读它时静默假绿。
        // ★ 2026-11-24 收窄判据：射程从「Subject/Cell」收到「非 Readable 的 Subject」。
        //   原夹具的两条 "Marked" Good（`implements SubscribingWidget` 就不报）删了 ——
        //   那是个做不到的承诺，而 `Cell` 读点本来就由最近的 `StatefulElement` 采集。
        //   现在两条"不该响"各钉一条边界：`Readable` 过滤（删掉它这条就红）、
        //   `closureEnd()` 闭包跳过（跳过失效这条就红）。两条都做过变异验证。
        'dead-subscription' => [
            'src/Widget/DeadSubscriptionFixture.php:' . Diagnostic::ERROR,
            'src/Widget/DeadSubscriptionFixture.php:' . Diagnostic::ERROR,
        ],
        // 表格字段名拼写（2026-11-13 A②）：1 条孤立字面量 field('nmae')。
        //   ★ Good 侧四条证据通道各只由一条通道供证：make key / 行数据键 /
        //     $row[...] / const FIELDS；另有动态字段与同名私有方法两种"看着像但不是"。
        'dead-field' => [
            'apps/DeadFieldFixture.php:' . Diagnostic::ERROR,
        ],
        'stale-derived' => [
            'apps/CartStore.php:' . Diagnostic::ERROR,
        ],
        'alias-mutate' => [
            'apps/AliasChildrenFixture.php:' . Diagnostic::ERROR,
            'apps/AliasChildrenFixture.php:' . Diagnostic::ERROR,
        ],
        // §16.6.3 第三批（2026-10-15 按优先级补）
        'str-concat-loop' => [
            'apps/StrConcatFixture.php:' . Diagnostic::ERROR,
            'apps/StrConcatFixture.php:' . Diagnostic::ERROR,
        ],
        'nested-subscribe' => [
            'apps/NestedSubscribeFixture.php:' . Diagnostic::WARN,
            'apps/LazySubscribeFixture.php:' . Diagnostic::WARN,
        ],
        // 短名漏 use（G1）：`new` / `::` / `catch` / `instanceof` 四处同一个判据
        // ★ `ClassMissingUseBad.php` 三条：new / `::` / catch 各一条；
        //   `InstanceofBad.php` 一条：instanceof 恒 false。
        //   `ClassMissingUseGood.php` 一条都不该有 —— 它验的五件"看着像但不是"：
        //   use 过的新建与静态访问、全限定名、内建类 catch、`self::` 与变量左侧、匿名类。
        'class-missing-use' => [
            'apps/ClassMissingUseBad.php:' . Diagnostic::ERROR,
            'apps/ClassMissingUseBad.php:' . Diagnostic::ERROR,
            'apps/ClassMissingUseBad.php:' . Diagnostic::ERROR,
            'apps/InstanceofBad.php:' . Diagnostic::ERROR,
        ],
        // 内建编译期注解漏 \（2026-10-21 W0/A0）
        'attribute-unqualified' => [
            'apps/AttributeBad.php:' . Diagnostic::ERROR,
            'apps/AttributeBad.php:' . Diagnostic::ERROR,
            'apps/AttributeBad.php:' . Diagnostic::ERROR,
        ],
        // W1/L3-6（`05` §2.5 两条）
        // ★ backend-branch 报 2 条：`use ...RasterCanvas`（import 本身就是依赖
        //   具体后端）+ `instanceof RasterCanvas`（分叉本体）。删 import 不解决问题，
        //   写全限定名一样被 T_NAME_FULLY_QUALIFIED 抓到。
        'backend-branch' => [
            'src/Widget/BackendBranchBad.php:' . Diagnostic::ERROR,
            'src/Widget/BackendBranchBad.php:' . Diagnostic::ERROR,
        ],
        'optional-op-guard' => [
            'apps/OptionalOpBad.php:' . Diagnostic::ERROR,
        ],
        // 不产盒的控件套修饰（运行期 §11.7 守卫的静态前置）
        // ★ 只报 Bad 的两条；`NonBoxDecorationGood.php` 一条都不该有 ——
        //   它验的四件"看着像但不是"：产盒 / 覆写转发（`Card` 形态，误报过一次）/
        //   StatefulWidget 产盒 / 接收者是变量（不猜）。
        'nonbox-decoration' => [
            'apps/NonBoxDecorationBad.php:' . Diagnostic::ERROR,
            'apps/NonBoxDecorationBad.php:' . Diagnostic::ERROR,
        ],
        // 能力缺口「诚实边界」声明过期守卫（B2，2026-10-30）
        // ★ Bad 五条：class/method/const 三种"符号已存在" + 未知探针类型 + 分节数不足；
        //   `StaleCapabilityClaimGood.php` 一条都不该有 —— 它验的三件"看着像但绿"：
        //   符号确实还缺（method/const 探针查不到）/ 宿主类不存在 / 自由中文"没有"但没打标记。
        'stale-capability-claim' => [
            'apps/StaleCapabilityClaimBad.php:' . Diagnostic::ERROR,
            'apps/StaleCapabilityClaimBad.php:' . Diagnostic::ERROR,
            'apps/StaleCapabilityClaimBad.php:' . Diagnostic::ERROR,
            'apps/StaleCapabilityClaimBad.php:' . Diagnostic::ERROR,
            'apps/StaleCapabilityClaimBad.php:' . Diagnostic::ERROR,
        ],
        // 组合根必须走 `EventLoop::run()`（2026-10-25 立，2026-10-30 N2 改判据）
        // ★ 这条规则之前**一条夹具都没有** ⇒ selftest 里恒是"该响 0 / 不该响 0"，
        //   也就是说"它能不能响"从来没被证过（路径型规则最容易写成永不触发的空壳）。
        // ★ `LoopFlat` 钉 A263 的新形态 `bin/Bootstrap.php`：路径正则放宽后，
        //   单份组合根与旧形态 `bin/<os>/Bootstrap.php`（兼容）都要被管到。
        'app-bootstrap-loop' => [
            'apps/Loop/bin/win32/Bootstrap.php:' . Diagnostic::ERROR,
            'apps/LoopFlat/bin/Bootstrap.php:' . Diagnostic::ERROR,
        ],
        // worker 开关收口守卫（2026-11-22）：Bad 一份字面量；Good 只在注释里提开关不报。
        'worker-argv' => [
            'apps/WorkerArgvBad.php:' . Diagnostic::ERROR,
        ],
        // 角色判定不许搬回应用层（2026-11-22）：Bad 自己判；Good 继承 AppEntry 不报，
        // 且 `use Drift\App\WorkerProcess;` 这种只有 import 的写法也不算（规则只看使用点）。
        // ★ 同一份 Bad 也出现在 `internal-leak` 期望里 —— 它钉的是第二层：`WorkerProcess`
        //   不是 @api，别名 / 相对限定名绕开本规则时那层照样报。
        'app-worker-role' => [
            'apps/WorkerRoleBad.php:' . Diagnostic::ERROR,
        ],
        // 子类覆写构造器必须调 `parent::__construct()`。
        // ★ 到 2026-10-30 为止这条规则**一条夹具都没有** ⇒ 恒是"该响 0"，
        //   也就是"它能不能响"从来没被证过。当天把 `Widget` 收进基类表时，
        //   顺手补了反例：`Widget` 漏调父构造器的后果比 `Application` 更难看懂
        //   （AOT 报 `The parameter object must be object, got null`，指向
        //   `Widget::mods()`，看不出是哪一层）。
        'app-subclass-ctor-parent' => [
            'apps/WidgetCtorWithoutParent.php:' . Diagnostic::ERROR,
        ],
        // 静态门面回流守卫（2026-11-02 D3 收口）。
        // ★ 两个"该响"覆盖读/写两种形态；`PipelineFacadeGood.php` 一条都不该有 ——
        //   它验的是三件"看着像但不是"：`$this->pipeline()` / 实例方法直调 / 工厂转发。
        //   第 ③ 件很重要：判据若写成"所有单行静态转发"，本仓 5 处工厂会一起误伤。
        'static-pipeline-facade' => [
            'src/Core/PipelineFacadeBad.php:' . Diagnostic::ERROR,
            'src/Core/PipelineFacadeBad.php:' . Diagnostic::ERROR,
        ],
        // 绘制收口守卫（2026-11-03）：四行从 10 处收成 `RenderBox::paintChildAt()`。
        // ★ `PaintShiftGood.php` 一条都不该有 —— 它验的四件"看着像但不是"：
        //   走 paintChildAt / 平移量是普通数值 / 两个参数不同源（`\1` 反向引用）/
        //   offset 恒 0 时直接 paintComposed。
        //   第 ③ 件最关键：判据若只写"translate 里出现 offsetX"，`RenderButton`
        //   那种"`$this->dx`"以外的写法会一起误伤。
        'paint-shift' => [
            'src/Layout/PaintShiftBad.php:' . Diagnostic::ERROR,
        ],
        // await 作用域（2026-11-05）：三条「该响」覆盖属性链 / 函数内赋值两种越界；
        // AwaitScopeGood.php 一条都不该有 —— 钉死「不能要求 await 直接写在 run 闭包体内」。
        'await-scope' => [
            'apps/AwaitScopeBad.php:' . Diagnostic::ERROR,
            'apps/AwaitScopeBad.php:' . Diagnostic::ERROR,
            'apps/AwaitScopeBad.php:' . Diagnostic::ERROR,
        ],
        // §68（2026-11-07）：Job 报进度但 await 没订（内联 / 变量两种形状）；
        // AwaitProgressGood.php 三条都不该响 —— 钉死「已订第二参 / 静默 Job」不误报。
        'await-progress' => [
            'apps/AwaitProgressBad.php:' . Diagnostic::ERROR,
            'apps/AwaitProgressBad.php:' . Diagnostic::ERROR,
        ],
        // 可取消上下文的宽 catch（await / sleep 两种），Good 侧钉住「有守卫 / 无让出点」。
        'cancel-guard' => [
            'apps/CancelGuardBad.php:' . Diagnostic::ERROR,
            'apps/CancelGuardBad.php:' . Diagnostic::ERROR,
        ],
        // 中文串单引号（2026-11-11 机械化 AGENTS 铁律），Bad 两条。
        //   ★ Good 侧钉四件"看着像但不是"：单引号拼接 / `{$n}` 花括号边界 /
        //     单引号里的 `$…` 字面量 / 变量后有空格（`"$n 项"` 的变量名就是 `$n`）。
        'cjk-var-name' => [
            'apps/CjkVarNameBad.php:' . Diagnostic::ERROR,
            'apps/CjkVarNameBad.php:' . Diagnostic::ERROR,
        ],
        // AOT 回调 arity（2026-11-11）：内联 keyboard / pointer / hover 三条 +
        //   `$this->keyFactory()` 间接工厂一条。Good 侧钉住「正确签名 / 字符串里的
        //   ->keyboard / 非槽方法单参闭包 / 双参工厂」不误报。
        'callback-arity' => [
            'apps/CallbackArityBad.php:' . Diagnostic::ERROR,
            'apps/CallbackArityBad.php:' . Diagnostic::ERROR,
            'apps/CallbackArityBad.php:' . Diagnostic::ERROR,
            'apps/CallbackArityBad.php:' . Diagnostic::ERROR,
        ],
        // S4：命名纪律从 DocRef 迁入 lint。Bad 三条项目自称；
        //   ProjectNameGood.md 一条都不该响 —— 钉住路径 / 反引号文件名 / 带斜杠目录名不误报。
        'project-name' => [
            'docs/ProjectNameBad.md:' . Diagnostic::ERROR,
            'docs/ProjectNameBad.md:' . Diagnostic::ERROR,
            'docs/ProjectNameBad.md:' . Diagnostic::ERROR,
        ],
        // 常量整数除法（2026-11-29）：`16 / 9` 与 `-7 / 2` 除不尽 ⇒ 该响；
        //   IntDivisionGood 一条都不该响 —— 钉住除尽 / 浮点字面量 / intdiv / 除零 / 带括号五种边界。
        'int-literal-division' => [
            'apps/IntDivisionBad.php:' . Diagnostic::ERROR,
            'apps/IntDivisionBad.php:' . Diagnostic::ERROR,
        ],
        // 转换方法带参（2026-11-29 补：此前是"期望 0 / 实际 0"的空转）。
        'conversion-method-arity' => [
            'apps/ConversionMethodBad.php:' . Diagnostic::ERROR,
        ],
        // static 闭包里的 `$this`（2026-12-03）：闭包 / 箭头函数 / 静态闭包内的非 static 嵌套闭包三条。
        //   ★ `apps/StaticClosureGood.php` 一条都不该响 —— 钉住"方法声明不是闭包"这条分辨：
        //     只按 `static function` 前缀判的话，`public static function named()` 会立刻咬红。
        'static-closure-this' => [
            'apps/StaticClosureBad.php:' . Diagnostic::ERROR,
            'apps/StaticClosureBad.php:' . Diagnostic::ERROR,
            'apps/StaticClosureBad.php:' . Diagnostic::ERROR,
            'apps/StaticClosureBad.php:' . Diagnostic::ERROR,
        ],
        // 能力 payload 只读（2026-11-30 A100）：`interaction()->field =` 与
        //   `semanticsSpec()->field =` 各一条 ⇒ 该响。
        //   ★ `apps/SpecWriteGood.php` 一条都不该响 —— 它钉住"读字段 / 比较 / 写侧方法"
        //     三种看着像写的形状，误报会立刻咬红这一行。
        'spec-write' => [
            'apps/SpecWriteBad.php:' . Diagnostic::ERROR,
            'apps/SpecWriteBad.php:' . Diagnostic::ERROR,
        ],
        // ── 控件族形状三条（2026-12-04，逐条迁自 tools/M2Conformance.php 的 W1–W3）──
        // 它们原本挂在 `verify` 的 manual 档：纯静态源码判据却在日常闸门之外。
        // 反例/正例一一对应原 M2 的量具自检（W1/W1b/W1c、W2、W3b–W3f），
        // 只是承载机制从"写临时文件再 require_once"换成 fixtures + 这张期望表。
        'box-factory-path' => [
            'src/Widget/BoxFactoryPathBad.php:' . Diagnostic::ERROR,
        ],
        'box-field-alignment' => [
            'src/Widget/BoxFieldAlignmentBad.php:' . Diagnostic::ERROR,
            // 产盒类里完全没读的字段：只该这条报 —— 期望表里**没有**它出现在
            //   `dead-widget-property` 下，就是"产盒归 box-field-alignment"这条边界的判据
            'src/Widget/BoxFieldAlignmentDeadField.php:' . Diagnostic::ERROR,
        ],
        'box-style-storage' => [
            // 产盒 + 可空 BoxStyle：旧 smoke 反射判据恰好漏这一种
            'src/Widget/BoxStyleStorageBad.php:' . Diagnostic::ERROR,
            // 有态产盒的另一条工厂路径
            'src/Widget/BoxStyleStorageStateBad.php:' . Diagnostic::ERROR,
        ],
        // 界面文案不许硬编码（A147/A150）：`tools/i18n.php` 只认 `->text('…'` 这个形状，
        //   硬编码的 `Text::make('加载中…')` 它看不见 —— 门是绿的，英文界面露中文。
        //   落点表 8 条 ⇒ 夹具 8 处（每个落点恰好一处）；Good 钉六件"看着像但不是"：
        //   `text()` 的缺省实参 / 变量实参 / 英文字面量 / 诊断文案 / 值位置 / 前后缀变量。
        //   条数与化石由下面那条对账守着。
        'ui-text-literal' => [
            'src/Widget/UiTextLiteralBad.php:' . Diagnostic::ERROR,
            'src/Widget/UiTextLiteralBad.php:' . Diagnostic::ERROR,
            'src/Widget/UiTextLiteralBad.php:' . Diagnostic::ERROR,
            'src/Widget/UiTextLiteralBad.php:' . Diagnostic::ERROR,
            'src/Widget/UiTextLiteralBad.php:' . Diagnostic::ERROR,
            'src/Widget/UiTextLiteralBad.php:' . Diagnostic::ERROR,
            'src/Widget/UiTextLiteralBad.php:' . Diagnostic::ERROR,
            'src/Widget/UiTextLiteralBad.php:' . Diagnostic::ERROR,
        ],
        'dead-widget-property' => [
            'src/Widget/DeadWidgetPropertyBad.php:' . Diagnostic::ERROR,
            // 特征不读 ⇒ 仍然死（"有 use 就算读"会让这条静默变绿）
            'src/Widget/DeadWidgetPropertyTraitBad.php:' . Diagnostic::ERROR,
            // 有子类但子类不读 ⇒ 仍然死
            'src/Widget/DeadWidgetPropertySubclassBad.php:' . Diagnostic::ERROR,
            // 同名字段一死一活 ⇒ 只报死的那一个
            'src/Widget/DeadWidgetPropertyDuplicate.php:' . Diagnostic::ERROR,
            // ★ 下面两条不是本规则的夹具：它们是 `dependency-direction` 的夹具，
            //   构造函数提升参数声明了却没被读 —— 本规则如实报出，比给规则开豁免诚实。
            'src/Widget/UsesCommands.php:' . Diagnostic::ERROR,
            'src/Widget/UsesTheme.php:' . Diagnostic::ERROR,
        ],
        // ── 三条一直以「该响 0」通过的规则（2026-12-06）──
        // 注册了规则、没配已知错误，「能不能响」从来没被证过 ——
        // `?? []` 把「没登记」与「登记为空」混成了同一个 ok。
        'app-instanceof-concrete' => [
            'src/App/InstanceofConcreteBad.php:' . Diagnostic::ERROR,
        ],
        'lane-owner' => [
            'src/Widget/LaneOwnerBad.php:' . Diagnostic::ERROR,
        ],
        'page-self-widget' => [
            'src/Widget/PageSelfWidgetBad.php:' . Diagnostic::ERROR,
        ],
        // FIELDS 是构造器参数表的手抄镜像（A207），fromArgs 按位置填 ⇒ 错位即静默错值。
        //   Good 侧钉两件"看着像但绿"：带默认值的参数、typed const（`const array FIELDS`）。
        'job-fields' => [
            'src/App/JobFieldsBad.php:' . Diagnostic::ERROR,
        ],
        // 能力契约与实现 / 门面的签名对账（2026-12-17）：
        //   AppEnvironment 两条（after 参数名漂移 + openFile 缺失），Application 一条（after 同名漂移）；
        //   三处的 showSnackbar 对齐、AppEnvironment::hasSnackbar / Application::frame 非契约方法不报。
        'environment-surface' => [
            'src/App/AppEnvironment.php:' . Diagnostic::ERROR,
            'src/App/AppEnvironment.php:' . Diagnostic::ERROR,
            'src/App/Application.php:' . Diagnostic::ERROR,
        ],
    ];

    // 三向对账：注册表 / 期望表 / 实际产出必须一一对应。
    // ★ `?? []` 把「没登记」与「登记为空」混成同一个 ok —— 规则加进来忘了配夹具，
    //   selftest 照样报「该响 0」，它能不能响从来没被证过。空数组一律算没验过。
    $ok = true;
    $names = [];
    foreach ($linter->rules() as $rule) {
        $names[] = $rule->name();
    }

    foreach ($names as $name) {
        $want = $expected[$name] ?? null;
        if ($want === null || $want === []) {
            $ok = false;
            printf("  FAIL  %-22s 没有「该响」用例 —— 它能不能响从来没被证过\n", $name);
            continue;
        }

        $got = $actual[$name] ?? [];
        sort($got);
        sort($want);

        if ($got === $want) {
            printf("  ok    %-22s 该响 %d\n", $name, count($want));
            continue;
        }

        $ok = false;
        printf("  FAIL  %-22s\n", $name);
        printf("        期望: %s\n", implode(', ', $want));
        printf("        实际: %s\n", $got === [] ? '(无)' : implode(', ', $got));
    }

    // 反方向：期望表里留着规则名、注册表里没有 —— 删了规则忘删夹具，表就成了化石。
    foreach (array_keys($expected) as $name) {
        if (!in_array($name, $names, true)) {
            $ok = false;
            printf("  FAIL  期望表里有 %s，但没有这条规则\n", $name);
        }
    }

    foreach (array_keys($actual) as $name) {
        if (!isset($expected[$name])) {
            $ok = false;
            printf("  FAIL  规则 %s 产出了发现，但没有配对的夹具断言\n", $name);
        }
    }

    // 落点表也要有牙：每个落点必须恰好一条夹具命中，且方法名在真实 `src/Widget/`
    // 里存在 —— 改名留下的化石既不响也不报错，只让覆盖面悄悄少一格。
    $sinks = UiTextLiteral::sinks();
    $uiHits = \count($expected['ui-text-literal'] ?? []);
    if ($uiHits !== \count($sinks)) {
        $ok = false;
        printf("  FAIL  ui-text-literal 夹具 %d 条，落点表 %d 条 —— 每个落点都要一处已知错误\n", $uiHits, \count($sinks));
    }
    $widgetCode = '';
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src/Widget')) as $widgetFile) {
        if ($widgetFile->isFile() && $widgetFile->getExtension() === 'php') {
            $widgetCode .= \file_get_contents($widgetFile->getPathname()) . "\n";
        }
    }
    foreach ($sinks as $method => $_) {
        if (\preg_match('/function\s+' . \preg_quote($method, '/') . '\s*\(/i', $widgetCode) !== 1) {
            $ok = false;
            printf("  FAIL  落点表里的 %s 在 src/Widget 里没有这个方法（改名留下的化石）\n", $method);
        }
    }

    return $ok;
}
