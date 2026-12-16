<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\App;

use Drift\App\AppScope;
use Drift\App\Application;
use Drift\Dev\Smoke\App\EchoApplication;
use Drift\Dev\Smoke\App\EditApplication;
use Drift\Dev\Smoke\App\FakeClipboard;
use Drift\Dev\Smoke\App\FakeDialog;
use PHPUnit\Framework\TestCase;
use Drift\Errors;
use Drift\Platform\Launcher;
use Drift\Platform\Notifier;
use Drift\Platform\Tray;
use Drift\Widget\Environment;
use Drift\Widget\TrayMenuItem;

/**
 * `Environment` 在真实 `Application` 上的接线（2026-11-22）。
 *
 * 只测**判据**，不测转发本身：`notify() → showSnackbar()` 这类一一对应由类型
 * 说话，逐条断言只是把接口再抄一遍。真正会静默出错的是这三件：
 *
 *   ① 缺端口时**什么都不说** —— 用户点了"选文件"没反应，日志里也没线索；
 *   ② 端口有**两个来源**（`Application::clipboard()` 一处、门面一处）——
 *      改了一边另一边不动；
 *   ③ "无边框窗"与"顶条画按钮"分成两个开关 —— 会写出"拖得动、关不掉"。
 */
final class EnvironmentTest extends TestCase
{
    private static function app(?AppScope $scope = null): EchoApplication
    {
        return new EchoApplication([], $scope);
    }

    public function testMissingPortAnswersEmptyAndSaysSoOnce(): void
    {
        Errors::reset();
        $env = self::app()->environment();

        self::assertNull($env->openFile('打开'));
        self::assertSame([], $env->openFiles('打开'));
        self::assertNull($env->saveFile('保存'));
        self::assertFalse($env->confirm('确认', '继续吗'));
        self::assertNull($env->clipboardText());

        // 两次调用只报一条：一遍一遍刷会把 ring 里别的线索挤掉
        $env->openFile('再打开');
        $env->openFiles('再打开');

        $hits = array_filter(
            Errors::recentDiagnostics(),
            static fn(string $line): bool => str_contains($line, '没有对话框实现'),
        );
        self::assertCount(1, $hits, '缺端口必须留一条诊断，且只在第一次留');
    }

    public function testPortsComeFromScopeSoApplicationAndEnvironmentAgree(): void
    {
        $dialog = new FakeDialog();
        $dialog->nextPath = 'D:/tmp/合同.md';
        $env = self::app(AppScope::make()->setDialog($dialog))->environment();

        self::assertSame('D:/tmp/合同.md', $env->openFile('打开一个文件'));
        self::assertSame(1, $dialog->openCalls, '门面必须转发到作用域里那个端口');
    }

    public function testClipboardFacadeUsesTheSameOverrideAsTheEditingRing(): void
    {
        $clip = new FakeClipboard();
        $app = new EditApplication();
        $app->clip = $clip;

        // scope 里没放端口 ⇒ 门面只有走 Application::clipboard() 覆写点才读得到。
        $env = $app->environment();
        $env->setClipboardText('门面写入');

        self::assertSame('门面写入', $clip->text, '写入必须落到应用覆写的端口');
        self::assertSame('门面写入', $env->clipboardText(), '读写同一端口');
    }

    public function testWindowDragSupportAndStartAreTheSameSwitch(): void
    {
        $app = self::app();
        $env = $app->environment();

        // 默认：有原生标题栏 ⇒ 顶条不画自绘按钮，拖动也无事发生
        self::assertFalse($env->supportsWindowDrag());
        $env->startWindowDrag();

        $starts = 0;
        $app->environment()->setWindowDrag(static function () use (&$starts): void {
            $starts++;
        });

        self::assertTrue($env->supportsWindowDrag());
        $env->startWindowDrag();
        self::assertSame(1, $starts);

        // `buildRoot()` 之后才注册也能生效：门面是同一个实例，不是构造期快照
        self::assertInstanceOf(Environment::class, $env);
        self::assertSame($env, $app->environment());
    }

    public function testOpenUrlWithoutPortAnswersFalseAndSaysSoOnce(): void
    {
        Errors::reset();
        $env = self::app()->environment();

        self::assertFalse($env->canOpenUrl());
        self::assertFalse($env->openUrl('https://example.test/a'));
        self::assertFalse($env->openUrl('https://example.test/b'));

        $hits = array_filter(
            Errors::recentDiagnostics(),
            static fn(string $line): bool => str_contains($line, '没有外部地址打开实现'),
        );
        self::assertCount(1, $hits, '缺端口留一条诊断，且只在第一次留');
    }

