<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Routing;

use Drift\Dev\Smoke\LeafProbe;
use Drift\Diagnostics;
use Drift\Errors;
use Drift\Routing\NamedRoute;
use Drift\Routing\NavItem;
use Drift\Routing\NavigationAction;
use Drift\Routing\Route;
use Drift\Routing\RouteTable;
use Drift\Routing\Router;
use Drift\Widget\IconName;
use Drift\Widget\SizedBox;
use Drift\Widget\Widget;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 值对象路由 + Router 栈 + RouteTable 的核心契约。
 *
 * 重点钉住旧注解反射方案做不到的三件事：
 * ① 路由带参数且可序列化恢复；
 * ② 返回栈 / 前进 / 守卫（目标、来源、动作）/ 顶级导航替换；
 * ③ 同一路由类不同参数 = 不同 `key()` = RouteTable 工厂收到强类型路由对象。
 */
final class RouterTest extends TestCase
{
    #[Test]
    public function testNamedRouteRoundTrip(): void
    {
        $route = new NamedRoute('layout');
        self::assertSame('named', NamedRoute::kind());
        self::assertSame('named:layout', $route->key());
        self::assertSame(['kind' => 'named', 'id' => 'layout'], $route->toArray());
        self::assertEquals($route, NamedRoute::fromArray($route->toArray()));
    }

    #[Test]
    public function testRouterStackPushPopForwardReplaceReset(): void
    {
        $changes = [];
        $router = new Router(new NamedRoute('users'), static function (array $s) use (&$changes): void {
            $changes[] = $s;
        });
        self::assertSame('named:users', $router->current()?->key());
        self::assertFalse($router->canPop());
        self::assertFalse($router->canGoForward());

        self::assertTrue($router->push(new NamedRoute('signup')));
        self::assertTrue($router->push(new NamedRoute('settings')));
        self::assertCount(3, $router->stack());
        self::assertSame(2, $router->index());
        self::assertCount(2, $changes, 'onChange 只在真变更时触发');

        self::assertTrue($router->pop());
        self::assertSame('named:signup', $router->current()?->key());
        self::assertTrue($router->canGoForward());
        // push 截断前进历史（浏览器语义）
        self::assertTrue($router->push(new UserDetailRoute(7)));
        self::assertFalse($router->canGoForward());
        self::assertSame('named:signup', $router->stack()[1]->key());

        self::assertTrue($router->replace(new NamedRoute('layout')));
        self::assertSame('named:layout', $router->current()?->key());
        self::assertCount(3, $router->stack());
        self::assertTrue($router->reset(new NamedRoute('users')));
        self::assertCount(1, $router->stack());
        self::assertSame('named:users', $router->current()?->key());
        self::assertCount(6, $changes);
    }

    #[Test]
    public function testReplaceOnEmptyRouterStartsStack(): void
    {
        $router = new Router();
        self::assertTrue($router->replace(new NamedRoute('home')));
        self::assertSame('named:home', $router->current()?->key());
        self::assertSame(0, $router->index());
        self::assertFalse($router->canGoForward());
        self::assertSame([0], \array_keys($router->stack()));
        self::assertSame(0, $router->toArray()['index']);

        self::assertTrue($router->push(new NamedRoute('next')));
        self::assertCount(2, $router->stack());
        self::assertSame('named:next', $router->current()?->key());
    }

    #[Test]
    public function testReplaceWithSameRouteDoesNotNotify(): void
    {
        $changes = 0;
        $router = new Router(new NamedRoute('users'), static function (array $s) use (&$changes): void {
            ++$changes;
        });
        self::assertTrue($router->replace(new NamedRoute('users')));
        self::assertSame(0, $changes, '替换成同一路由不改状态，不触发 onChange');
        self::assertCount(1, $router->stack());
    }

    #[Test]
    public function testGuardsReceiveTargetFromAndAction(): void
    {
        $calls = [];
        $router = (new Router(new NamedRoute('users')))->guard(
            static function (Route $to, ?Route $from, NavigationAction $action) use (&$calls): ?Route {
                $calls[] = [
                    $to instanceof NamedRoute ? $to->id : $to->key(),
                    $from instanceof NamedRoute ? $from->id : null,
                    $action->value,
                ];

                return $to;
            }
        );

        self::assertTrue($router->push(new NamedRoute('signup')));
        self::assertTrue($router->replace(new NamedRoute('settings')));
        self::assertTrue($router->pop());
        self::assertTrue($router->forward());
        self::assertTrue($router->reset(new NamedRoute('users')));

        self::assertSame([
            ['signup', 'users', 'push'],
            ['settings', 'signup', 'replace'],
            ['users', 'settings', 'pop'],
            ['settings', 'users', 'forward'],
            ['users', 'settings', 'reset'],
        ], $calls, '守卫收到目标 / 来源 / 动作');
    }

