<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Widget;

use Drift\Text\ArrayMessages;
use Drift\Text\Locale;
use Drift\Text\Messages;
use Drift\Widget\Element;
use Drift\Widget\EnvironmentScope;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\Text;
use PHPUnit\Framework\TestCase;

/**
 * 语境值沿树下行：`childContext()` 换快照、`EnvironmentScope` 只换环境不换子层。
 *
 * 判据：① 子树拿得到；② 内层赢；③ 兄弟互不影响；④ 换语境不重建子树
 * （Element 身份不变，否则切语言会丢 State）。
 */
final class EnvironmentScopeTest extends TestCase
{
    public function testChildContextCarriesValues(): void
    {
        $scope = EnvironmentScope::make(
            EnvironmentValues::of(new Locale('en')),
            Text::make('hi'),
        );

        $child = $scope->childContext(smokeContext());

        self::assertSame('en', $child->locale()?->tag ?? null);
    }

    public function testInnerScopeWinsOverOuter(): void
    {
        $outer = EnvironmentScope::make(
            EnvironmentValues::of(new Locale('zh-CN')),
            Text::make('hi'),
        );
        $inner = EnvironmentScope::make(
            EnvironmentValues::of(new Locale('en')),
            Text::make('hi'),
        );

        $ctx = $inner->childContext($outer->childContext(smokeContext()));

        self::assertSame('en', $ctx->locale()?->tag ?? null);
    }

    public function testSiblingsDoNotSeeEachOther(): void
    {
        $base = smokeContext();
        $left = EnvironmentScope::make(EnvironmentValues::of(new Locale('en')), Text::make('a'));
        $right = EnvironmentScope::make(EnvironmentValues::of(new Locale('fr')), Text::make('b'));

        self::assertSame('en', $left->childContext($base)->locale()?->tag ?? null);
        self::assertSame('fr', $right->childContext($base)->locale()?->tag ?? null);
        // 父层快照没被任何一方写回
        self::assertNull($base->locale());
    }

    public function testChangingEnvKeepsChildElementIdentity(): void
    {
        $scope = EnvironmentScope::make(EnvironmentValues::of(new Locale('en')), Text::make('hi'));
        $root = $scope->createElement();
        $root->mount(null, smokeContext());

        $before = $this->onlyChild($root);
        self::assertSame('en', $before->context()->locale()?->tag ?? null);

        // 上层新增一个值：子树该复用同一批 Element（切语言不丢 State），
        // 且新值传得下来、scope 自己声明的 locale 仍然赢。
        $messages = new ArrayMessages(['hi' => 'Hello']);
        $root->applyContext(smokeContext()->withEnv(
            EnvironmentValues::empty()->withKey(Messages::class, $messages),
        ));

        $after = $this->onlyChild($root);
        self::assertSame($before, $after);
        self::assertSame('en', $after->context()->locale()?->tag ?? null);
        self::assertSame($messages, $after->context()->messages());
    }

    private function onlyChild(Element $root): Element
    {
        $child = null;
        $root->visitChildren(static function (Element $element) use (&$child): void {
            $child = $element;
        });

        self::assertInstanceOf(Element::class, $child);

        return $child;
    }
}
