<?php
declare(strict_types=1);

namespace Drift\Widget;

use Drift\Errors;
use Drift\Layout\RenderFlex;

/**
 * 列表（key 必填）。
 *
 * ★ key 进 `make()` 必填而非可选 `->key()`：keyFn 的类型在签名里 ⇒ 编译器知道
 *   列表项有身份，漏传是 TypeError，不是运行期才发现 diff 错乱。
 * ★ 继承 `Flex`：`Each` 就是"由 items 生成子层的 Column"，spacing / 造盒 /
 *   diff / Element 全沿用，不必抄第二遍。
 * ★ 虚拟化是 `LazyColumn` 的事：`Each` 每帧造全部实例，成本线性；两者接口形状
 *   刻意一致，迁移只换类名。
 *
 * @api
 */
final class Each extends Flex
{
    /** @param callable(mixed): (string|int) $keyFn */
    private readonly \Closure $keyFn;

    /** @param callable(mixed): (string|int) $keyFn */
    public function __construct(callable $keyFn)
    {
        parent::__construct();
        $this->keyFn = \Closure::fromCallable($keyFn);
    }

    /** @param callable(mixed): (string|int) $keyFn */
    public static function make(callable $keyFn): self
    {
        return new self($keyFn);
    }

    /**
     * @param list<mixed> $items
     * @param callable(mixed): Widget $builder
     */
    public function items(array $items, callable $builder): static
    {
        $this->mutate();

        /** @var array<string, true> $seen key 查重 */
        $seen = [];
        $kids = [];

        foreach ($items as $item) {
            $key = ($this->keyFn)($item);

            // var_export 区分 `1` 与 `'1'` —— 与 Key::same "不做类型互转"同口径
            $tag = var_export($key, true);
            if (isset($seen[$tag])) {
                // 同层重复 Key ⇒ diff 复用错乱，绝不静默
                Errors::report(sprintf(
                    'Each 的 keyFn 产出了重复的 key %s —— 同层兄弟 key 必须唯一',
                    $tag,
                ));
            }
            $seen[$tag] = true;

            $kids[] = $builder($item)->key($key);
        }

        $this->kids = $kids;

        return $this;
    }

    /** @return list<Widget> */
    public function itemWidgets(): array
    {
        return $this->kids;
    }

    protected function isVertical(): bool
    {
        return true;
    }
}
