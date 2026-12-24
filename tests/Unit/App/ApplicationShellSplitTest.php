<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\AnimationScheduler;
use Drift\App\AppScope;
use Drift\App\AppShell;
use Drift\App\Application;
use Drift\App\CommandBubbler;
use Drift\App\DebugRuntime;
use Drift\App\FrameBudgetMeter;
use Drift\App\FocusReadHost;
use Drift\App\FrameClock;
use Drift\App\FrameDriver;
use Drift\App\InputHost;
use Drift\App\InputRouter;
use Drift\App\InteractionRuntime;
use Drift\App\OverlayHost;
use Drift\App\PumpHostHost;
use Drift\App\ScrollInputRouter;
use Drift\App\SemanticsHost;
use Drift\App\SemanticsRuntime;
use Drift\App\ShellFocusHost;
use Drift\App\ShellInputHost;
use Drift\App\ShellOverlayHost;
use Drift\App\ShellPumpHostHost;
use Drift\App\ShellSemanticsHost;
use Drift\Dev\Smoke\App\ThemeApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\InputEvent;
use Drift\Input\ThemeChangedEvent;
use Drift\Input\WindowDeactivatedEvent;
use Drift\Widget\Interaction\FocusHost;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 拆分边界：Application 是声明与兼容门面，每窗口运行时住 AppShell。
 *
 * 结构判据先于行为判据：没有它，下一次“顺手在 Application 里加个字段”会把
 * 根树 / 帧循环悄悄搬回门面，而所有功能测试仍然绿。
 */
final class ApplicationShellSplitTest extends TestCase
{
    #[Test]
    public function testRuntimeLivesOnShellOnly(): void
    {
        $app = new \ReflectionClass(Application::class);
        $shell = new \ReflectionClass(AppShell::class);

        self::assertTrue($shell->isFinal());
        foreach ([
            InputHost::class => ShellInputHost::class,
            OverlayHost::class => ShellOverlayHost::class,
            PumpHostHost::class => ShellPumpHostHost::class,
            FocusHost::class => ShellFocusHost::class,
            FocusReadHost::class => ShellFocusHost::class,
        ] as $interface => $adapter) {
            self::assertTrue((new \ReflectionClass($adapter))->implementsInterface($interface), $adapter);
            self::assertFalse(
                $shell->implementsInterface($interface),
                '窄适配器代壳实现 ' . $interface . '（片只该握接口，不握整个 AppShell）',
            );
            self::assertFalse($app->implementsInterface($interface), $interface);
        }

        // 输入域合成了一个端口（含剪贴板），但滚动输入片仍只收只读焦点面：
        //   接口宽度就是能力授予，它收的适配器不能同时是 InputHost。
        $inputInterface = new \ReflectionClass(InputHost::class);
        self::assertTrue($inputInterface->implementsInterface(FocusReadHost::class));
        self::assertTrue($inputInterface->hasMethod('clipboard'), '输入域端口含剪贴板');
        self::assertFalse(
            (new \ReflectionClass(ShellFocusHost::class))->implementsInterface(InputHost::class),
            'ScrollInputRouter 的适配器不该带剪贴板口子',
        );
        $editingCtor = (new \ReflectionClass(\Drift\App\TextEditingBridge::class))->getConstructor();
        self::assertNotNull($editingCtor);
        self::assertSame(
            InputHost::class,
            (string) $editingCtor->getParameters()[0]->getType(),
            'TextEditingBridge 走输入域端口',
        );
        $ctor = (new \ReflectionClass(ScrollInputRouter::class))->getConstructor();
        self::assertNotNull($ctor);
        self::assertSame(
            FocusReadHost::class,
            (string) $ctor->getParameters()[0]->getType(),
            'ScrollInputRouter 构造只收 FocusReadHost',
        );

        // 运行时真正递进片的对象也不能带剪贴板口子
        $shellObj = (new \ReflectionProperty(Application::class, 'shell'))->getValue(new ThemeApplication());
        $router = (new \ReflectionProperty(AppShell::class, 'scrollInput'))->getValue($shellObj);
        $host = (new \ReflectionProperty(ScrollInputRouter::class, 'host'))->getValue($router);
        self::assertInstanceOf(ShellFocusHost::class, $host);
        self::assertNotInstanceOf(InputHost::class, $host);

        foreach (['root', 'frame', 'focus', 'pipeline'] as $property) {
            self::assertFalse($app->hasProperty($property), 'Application 不应再持 ' . $property);
            self::assertTrue($shell->hasProperty($property), 'AppShell 应持 ' . $property);
        }

        // 门面只允许有一个字段（壳本身）。想往门面加缓存字段 = 运行时在回流。
        $fields = [];
        foreach ($app->getProperties() as $property) {
            if ($property->getDeclaringClass()->getName() === Application::class) {
                $fields[] = $property->getName();
            }
        }
        self::assertSame(['shell'], $fields, 'Application 只该持壳一个字段');

        self::assertTrue($app->hasMethod('frame'));
        self::assertTrue($shell->hasMethod('frame'));
    }

