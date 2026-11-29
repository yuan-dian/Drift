<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Debug;

use Drift\DevTools\Session\NodeContext;
use Drift\DevTools\View\NodeCard;
use Drift\DevTools\View\Props;
use Drift\DevTools\View\Web;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Web 视图与宿主之间的契约：段名、接口、四态三项都必须双向闭合。
 *
 * 页面出错的方式是静默的 —— 少一段、接口改名、状态没措辞都不抛异常，
 * 只会少一块内容，或把机器码直接印给读者。浏览器里的渲染正确性不在这里
 * （见 docs/guides/testing.md 的人工清单），这里只钉住"改了一边、另一边没跟上"。
 */
final class WebViewContractTest extends TestCase
{
    /** @var array<string, string>|null */
    private static ?array $cache = null;

    /** @return array<string, string> 文件短名 => 源码（JS 已去行注释） */
    private static function sources(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $view = \dirname((string) (new ReflectionClass(NodeCard::class))->getFileName());

        $js = (string) \file_get_contents($view . '/web/app.js');
        // 注释里会提到接口名（"阈值来自 /api/brief"），不剥掉就会把说明文字当调用。
        $js = (string) \preg_replace('~(?<!:)//[^\n]*~', '', $js);

        self::$cache = [
            'js'      => $js,
            'web'     => (string) \file_get_contents((string) (new ReflectionClass(Web::class))->getFileName()),
            'context' => (string) \file_get_contents((string) (new ReflectionClass(NodeContext::class))->getFileName()),
            'props'   => (string) \file_get_contents((string) (new ReflectionClass(Props::class))->getFileName()),
        ];

        return self::$cache;
    }

    /** @return list<string> 终端与页面共用的段名 */
    private static function sections(): array
    {
        $const = (new ReflectionClass(NodeCard::class))->getReflectionConstant('LABELS');
        $labels = $const === false ? [] : (array) $const->getValue();

        return \array_keys($labels);
    }

    public function testEverySectionHasAConsumerOnThePage(): void
    {
        $js = self::sources()['js'];

        foreach (self::sections() as $name) {
            self::assertMatchesRegularExpression(
                "~card,\\s*'" . \preg_quote($name, '~') . "'~",
                $js,
                "服务端有 `{$name}` 段，页面没有取它：加段时只改了 NodeCard，页面会少一块且不报错",
            );
        }
    }

    public function testPageAsksOnlyForSectionsThatExist(): void
    {
        $js = self::sources()['js'];
        $known = self::sections();

        self::assertSame([], \array_values(\array_diff(self::called($js), $known)), '页面取了一个服务端没有的段名');
    }

    public function testEveryEndpointOnThePageIsServed(): void
    {
        $js = self::sources()['js'];
        $web = self::sources()['web'];

        $served = self::served($web);
        self::assertNotSame([], $served, '没从 Web::route() 里找到任何 /api 路由');

        \preg_match_all('~/api/[a-z0-9/-]+~i', $js, $n);

        $missing = \array_values(\array_unique(\array_diff($n[0], $served)));
        self::assertSame([], $missing, '页面调用了宿主没挂的接口：改名只改了一边，面板会一直空着');
    }

    /**
     * 源码面板：页面拼的查询串与服务端读的参数名必须一致。
     *
     * 路径闭合管不到参数名 —— `/api/source` 两边都在，但页面发 `?path=`、服务端读
     * `file` 时，返回的是 400「需要 file 与非零 line」，而页面会把它渲染成
     * "读不到这段源码"，看起来像源码索引坏了。
     */
    public function testSourceSnippetSendsTheParamsTheRouteReads(): void
    {
        $js = self::sources()['js'];
        $web = self::sources()['web'];

        self::assertMatchesRegularExpression(
            '~/api/source\?file=[^`"\']*&line=~',
            $js,
            '页面调 /api/source 时没同时带 file 与 line',
        );
        self::assertMatchesRegularExpression("~\\\$query\\['file'\\]~", $web, '服务端没读 file');
        self::assertMatchesRegularExpression("~\\\$query\\['line'\\]~", $web, '服务端没读 line');
    }

    /**
     * 属性段的服务端结构与页面读的键必须一致。
     *
     * 属性视图从"每行带 owner 的平铺表"改成"按 owner 分组"后，页面若还读
     * `propsView.rows` 不会报错，只会永远渲染成"反射读不到"—— 一个静默的空面板。
     */
    public function testPropsGroupsAreWhatThePageReads(): void
    {
        $js = self::sources()['js'];
        $props = self::sources()['props'];

        self::assertMatchesRegularExpression("~'groups'\\s*=>~", $props, 'Props::rows() 不再给 groups');
        self::assertMatchesRegularExpression('~view\.groups~', $js, '页面没读 propsView.groups');
        self::assertDoesNotMatchRegularExpression('~view\.rows~', $js, '页面还在读 propsView.rows（服务端已改成 groups）');
    }

    public function testEveryServerStateHasWordingOnThePage(): void
    {
        $js = self::sources()['js'];
        $context = self::sources()['context'];

        \preg_match_all("~'status'\\s*=>\\s*'([a-z]+)'~", $context, $m);
        $states = \array_values(\array_unique($m[1]));
        self::assertNotSame([], $states, '没从 NodeContext 里找到任何状态取值');

        self::assertSame(1, \preg_match('~const STATUS_PREFIX = \{(.*?)\};~s', $js, $block), '页面缺 STATUS_PREFIX 表');
        $table = $block[1];

        foreach ($states as $state) {
            self::assertMatchesRegularExpression(
                '~\\b' . $state . "\\s*:~",
                $table,
                "服务端会给出 `{$state}`，页面没有对应前缀：三种非 ok 的状态会长得一模一样",
            );
        }

        foreach (['empty', 'unavailable', 'error'] as $state) {
            self::assertSame(
                1,
                \preg_match('~\\b' . $state . "\\s*:\\s*'([^']+)'~", $table, $one),
                "`{$state}` 的前缀是空串：它就不是前缀了",
            );
        }
    }

    public function testPageBuildsNoHtmlFromStrings(): void
    {
        $js = self::sources()['js'];

        foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function'] as $sharp) {
            self::assertStringNotContainsString(
                $sharp,
                $js,
                "页面用了 `{$sharp}`：内容全部来自证据包，拼字符串等于把数据当代码",
            );
        }
    }

    /**
     * 宿主真正挂出的路径。只扫 `route()` 方法体：注释里写 `'/api/foo'` 不是路由，
     * 按全文扫会让页面调了一个不存在的接口却假通过。
     *
     * @return list<string>
     */
    private static function served(string $web): array
    {
        $start = \strpos($web, 'public function route(');
        if ($start === false) {
            return [];
        }
        $end = \strpos($web, 'private function ', $start);
        $body = $end === false ? \substr($web, $start) : \substr($web, $start, $end - $start);
        \preg_match_all("~'(/api/[a-z0-9/-]+)'~i", $body, $m);

        return \array_values(\array_unique($m[1]));
    }

    /** @return list<string> 页面里 `card, 'x'` 形式的段名 */
    private static function called(string $js): array
    {
        \preg_match_all("~card,\\s*'([a-z-]+)'~", $js, $m);

        return \array_values(\array_unique($m[1]));
    }
}
