<?php
declare(strict_types=1);

namespace Drift\Dev\Lint;

/**
 * 全仓类表：FQN ⇒ 类信息 + 路径 ⇒ 类信息表，外加两个层级查询。
 *
 * ★ 为什么要有这一个类：`dead-subscription` / `nested-subscribe` / `non-box-decoration`
 *   这类规则都要"先建全仓类表再查"。各写一份 = 同一个口径有多个落点，
 *   改一处漏三处（本仓已为这类重复付过学费）。
 * ★ 与 `SourceQuery` 的分工：`SourceQuery` 管**单个文件内**的 token 结构
 *   （属性/方法体区间/继承表），本类管**跨文件**的符号解析与传递闭包。
 *   两者都不做语义推断 —— 推不出来的（如"这行读点是不是落在 `watch()` 回调里"）
 *   一律留给规则自己声明诚实边界，不在这里猜。
 */
final class ClassTable
{
    /**
     * @param array<string, array<string, mixed>> $all  FQN ⇒ 类信息
     * @param array<string, list<array<string, mixed>>> $byFile 根 + 路径 ⇒ 该类里的全部类
     */
    private function __construct(
        private readonly array $all,
        private readonly array $byFile,
    ) {
    }

    /**
     * 读**世界**不读受检（A132）：应用类 extends 框架类，只看受检那一半
     * 会让 `descendsFrom()` 认不出 `Widget` 家族 —— `nonbox-decoration` 之类整体失效。
     */
    public static function fromProject(Project $project): self
    {
        $all = [];
        $byFile = [];
        foreach ($project->world() as $file) {
            $infos = SourceQuery::classes($file);
            $byFile[self::keyOf($file)] = $infos;
            foreach ($infos as $info) {
                $all[$info['fqn']] = $info;
            }
        }

        return new self($all, $byFile);
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        return $this->all;
    }

    /**
     * 某个文件里声明的全部类。
     *
     * ★ 键含根：应用 `src/Foo.php` 与框架 `src/Foo.php` 的 `path()` 相同，
     *   只按路径存会互相覆盖（A132）。
     *
     * @return list<array<string, mixed>>
     */
    public function forFile(SourceFile $file): array
    {
        return $this->byFile[self::keyOf($file)] ?? [];
    }

    private static function keyOf(SourceFile $file): string
    {
        return $file->root() . "\0" . $file->path();
    }

    /**
     * `$seeds` 及其在本仓库内的全部子类型。
     *
     * ★ 与 `descendsFrom()` 的分工：那条问单个 FQN，这条一次给全集 ——
     *   `dead-subscription` 要的是"整个 `Subject` 家族里谁不记账"，
     *   逐类问会是 N 次闭包遍历。
     *
     * @param list<string> $seeds
     * @return array<string, true>
     */
    public function subtypesOf(array $seeds): array
    {
        $out = [];
        foreach ($seeds as $seed) {
            $out[$seed] = true;
        }
        foreach (array_keys($this->all) as $fqn) {
            foreach ($seeds as $seed) {
                if ($this->descendsFrom($fqn, $seed)) {
                    $out[$fqn] = true;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * `$fqn` 是否（传递地）继承/实现了 `$ancestor`。
     */
    public function descendsFrom(string $fqn, string $ancestor, bool $viaImplements = false): bool
    {
        $seen = [];
        $queue = [$fqn];

        while ($queue !== []) {
            $current = array_pop($queue);
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            if ($current === $ancestor) {
                return true;
            }
            $info = $this->all[$current] ?? null;
            if ($info === null) {
                continue;
            }
            foreach ($info['extends'] as $parent) {
                $queue[] = $parent;
            }
            if ($viaImplements) {
                foreach ($info['implements'] as $parent) {
                    $queue[] = $parent;
                }
            }
        }

        return false;
    }
}