    #[Test]
    public function testGuardCanBlockLeavingCurrentPage(): void
    {
        $router = (new Router(new NamedRoute('users')))->guard(
            static fn (Route $to, ?Route $from, NavigationAction $action): ?Route
                => $action === NavigationAction::Pop && $from instanceof NamedRoute && $from->id === 'signup'
                    ? null
                    : $to
        );
        self::assertTrue($router->push(new NamedRoute('signup')));
        self::assertFalse($router->pop());
        self::assertSame('named:signup', $router->current()?->key());
        self::assertCount(2, $router->stack());
    }

    #[Test]
    public function testGuardRedirectAppliesToPushAndPop(): void
    {
        $pushRouter = (new Router(new NamedRoute('users')))->guard(
            static fn (Route $to, ?Route $from, NavigationAction $action): ?Route
                => $to instanceof NamedRoute && $to->id === 'secret' ? new NamedRoute('login') : $to
        );
        self::assertTrue($pushRouter->push(new NamedRoute('secret')));
        self::assertSame('named:login', $pushRouter->current()?->key());

        $popRouter = (new Router(new NamedRoute('users')))->guard(
            static fn (Route $to, ?Route $from, NavigationAction $action): ?Route
                => $action === NavigationAction::Pop && $to instanceof NamedRoute && $to->id === 'users'
                    ? new NamedRoute('login')
                    : $to
        );
        self::assertTrue($popRouter->push(new UserDetailRoute(7)));
        self::assertTrue($popRouter->pop());
        self::assertSame('named:login', $popRouter->current()?->key(), 'pop 的守卫重定向要落到栈里');
        self::assertSame('named:login', $popRouter->stack()[0]->key());
    }

    #[Test]
    public function testArchivalRestoresParameterizedRoute(): void
    {
        $codecs = [
            UserDetailRoute::kind() => static fn (array $data): ?Route => UserDetailRoute::fromArray($data),
        ];
        $router = new Router(new NamedRoute('users'), null, $codecs);
        $router->push(new UserDetailRoute(42));
        $saved = $router->toArray();
        self::assertSame('user', $saved['stack'][1]['kind']);

        $restored = Router::fromArray($saved, new NamedRoute('users'), null, $codecs);
        self::assertSame($saved, $restored->toArray());
        self::assertInstanceOf(UserDetailRoute::class, $restored->current());
        self::assertSame(42, $restored->current()->userId);

        self::assertSame(
            'named:users',
            Router::fromArray(['stack' => 'bad', 'index' => 0], new NamedRoute('users'))->current()?->key(),
            '非法存档回首页，不让启动失败'
        );
        self::assertSame(
            'named:users',
            Router::fromArray(['stack' => [['kind' => 'unknown']], 'index' => 0], new NamedRoute('users'))
                ->current()?->key(),
            '未注册的 kind 回首页（不静默当 NamedRoute 解）'
        );
        self::assertSame(
            'named:signup',
            Router::fromArray(
                ['stack' => [['kind' => 'named', 'id' => 'signup']], 'index' => 99],
                new NamedRoute('users'),
            )->current()?->key(),
            'index 越界夹到最后一页'
        );
    }