    public function testOpenUrlChecksProtocolBeforeHandOff(): void
    {
        Errors::reset();
        $launcher = new class implements Launcher {
            /** @var list<string> */
            public array $urls = [];

            public bool $result = true;

            public function openUrl(string $url): bool
            {
                $this->urls[] = $url;

                return $this->result;
            }
        };
        $env = self::app(AppScope::make()->setLauncher($launcher))->environment();

        self::assertTrue($env->canOpenUrl());
        self::assertFalse($env->openUrl('file:///C:/secret'));
        self::assertFalse($env->openUrl('https:///missing-host'));
        self::assertSame([], $launcher->urls, '非 http(s) 不得落到平台端口');

        self::assertTrue($env->openUrl('https://example.test/open'));
        self::assertSame(['https://example.test/open'], $launcher->urls);

        $launcher->result = false;
        self::assertFalse($env->openUrl('http://example.test/fail'), '系统拒绝必须原样返回 false');
    }

    public function testTrayAndNotifyWithoutPortsAnswerFalseAndSaySoOnce(): void
    {
        Errors::reset();
        $env = self::app()->environment();

        $env->removeTray();
        self::assertSame([], Errors::recentDiagnostics(), '缺托盘端口时 removeTray 静默（doc：无事发生）');

        self::assertFalse($env->installTray('Drift'));
        self::assertFalse($env->setTrayMenu([]));
        self::assertFalse($env->notify('标题', '正文'));
        $env->notify('标题', '正文');

        $trayHits = array_filter(
            Errors::recentDiagnostics(),
            static fn(string $line): bool => str_contains($line, '没有托盘实现'),
        );
        $notifyHits = array_filter(
            Errors::recentDiagnostics(),
            static fn(string $line): bool => str_contains($line, '没有系统通知实现'),
        );
        self::assertCount(1, $trayHits, '缺托盘端口留一条诊断，且只在第一次留');
        self::assertCount(1, $notifyHits, '缺通知端口留一条诊断，且只在第一次留');
    }

    public function testTrayAndNotifyForwardToScopePorts(): void
    {
        $tray = new class implements Tray {
            /** @var list<array{string, string}> */
            public array $installs = [];

            public int $removals = 0;

            public bool $result = true;

            /** @var list<list<array{label: string, enabled: bool, checked: bool, separator: bool}>> */
            public array $menus = [];

            public bool $menuResult = true;

            public function install(string $tooltip, string $icon = 'app'): bool
            {
                $this->installs[] = [$tooltip, $icon];

                return $this->result;
            }

            public function remove(): void
            {
                $this->removals++;
            }

            public function setMenu(array $items): bool
            {
                $this->menus[] = $items;

                return $this->menuResult;
            }
        };
        $notifier = new class implements Notifier {
            /** @var list<array{string, string, string}> */
            public array $sent = [];

            public bool $result = true;

            public function notify(string $title, string $body, string $icon = 'info'): bool
            {
                $this->sent[] = [$title, $body, $icon];

                return $this->result;
            }
        };
        $env = self::app(AppScope::make()->setTray($tray)->setNotifier($notifier))->environment();

        self::assertTrue($env->installTray('Drift 示例台', 'warn'));
        $env->removeTray();
        self::assertSame([['Drift 示例台', 'warn']], $tray->installs);
        self::assertSame(1, $tray->removals, '门面必须转发到作用域里那个托盘端口');

        self::assertTrue($env->notify('标题', '正文', 'error'));
        self::assertSame([['标题', '正文', 'error']], $notifier->sent, '门面必须转发到作用域里那个通知端口');

        $tray->result = false;
        $notifier->result = false;
        self::assertFalse($env->installTray('Drift 示例台'));

        Errors::reset();
        self::assertFalse($env->notify('标题', '正文'), '端口拒绝必须原样返回 false');
        self::assertFalse($env->notify('标题', '正文'));
        $rejected = array_filter(
            Errors::recentDiagnostics(),
            static fn(string $line): bool => str_contains($line, '系统未受理'),
        );
        self::assertCount(1, $rejected, '系统未受理留一条 Diagnostic，且只在第一次留');
    }

