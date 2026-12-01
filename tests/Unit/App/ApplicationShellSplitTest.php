<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\AppScope;
use Drift\App\AppShell;
use Drift\App\Application;
use Drift\App\DebugRuntime;
use Drift\App\InputHost;
use Drift\App\InteractionRuntime;
use Drift\App\OverlayHost;
use Drift\App\PumpHostHost;
use Drift\App\SemanticsHost;
use Drift\App\SemanticsRuntime;
use Drift\App\TextEditingHost;
use Drift\Dev\Smoke\App\ThemeApplication;
use Drift\Dev\Smoke\Frame\SurfaceProbe;
use Drift\Geometry\BoxConstraints;
use Drift\Geometry\Size;
use Drift\Input\InputEvent;
use Drift\Input\ThemeChangedEvent;
use Drift\Input\WindowDeactivatedEvent;
use Drift\Widget\FocusHost;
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
            TextEditingHost::class,
            InputHost::class,
            OverlayHost::class,
            PumpHostHost::class,
            FocusHost::class,
        ] as $interface) {
            self::assertTrue($shell->implementsInterface($interface), $interface);
            self::assertFalse($app->implementsInterface($interface), $interface);
        }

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
        self::assertTrue($shell->implementsInterface(SemanticsHost::class));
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
}
