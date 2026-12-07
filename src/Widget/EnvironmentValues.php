<?php
declare(strict_types=1);

namespace Drift\Widget;

/**
 * 沿树下行的一组**语境值**：locale、消息表、阅读方向，以及应用自定义的横切配置。
 *
 * ## 与主题的分工
 *
 * `ThemeData` 回答"画成什么样"（颜色、字号、间距），这里回答"在什么语境里"
 * （用哪种语言、从哪边读）。两者都随树继承，但互不牵连 —— 换主题不该重建
 * 只读 locale 的控件，反之亦然。
 *
 * ★ 密度 / 间距不在这里：它已经是主题的 `MetricToken`，搬过来会变成两份真相。
 *
 * ## 三条边界
 *
 * 1. **键是类名**（`Locale::class`），编译期常量。拼错拿不到值，不会静默错配到
 *    另一个类型上；也因此**值对象不要互相继承**，键取的是运行时类。
 *    接口槽（如 `Messages`）用 `withKey(Messages::class, $impl)` —— `of()` 存的是
 *    实现类，按接口名取不到。
 * 2. **不可变**：`with()` / `merge()` 返回新快照。子树覆盖靠 `EnvironmentScope`
 *    换快照，不写回父层 —— 兄弟节点看不见兄弟的改动。
 * 3. **不做向上查找**：值在挂载时已解析完，读是一次按键。没有 provider 链，
 *    也没有"最近的祖先是谁"这种问题。
 *
 * @api
 */
final readonly class EnvironmentValues
{
    /** @param array<class-string, object> $values */
    private function __construct(private array $values)
    {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * 按 `\get_class($value)` 索引；同键后写覆盖前写。
     *
     * 用 `get_class()` 而不是 `$value::class`：后者在 tpc 下对变量形式的支持
     * 不如字面量稳，而这里拿到的正是运行时类，语义一致。
     */
    public static function of(object ...$values): self
    {
        $map = [];
        foreach ($values as $value) {
            $map[\get_class($value)] = $value;
        }

        return new self($map);
    }

    /** 在本快照上覆盖若干值（不改自己）。 */
    public function with(object ...$values): self
    {
        $map = $this->values;
        foreach ($values as $value) {
            $map[\get_class($value)] = $value;
        }

        return new self($map);
    }

    /**
     * 按**显式键**覆盖一项，不改自己。
     *
     * 接口槽（`Messages` 这种）必须走这里：`of()` / `with()` 用运行时类做键，
     * 存进去的是 `ArrayMessages`，按 `Messages::class` 取是取不到的。
     */
    public function withKey(string $key, object $value): self
    {
        $map = $this->values;
        $map[$key] = $value;

        return new self($map);
    }

    /** `$other` 覆盖本快照（内层赢，与 `ThemeScope` 同一条语义）。 */
    public function merge(self $other): self
    {
        $theirs = $other->all();
        if ($theirs === []) {
            return $this;
        }

        $map = $this->values;
        foreach ($theirs as $key => $value) {
            $map[$key] = $value;
        }

        return new self($map);
    }

    /**
     * 按键取值；没有 ⇒ `null`。
     *
     * 缺失是**正常状态**（多数应用不装 i18n），不是错误 —— 回退由调用方决定。
     * 要区分"没装"与"装错类型"，先 `has()` 再断言，别在这里抛。
     */
    public function get(string $key): ?object
    {
        return $this->values[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->values[$key]);
    }

    /**
     * 整份快照（值拷贝）。
     *
     * ★ `merge()` 走这里读另一份快照，而不是直接摸 `$other->values` —— 跨实例
     *   访问 private 属性在 AOT 下没有编译期校验，走公开方法把这个不确定性去掉。
     */
    public function all(): array
    {
        return $this->values;
    }
}
