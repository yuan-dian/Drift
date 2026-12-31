<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Restoration;

use Drift\App\Restoration\RestorableValue;
use Drift\App\Restoration\RestorationBucket;
use Drift\App\Restoration\RestorationStore;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Errors;
use Drift\Routing\NamedRoute;
use Drift\Routing\Route;
use Drift\Routing\RouteTable;
use Drift\Widget\SizedBox;
use Drift\Widget\Widget;

/** 业务状态恢复：跨进程冷启动 + 容错分支 + 导航栈 + 带参路由。 */
final class RestorationTest extends SmokeTestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = (string) tempnam(sys_get_temp_dir(), 'drift-restore-');
        @unlink($this->path);   // store 构造要见到「文件不存在」
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function runScript(string $name): array
    {
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/' . $name, $this->path],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($proc)) {
            return [-1, '', 'proc_open 失败'];
        }

        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), trim($out), trim($err)];
    }

    /** P0-3 主判据：进程 A 写、进程 B 冷启动读，中间不共享任何内存。 */
    public function testColdStartAcrossProcesses(): void
    {
        [$a, , $errA] = $this->runScript('writer.php');
        check('进程 A 写入并退出 0', $a === 0, $errA);
        check('进程 A 真的产出了状态文件', is_file($this->path), $this->path);

        [$b, $out, $errB] = $this->runScript('reader.php');
        check('进程 B 冷启动退出 0', $b === 0, $errB);
        check(
            '四项全复原（表单 / 页面 / 滚动偏移 / 选中态），不靠同进程变量或内存单例',
            json_decode($out, true) === [
                'form' => '张三',
                'nav' => 'signup',
                'scroll' => 300,
                'selection' => [2, 5],
            ],
            $out . ' / ' . $errB,
        );

        $this->flushChecks();
    }

    public function testStoreBranches(): void
    {
        $empty = new RestorationStore('');
        $empty->bucket()->write('x', 1);
        $empty->persist();
        check('空路径 ⇒ 空操作（persist 早退，脏标志不清）',
            $empty->bucket()->read('x') === 1 && $empty->bucket()->isDirty());

        file_put_contents($this->path, '{not json');
        $bad = new RestorationStore($this->path);
        check('坏文件 ⇒ 空 bucket（静默降级，不中止启动）', $bad->bucket()->all() === []);

        file_put_contents($this->path, '{"v":99,"data":{"x":1}}');
        $wrong = new RestorationStore($this->path);
        check('版本不符 ⇒ 空 bucket', $wrong->bucket()->all() === []);

        $text = '{"v":1,"data":{"x":1}}';
        file_put_contents($this->path, $text);
        $loaded = new RestorationStore($this->path);
        $loaded->persist();
        check(
            '只装载不改动 ⇒ 不覆盖原文件（否则每次退出都白写一次）',
            (string) file_get_contents($this->path) === $text,
        );

        check(
            'isValue 拒绝对象 / INF，接受嵌套标量与数组',
            !RestorationBucket::isValue(new \stdClass())
                && !RestorationBucket::isValue(INF)
                && RestorationBucket::isValue(['a' => [1, true, null, 1.5, '中']]),
        );

        $view = new RestorableValue($loaded->bucket(), 'y', 'default');
        check('RestorableValue 未写入时给默认值', $view->value() === 'default');
        $view->set('z');
        check('RestorableValue 的 set 直接落进同一个 bucket', $loaded->bucket()->read('y') === 'z');
        $loaded->persist();
        check('persist 后清脏', !$loaded->bucket()->isDirty());
        $loaded->bucket()->write('y', 'z');
        check('与落盘值相同的写入不标脏（不会每次退出都白写）', !$loaded->bucket()->isDirty());
        check('落盘内容确实是 y=z', str_contains((string) file_get_contents($this->path), '"y": "z"'));

        $this->flushChecks();
    }

    /** 业务状态与窗口几何同一套原子写：成功无残留，失败报一条 Diagnostic 且保持脏 */
    public function testPersistIsAtomicAndKeepsDirtyOnFailure(): void
    {
        $store = new RestorationStore($this->path);
        $store->bucket()->write('k', 'v');
        $store->persist();
        check(
            '业务状态 · 原子写成功：内容落盘、无临时文件残留',
            str_contains((string) file_get_contents($this->path), '"k": "v"')
                && (glob($this->path . '.tmp.*') ?: []) === [],
        );

        $blocked = $this->path . '.blocked';
        mkdir($blocked);
        $failing = new RestorationStore($blocked);
        $failing->bucket()->write('k', 'v');
        Errors::reset();
        $threw = false;
        try {
            $failing->persist();
        } catch (\Throwable) {
            $threw = true;
        }
        check(
            '业务状态 · 替换失败：不抛异常、报一条 Diagnostic、保持脏、无临时残留',
            !$threw && count(Errors::recentDiagnostics()) === 1
                && $failing->bucket()->isDirty()
                && (glob($blocked . '.tmp.*') ?: []) === [],
            'threw=' . ($threw ? '1' : '0') . ' diag=' . count(Errors::recentDiagnostics()),
        );
        @rmdir($blocked);

        $this->flushChecks();
    }

    public function testTypedRouteTable(): void
    {
        $plain = RouteTable::make()->named('a', fn(): Widget => SizedBox::make()->width(10.0));
        check('named() 零参仍能 build', $plain->build('a') !== null);
        check('named() 收到 Route 对象也能 build', $plain->build(new NamedRoute('a')) !== null);

        $seen = [];
        $withArgs = RouteTable::make()->route(RestorationDetailRoute::class, function (RestorationDetailRoute $r) use (&$seen): Widget {
            $seen[] = $r->userId;

            return SizedBox::make();
        });
        check('route() 的工厂收到强类型路由对象',
            $withArgs->build(new RestorationDetailRoute(7)) !== null && $seen === [7]);

        $both = RouteTable::make()
            ->named('x', fn(): Widget => SizedBox::make())
            ->route(RestorationDetailRoute::class, fn(RestorationDetailRoute $r): Widget => SizedBox::make());
        check('has / names 覆盖两种注册形态', $both->has('x') && $both->has(new RestorationDetailRoute(9))
            && $both->names() === ['x', RestorationDetailRoute::class]);

        $this->flushChecks();
    }
}

/** 带参数路由值对象：存档往返不丢用户标识。 */
final readonly class RestorationDetailRoute implements Route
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
        return ['kind' => 'user', 'userId' => $this->userId];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self((int) ($data['userId'] ?? 0));
    }
}
