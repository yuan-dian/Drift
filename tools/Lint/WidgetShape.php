<?php
declare(strict_types=1);

namespace Drift\Dev\Lint;

/**
 * `src/Widget` 控件族的形状索引：类 / 特征 / 继承 / 读点。
 *
 * 三条规则共用（`box-factory-path` / `box-field-alignment` / `dead-widget-property`）：
 * 各建一份索引就是同一个口径有三个落点，改一处漏两处。
 *
 * ★ 索引只覆盖 `src/Widget/**`。这三条判据管的是**框架控件族**的内部约定，
 *   应用侧控件不在此列（它们的约束由全仓规则负责）。
 * ★ 读点按可见性取范围 —— 取窄会把"特征里读了"判成死（`Widget` 那 22 个字段），
 *   取宽会把别的类的同名字段当成读点（同名一死一活就静默变绿）。两头都有夹具钉着。
 */
final class WidgetShape
{
    public const PREFIX = 'src/Widget/';

    /** 合法造盒方法（小写）：无态 + 有态有盒无子 */
    public const FACTORIES = ['createrenderobject', 'createrenderobjectfromstate'];

    /** @var list<SourceFile> */
    private array $files = [];

    /** @var array<string, array{file: SourceFile, info: array<string, mixed>}> FQN ⇒ 声明 */
    private array $classes = [];

    /** @var array<string, array{file: SourceFile, info: array<string, mixed>}> 短名 ⇒ 特征声明 */
    private array $traits = [];

    /** @var array<string, list<string>> 父类 FQN ⇒ 直接子类 FQN */
    private array $children = [];

    public function __construct(Project $project)
    {
        foreach ($project->files() as $file) {
            if (!str_starts_with($file->path(), self::PREFIX)) {
                continue;
            }
            $this->files[] = $file;
            foreach ($file->classes() as $info) {
                if ($info['kind'] === 'trait') {
                    $this->traits[$info['name']] = ['file' => $file, 'info' => $info];
                    continue;
                }
                if ($info['kind'] !== 'class') {
                    continue;
                }
                $this->classes[$info['fqn']] = ['file' => $file, 'info' => $info];
                foreach ($info['extends'] as $parent) {
                    $this->children[$parent][] = $info['fqn'];
                }
            }
        }
    }

    /** @return list<SourceFile> */
    public function files(): array
    {
        return $this->files;
    }

    /** @return array<string, array{file: SourceFile, info: array<string, mixed>}> */
    public function classes(): array
    {
        return $this->classes;
    }

    /** @return list<string> 传递子类（不含自身） */
    public function descendants(string $fqn): array
    {
        $out = [];
        $frontier = $this->children[$fqn] ?? [];
        while ($frontier !== []) {
            $next = [];
            foreach ($frontier as $child) {
                if (isset($out[$child])) {
                    continue;
                }
                $out[$child] = true;
                $next = array_merge($next, $this->children[$child] ?? []);
            }
            $frontier = $next;
        }

        return array_keys($out);
    }

    /**
     * 一个类的可达读点：本类体 ∪ 特征（递归）[∪ 传递子类及其特征]。
     *
     * @return array<string, true>
     */
    public function reads(string $fqn, bool $withDescendants): array
    {
        $targets = $withDescendants ? array_merge([$fqn], $this->descendants($fqn)) : [$fqn];
        $reads = [];
        foreach ($targets as $target) {
            $decl = $this->classes[$target] ?? null;
            if ($decl === null) {
                continue;
            }
            $info = $decl['info'];
            $reads += SourceQuery::thisReads($decl['file'], (int) $info['bodyStart'], (int) $info['bodyEnd']);
            $reads += $this->traitReads($decl['file'], $info);
        }

        return $reads;
    }

    /**
     * 特征链上的读点（特征可以再 use 特征，队列而非递归）。
     *
     * @param array<string, mixed> $info
     * @return array<string, true>
     */
    private function traitReads(SourceFile $file, array $info): array
    {
        $reads = [];
        $queue = SourceQuery::traitUses($file, $info);
        $seen = [];
        while ($queue !== []) {
            $name = array_pop($queue);
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $trait = $this->traits[$name] ?? null;
            if ($trait === null) {
                continue;
            }
            $reads += SourceQuery::thisReads(
                $trait['file'],
                (int) $trait['info']['bodyStart'],
                (int) $trait['info']['bodyEnd'],
            );
            $queue = array_merge($queue, SourceQuery::traitUses($trait['file'], $trait['info']));
        }

        return $reads;
    }
}
