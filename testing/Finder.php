<?php
declare(strict_types=1);

namespace Drift\Testing;

use Drift\Layout\RenderText;
use Drift\Widget\Button;
use Drift\Widget\Element;
use Drift\Widget\Semantics\SemanticsSpec;
use Drift\Widget\Text;

/**
 * 按**可见语义**查控件树：文本、身份、类型、无障碍名。
 *
 * 不按渲染盒或内部字段查 —— 那是实现细节，换一次布局就要改测试。
 *
 * ★ `text()` 认三种来源：`Text::content()`、`Button::label()`（按钮标签是控件
 *   **字段**，由渲染盒自己画，树里没有 `Text` 子节点），以及**叶子产盒**的
 *   `RenderText` —— `LiveText` 没有 `build()`，文字只在盒里。
 *
 * @api experimental
 */
final class Finder
{
    /** @param string $kind text|key|type|semantics */
    private function __construct(
        private readonly string $kind,
        private readonly string|int $value,
    ) {
    }

    public static function text(string $text): self
    {
        return new self('text', $text);
    }

    public static function key(string|int $key): self
    {
        return new self('key', $key);
    }

    /** @param class-string $class */
    public static function type(string $class): self
    {
        return new self('type', $class);
    }

    /** 按无障碍名找（控件须声明 `SemanticsSpec::$name`） */
    public static function semantics(string $name): self
    {
        return new self('semantics', $name);
    }

    public function matches(Element $element): bool
    {
        $widget = $element->widget();

        switch ($this->kind) {
            case 'text':
                if ($widget instanceof Text) {
                    return $widget->content() === $this->value;
                }

                if ($widget instanceof Button) {
                    return $widget->label() === $this->value;
                }

                // 叶子产盒的文本。有子节点的不看盒：`effectiveBox()` 会取到第一个
                // 子的盒，父与子会把同一段文字各算一次。
                if ($element->childCount() > 0) {
                    return false;
                }

                $box = $element->effectiveBox();

                return $box instanceof RenderText && $box->content() === $this->value;

            case 'key':
                $identity = $widget->identity();

                return $identity !== null && $identity->value === $this->value;

            case 'type':
                return $widget instanceof $this->value;

            case 'semantics':
                $spec = $widget->semanticsSpec();

                return $spec instanceof SemanticsSpec && $spec->name === $this->value;
        }

        return false;
    }

    /** 先序全部命中（含根） */
    public function all(Element $root): array
    {
        $out = [];
        $walk = function (Element $e) use (&$walk, &$out): void {
            if ($this->matches($e)) {
                $out[] = $e;
            }
            $e->visitChildren($walk);
        };
        $walk($root);

        return $out;
    }

    public function first(Element $root): ?Element
    {
        $out = $this->all($root);

        return $out === [] ? null : $out[0];
    }

    public function count(Element $root): int
    {
        return \count($this->all($root));
    }
}