    #[Test]
    public function testScopeHoldsServicesNotRuntime(): void
    {
        $scope = new \ReflectionClass(AppScope::class);
        $names = [];
        foreach ($scope->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === AppScope::class) {
                $names[] = $method->getName();
            }
        }

        foreach (['theme', 'metrics', 'asyncHttp', 'accelerators', 'clipboard', 'taskHost', 'io', 'dispatch'] as $expected) {
            self::assertContains($expected, $names);
        }
        foreach (['frame', 'attach', 'dispatchInput', 'root', 'focus', 'showMenu', 'showModal', 'overlays'] as $forbidden) {
            self::assertNotContains($forbidden, $names, 'AppScope 不应暴露 ' . $forbidden);
        }
    }

    #[Test]
    public function testSemanticsStateLivesInSemanticsRuntime(): void
    {
        $shell = new \ReflectionClass(AppShell::class);
        foreach ([
            'semanticsSink',
            'semanticsMode',
            'semanticsFocused',
            'semanticsCoalesced',
            'semanticsFrameSkip',
            'lastStructureVersion',
        ] as $field) {
            self::assertFalse($shell->hasProperty($field), 'AppShell 不应再持 ' . $field);
        }

        self::assertTrue((new \ReflectionClass(SemanticsRuntime::class))->isFinal());
        self::assertFalse($shell->implementsInterface(SemanticsHost::class));
        self::assertTrue(
            (new \ReflectionClass(ShellSemanticsHost::class))->implementsInterface(SemanticsHost::class),
        );
    }

    #[Test]
    public function testFocusRingAndModalityLiveInInteractionRuntime(): void
    {
        $shell = new \ReflectionClass(AppShell::class);

        // 这四个字段回流 = 焦点环的"可见 / 目标 / 已画"又散回壳里，四处手工同步
        foreach (['keyboardFocusVisible', 'paintedFocus', 'lastInputMs', 'taps'] as $field) {
            self::assertFalse($shell->hasProperty($field), 'AppShell 不应再持 ' . $field);
        }

        $interaction = new \ReflectionClass(InteractionRuntime::class);
        self::assertTrue($interaction->isFinal());
        foreach (['ringTarget', 'paintedRing', 'markRingPainted', 'lastInputMs', 'cancelGestures'] as $method) {
            self::assertTrue($interaction->hasMethod($method), '交互片应提供 ' . $method);
        }
    }

    #[Test]
    public function testSystemEventsDispatchBeforeInput(): void
    {
        $app = new ThemeApplication();
        $surface = new SurfaceProbe();
        $surface->resize(320, 240, 1.0);
        $app->attach($surface, BoxConstraints::tight(new Size(320.0, 240.0)));

        self::assertTrue($app->handleSystemEvent(new ThemeChangedEvent()));
        self::assertTrue($app->handleSystemEvent(new WindowDeactivatedEvent()));

        // 不认领普通事件：兼容路径若把它当窗口级消费，输入会被整批吞掉
        $plain = new class implements InputEvent {
        };
        self::assertFalse($app->handleSystemEvent($plain));

        // 平台循环里必须排在 dispatchInput 之前 —— 顺序即分层
        $loop = (string) \file_get_contents(\dirname(__DIR__, 3) . '/src/App/EventLoop.php');
        $system = \strpos($loop, '$app->handleSystemEvent(');
        $input = \strpos($loop, '$app->dispatchInput(');
        self::assertNotFalse($system);
        self::assertNotFalse($input);
        self::assertLessThan($input, $system, '窗口级事件必须在 dispatchInput 之前分流');
    }

    #[Test]
    public function testApplicationOverridesTakeEffectThroughShell(): void
    {
        $app = new ThemeApplication();
        $surface = new SurfaceProbe();
        $surface->resize(320, 240, 1.0);
        $app->attach($surface, BoxConstraints::tight(new Size(320.0, 240.0)));

        self::assertSame($app->theme(), $app->root()?->context()->theme());

        $before = $app->theme();
        $app->dispatchInput(new ThemeChangedEvent());
        self::assertNotSame($before, $app->theme(), '主题事件必须先走应用钩子');
        self::assertSame($app->theme(), $app->root()?->context()->theme());
    }

    /**
     * 浮层域**只有一个口子**：壳把 `OverlayManager` 整个递出去，不再逐方法代答。
     *
     * ★ 结构判据而非行为判据：16 个一行转发删掉之后，行为测试全绿也说明不了它们
     *   不会长回来。加浮层能力该只改片与门面两处 —— 壳再长出 `showMenu()` 这类
     *   转发，就又是三处。
     */
    #[Test]
    public function testOverlayDomainExposesOnePort(): void
    {
        $shell = new \ReflectionClass(AppShell::class);

        self::assertTrue($shell->hasMethod('overlayManager'), '浮层域应只剩一个口子');

        foreach ([
            'showMenu', 'closeMenu', 'closeAllOverlays', 'showSnackbar', 'dismissSnackbar',
            'hasSnackbar', 'snackbarQueueLength', 'snackbarEntry', 'overlays', 'isMenuOpen',
            'showModal', 'closeModal', 'dismissOverlay', 'isModalOpen', 'modal', 'toggleWidgetPanel',
        ] as $method) {
            self::assertFalse($shell->hasMethod($method), '壳不应再逐方法代答浮层：' . $method);
        }
    }

    /**
     * 调试装饰域也只剩一个口子：记账字段全部搬进 `DebugRuntime`。
     *
     * ★ 这五个字段是一组：`version` / `paintedVersion` 与 `highlight` /
     *   `paintedHighlight` 必须成对读写，`onDemand` 只在"画成了"那一刻清。散在壳里
     *   就是四个写入口各记一半 —— 上一轮已经踩过（`frame()` 里那条恒假的判据）。
     */
    #[Test]
    public function testDebugDecorationLivesInDebugRuntime(): void
    {
        $shell = new \ReflectionClass(AppShell::class);

        self::assertTrue($shell->hasMethod('debug'), '调试装饰域应只剩一个口子');

        foreach ([
            'debugHighlight', 'paintedHighlight', 'debugPickArmed', 'debugRecorder',
            'frameObserver', 'debugOverlay', 'debugOverlayVersion', 'paintedOverlayVersion',
            'paintOnDemand',
        ] as $field) {
            self::assertFalse($shell->hasProperty($field), 'AppShell 不应再持 ' . $field);
        }

        $debug = new \ReflectionClass(DebugRuntime::class);
        self::assertTrue($debug->isFinal());
        foreach (['target', 'paintPending', 'markPainted', 'paint', 'capture'] as $method) {
            self::assertTrue($debug->hasMethod($method), '调试片应提供 ' . $method);
        }
    }

    /**
     * 语义域也只剩一个口子。
     *
     * ★ 这七个方法原本是壳对 `SemanticsRuntime` 的逐方法代答：壳上一个都读不到片里的
     *   状态，转发却要一个一个抄。加一个 UIA 动作（展开 / 折叠 / 滚动到…）要同时改
     *   片、壳、门面三处，其中壳那处纯属噪声。
     */
    #[Test]
    public function testSemanticsDomainExposesOnePort(): void
    {
        $shell = new \ReflectionClass(AppShell::class);

        self::assertTrue($shell->hasMethod('semantics'), '语义域应只剩一个口子');

        foreach ([
            'setSemanticsSink', 'semanticsTree', 'semanticsMode',
            'invokeSemanticsNode', 'setSemanticsValue', 'setSemanticsScroll', 'setSemanticsExpanded',
        ] as $method) {
            self::assertFalse($shell->hasMethod($method), '壳不应再逐方法代答语义：' . $method);
        }

        $semantics = new \ReflectionClass(SemanticsRuntime::class);
        foreach (['setSink', 'tree', 'mode', 'invoke', 'setValue', 'setScroll', 'setExpanded'] as $method) {
            self::assertTrue($semantics->hasMethod($method), '语义片应提供 ' . $method);
        }
    }

    /**
     * 拖动只能由指针驱动：壳与门面都不许留直调相位入口。
     *
     * ★ 删掉的不是四个转发，是**第二套"拖动源是谁"的答案**：直调那条用
     *   `focus()->lastHit()` 猜，命中链那条用 `Draggable` 声明者。同一个概念两套
     *   规则，迟早不一致（而且直调那条的返回值恒 `true`，本身就是假信息）。
     * ★ 相位方法在 `InputRouter` 里必须是 private：public 就等于又把入口开出来了。
     */
    #[Test]
    public function testDragIsDrivenByPointerOnly(): void
    {
        $drivers = ['beginDrag', 'updateDrag', 'dropDrag', 'cancelDrag'];

        foreach ([AppShell::class, Application::class] as $class) {
            $ref = new \ReflectionClass($class);
            self::assertTrue($ref->hasMethod('drag'), $class . ' 应保留 drag() 读面');
            foreach ($drivers as $method) {
                self::assertFalse($ref->hasMethod($method), $class . ' 不应再提供 ' . $method);
            }
        }

        $router = new \ReflectionClass(InputRouter::class);
        self::assertTrue($router->getMethod('drag')->isPublic(), 'drag() 是壳的读面口子');
        self::assertFalse($router->hasMethod('beginDrag'), 'beginDrag 已删（源只由命中链给出）');
        foreach (['updateDrag', 'dropDrag', 'cancelDrag'] as $method) {
            self::assertTrue(
                $router->getMethod($method)->isPrivate(),
                'InputRouter::' . $method . ' 必须 private —— 相位只由 dispatchPointer() 推进',
            );
        }
    }
    /**
     * 帧事实与指针捕获各归其位（A111）。
     *
     * 三组以前在 `Application` 上按字段平铺：诊断 8 个 getter 分两次读会拿到不同帧的数，
     * 指针捕获是六层代答。判据盯三件事：门面不再有字段名方法、两个口子在、
     * `FrameClock` 只认 `FrameDriver`。
     */
    #[Test]
    public function testFrameFactsAndPointerCaptureLiveInTheirOwners(): void
    {
        $gone = [
            'frameCount', 'frameCostMs', 'worstFrameMs', 'overBudget', 'zeroViewportFrames',
            'animationVisits', 'activeAnimationCount',
            'capturePointer', 'releasePointer', 'captureNode',
        ];

        foreach ([Application::class, AppShell::class] as $class) {
            $ref = new \ReflectionClass($class);
            self::assertTrue($ref->hasMethod('frameStats'), $class . ' 应保留 frameStats() 快照');
            self::assertTrue($ref->hasMethod('input'), $class . ' 应保留 input() 口子');
            foreach ($gone as $method) {
                self::assertFalse($ref->hasMethod($method), $class . ' 不应再有 ' . $method);
            }
        }

        $clock = new \ReflectionClass(FrameClock::class);
        foreach (['advance', 'nextWaitMs'] as $method) {
            $type = $clock->getMethod($method)->getParameters()[0]->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            self::assertSame(FrameDriver::class, $type->getName(), 'FrameClock::' . $method . ' 只认 FrameDriver');
        }
    }

    /**
     * 协作方边界：帧预算 / 动画调度 / 命令冒泡 / 焦点环各归其位。
     *
     * ★ 结构判据：搬出去的方法与字段回流，行为测试仍可能全绿（只要新协作者没被调用），
     *   但下一次「顺手在壳里加个字段」会重新把逻辑拼回 1429 行。
     */
    #[Test]
    public function testShellCollaboratorsOwnTheirConcerns(): void
    {
        $shell = new \ReflectionClass(AppShell::class);

        foreach ([
            'tickAnimations', 'collectActiveAnimations', 'scanSubtree', 'updateActiveAnimations', 'tickElement',
            'stageBudgetText', 'paintFocusRing', 'bubble',
        ] as $method) {
            self::assertFalse($shell->hasMethod($method), 'AppShell 不应再含实现：' . $method);
        }
        foreach ([
            'activeTicks', 'animationVisits', 'frameSerial', 'animating',
            'overBudgetStreak', 'overBudget', 'frameBudgetMs', 'frameCostMs', 'worstFrameMs',
        ] as $field) {
            self::assertFalse($shell->hasProperty($field), 'AppShell 不应再持字段：' . $field);
        }

        $animations = new \ReflectionClass(AnimationScheduler::class);
        self::assertTrue($animations->isFinal());
        self::assertSame(2, $animations->getConstructor()?->getNumberOfParameters(), '动画调度只收管线与树根提供者');
        foreach (['beginFrame', 'tick', 'tickLateMounts', 'isAnimating', 'frameSerial', 'animationVisits', 'activeCount'] as $method) {
            self::assertTrue($animations->hasMethod($method), '动画调度应提供 ' . $method);
        }

        $budget = new \ReflectionClass(FrameBudgetMeter::class);
        self::assertTrue($budget->isFinal());
        self::assertSame(0, $budget->getConstructor()?->getNumberOfParameters() ?? 0, '预算计量不依赖壳');
        foreach (['setBudgetMs', 'budgetMs', 'costMs', 'worstMs', 'noteFrameCost', 'isOverBudget'] as $method) {
            self::assertTrue($budget->hasMethod($method), '预算计量应提供 ' . $method);
        }

        $commands = new \ReflectionClass(CommandBubbler::class);
        self::assertTrue($commands->isFinal());
        self::assertSame(2, $commands->getConstructor()?->getNumberOfParameters(), '命令分发只收注册表与浮层管理器');
        self::assertTrue($commands->hasMethod('dispatch'));
        self::assertTrue($commands->getMethod('bubble')->isPrivate(), '树内冒泡是内部细节');

        $interaction = new \ReflectionClass(InteractionRuntime::class);
        self::assertTrue($interaction->hasMethod('paintRing'), '焦点环绘制归交互片');
    }

}