    #[Test]
    public function testUnknownKindReportsDegradedDiagnostic(): void
    {
        Errors::reset();
        Diagnostics::reset();
        $router = Router::fromArray(['stack' => [['kind' => 'unknown']], 'index' => 0], new NamedRoute('home'));
        self::assertSame('named:home', $router->current()?->key());
        $diags = Errors::recentDiagnostics();
        self::assertCount(1, $diags, 'diags=' . \json_encode($diags, JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString('[DX] routing/decode', (string) ($diags[0] ?? ''));
        Errors::reset();
        Diagnostics::reset();
    }

    #[Test]
    public function testParameterizedRouteFactoryReceivesTypedRoute(): void
    {
        $seen = [];
        $table = RouteTable::make()
            ->named('users', static fn (): Widget => SizedBox::make())
            ->route(UserDetailRoute::class, static function (UserDetailRoute $route) use (&$seen): Widget {
                $seen[] = $route->userId;

                return SizedBox::make();
            });

        self::assertTrue($table->has(new UserDetailRoute(3)));
        self::assertTrue($table->has('users'));
        self::assertNotNull($table->build(new UserDetailRoute(3)));
        self::assertNotNull($table->build(new UserDetailRoute(4)));
        self::assertSame([3, 4], $seen);
        self::assertNotSame((new UserDetailRoute(3))->key(), (new UserDetailRoute(4))->key());
        self::assertSame(['users'], $table->namedIds());
        self::assertSame([UserDetailRoute::class], $table->routeClasses());
        self::assertSame(['users', UserDetailRoute::class], $table->names());
    }

    #[Test]
    public function testRouteTableNavItemsUsesOverrides(): void
    {
        $items = [
            new NavItem('layout', '布局 Layout', IconName::Square, LayoutNavPage::class, static fn (): Widget => SizedBox::make()),
            new NavItem('text', '文本 Text', IconName::Square, TextNavPage::class),
        ];
        $table = RouteTable::make()->navItems($items, [
            TextNavPage::class => static fn (): Widget => new LeafProbe(9.0),
        ]);

        self::assertSame(['layout', 'text'], $table->namedIds());
        self::assertSame([], $table->routeClasses());
        $plain = $table->build('layout');
        $overridden = $table->build('text');
        self::assertInstanceOf(SizedBox::class, $plain);
        self::assertInstanceOf(LeafProbe::class, $overridden);
        self::assertSame(9.0, $overridden->width);
    }

    #[Test]
    public function testNavItemDeclaresStaticIdentityAndFactory(): void
    {
        $item = new NavItem(
            'layout',
            '布局 Layout',
            IconName::Square,
            LayoutNavPage::class,
            static fn (): Widget => SizedBox::make(),
        );
        self::assertSame('named:layout', $item->route()->key());
        self::assertSame(LayoutNavPage::class, $item->pageClass);
        self::assertNotNull($item->build);
        self::assertSame('string', (string) (new \ReflectionProperty(NavItem::class, 'id'))->getType());
        self::assertTrue((new \ReflectionProperty(NavItem::class, 'id'))->isReadOnly());
    }
}

/** 带参数路由样板：值对象自身持有参数与序列化契约。 */
final readonly class UserDetailRoute implements Route
{
    public function __construct(public int $userId)
    {
    }

    public static function kind(): string
    {
        return 'user';
    }

    public function key(): string
    {
        return 'user:' . $this->userId;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['kind' => self::kind(), 'userId' => $this->userId];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self((int) ($data['userId'] ?? 0));
    }

    #[Test]
    public function testLastActionTracksSuccessfulNavigation(): void
    {
        $router = new Router(new NamedRoute('home'));
        self::assertNull($router->lastAction());
        self::assertTrue($router->push(new NamedRoute('users')));
        self::assertSame(NavigationAction::Push, $router->lastAction());
        self::assertTrue($router->pop());
        self::assertSame(NavigationAction::Pop, $router->lastAction());
        self::assertTrue($router->forward());
        self::assertSame(NavigationAction::Forward, $router->lastAction());
        self::assertTrue($router->replace(new NamedRoute('settings')));
        self::assertSame(NavigationAction::Replace, $router->lastAction());
        self::assertTrue($router->reset(new NamedRoute('home')));
        self::assertSame(NavigationAction::Reset, $router->lastAction());

        // 守卫拦下 / 栈底 pop 失败不改变最近动作
        $blocked = new Router(new NamedRoute('a'));
        $blocked->guard(static fn (): ?Route => null);
        self::assertFalse($blocked->push(new NamedRoute('b')));
        self::assertNull($blocked->lastAction());
        self::assertFalse($blocked->pop());
        self::assertNull($blocked->lastAction());

        // 冷启动恢复不携带动作
        $restored = Router::fromArray($router->toArray(), new NamedRoute('home'));
        self::assertNull($restored->lastAction());
    }
}

/** 仅用于验证 NavItem 静态链接的类名。 */
final class LayoutNavPage
{
}

/** 仅用于验证 NavItem 工厂覆写的类名。 */
final class TextNavPage
{
}