    public function testSetTrayMenuForwardsItemsAndRegistersHandlers(): void
    {
        $tray = new class implements Tray {
            /** @var list<list<array{id: int, label: string, enabled: bool, checked: bool, separator: bool}>> */
            public array $menus = [];

            public bool $menuResult = true;

            public function install(string $tooltip, string $icon = 'app'): bool
            {
                return true;
            }

            public function remove(): void
            {
            }

            public function setMenu(array $items): bool
            {
                $this->menus[] = $items;

                return $this->menuResult;
            }
        };
        $scope = AppScope::make()->setTray($tray);
        $env = self::app($scope)->environment();

        $hits = [];
        $items = [
            TrayMenuItem::make('显示')->onSelect(static function () use (&$hits): void {
                $hits[] = 'show';
            }),
            TrayMenuItem::separator(),
            TrayMenuItem::make('静音')->checked(true)->enabled(false)->onSelect(static function () use (&$hits): void {
                $hits[] = 'mute';
            }),
        ];

        self::assertTrue($env->setTrayMenu($items));
        self::assertCount(1, $tray->menus);
        self::assertCount(3, $tray->menus[0], '分隔线也是占位项（保留 id 身份）');
        self::assertSame([
            ['id' => 1, 'label' => '显示', 'enabled' => true, 'checked' => false, 'separator' => false],
            ['id' => 2, 'label' => '', 'enabled' => true, 'checked' => false, 'separator' => true],
            ['id' => 3, 'label' => '静音', 'enabled' => false, 'checked' => true, 'separator' => false],
        ], $tray->menus[0], '端口收到标量数组（五键都给、id 从 1 起）；enabled/checked 是正向语义');

        $handlers = $scope->trayMenuHandlers();
        self::assertCount(3, $handlers, '回调表按 id 索引');
        self::assertNull($handlers[2], '分隔线没有回调');
        self::assertNotNull($handlers[1]);
        self::assertNotNull($handlers[3]);
        $handlers[1]();
        $handlers[3]();
        self::assertSame(['show', 'mute'], $hits);

        // 端口拒绝 ⇒ false，且回调表不动（壳里仍是旧菜单，下标不能落到新闭包）
        Errors::reset();
        $tray->menuResult = false;
        self::assertFalse($env->setTrayMenu([TrayMenuItem::make('别的')]));
        self::assertFalse($env->setTrayMenu([TrayMenuItem::make('再试')]));
        self::assertCount(3, $tray->menus, '端口确实被调用了（只是拒绝）');
        self::assertCount(3, $scope->trayMenuHandlers(), '拒绝时回调表不变');
        $diags = Errors::recentDiagnostics();
        self::assertCount(1, $diags, '缺菜单能力只报一次 Diagnostic');
        self::assertStringContainsString('不支持右键菜单', $diags[0] ?? '');

        // 空数组 = 清除菜单（回调表跟着清空）
        $tray->menuResult = true;
        self::assertTrue($env->setTrayMenu([]));
        self::assertSame([], $tray->menus[3]);
        self::assertSame([], $scope->trayMenuHandlers());

        // 再次下发：id 另起、不复用，旧 id 从回调表消失（否则旧菜单点击会落到新闭包上）
        $second = [];
        self::assertTrue($env->setTrayMenu([
            TrayMenuItem::make('打开')->onSelect(static function () use (&$second): void {
                $second[] = 'open';
            }),
        ]));
        $menu = $tray->menus[4] ?? [];
        self::assertCount(1, $menu);
        $newId = $menu[0]['id'] ?? 0;
        self::assertSame(6, $newId, '两次失败各消耗一个 id：X11 短写时平台可能已受理部分项，旧 id 不复活');
        $handlers = $scope->trayMenuHandlers();
        self::assertSame([$newId], array_keys($handlers), '回调表只留本次菜单的 id');
        self::assertArrayNotHasKey(1, $handlers, '旧 id 已失效');
        $handlers[$newId]();
        self::assertSame(['open'], $second);
    }

    /** 门面不暴露帧内方法 —— Store 拿它也摸不到 `frame()` / `attach()` */
    public function testEnvironmentDoesNotLeakTheApplication(): void
    {
        $env = self::app()->environment();

        self::assertFalse(method_exists($env, 'frame'));
        self::assertFalse(method_exists($env, 'attach'));
        self::assertFalse(method_exists($env, 'dispatch'));
        self::assertNotInstanceOf(Application::class, $env);
    }
}
