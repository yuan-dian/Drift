<?php
declare(strict_types=1);

namespace Drift\Dev\Lint\Rules;

use Drift\Dev\Lint\Diagnostic;
use Drift\Dev\Lint\Project;
use Drift\Dev\Lint\Rule;
use Drift\Dev\Lint\SourceQuery;
use Drift\Dev\Lint\WidgetShape;

/**
 * 造盒只许走 `createRenderObject()` / `createRenderObjectFromState()`（A9）。
 *
 * 第二条造盒路径（`build()` 里 `new RenderX()`、抽到 helper 里造）有两个后果：
 * 一是"Widget → 盒"的映射不再可静态推导，二是每帧都可能造新盒（盒身份漂移，
 * 布局缓存与指针捕获一起失效）。后者由 smoke 的「无状态变化两帧盒身份稳定」兜住 ——
 * 那条只有真的跑两帧才看得见，静态判据管的是"路径唯一"这一半。
 *
 * ★ 只扫 `src/Widget/**` 里**类**的类体；特征里的造盒不在此列（特征方法不叫
 *   `createRenderObject`，收进来只会造假红）。
 */
final class BoxFactoryPath implements Rule
{
    public function name(): string
    {
        return 'box-factory-path';
    }

    public function serves(): string
    {
        return 'A9';
    }

    public function summary(): string
    {
        return 'src/Widget 内 `new Render*` 必须在 createRenderObject(FromState) 体内（单一造盒路径）';
    }

    public function check(Project $project): array
    {
        $shape = new WidgetShape($project);
        $found = [];

        foreach ($shape->files() as $file) {
            $tokens = $file->tokens();

            foreach ($file->classes() as $info) {
                if ($info['kind'] !== 'class') {
                    continue;
                }

                $bodies = [];
                foreach (WidgetShape::FACTORIES as $factory) {
                    $body = $info['methods'][$factory] ?? null;
                    if ($body !== null) {
                        $bodies[] = [(int) $body['start'], (int) $body['end']];
                    }
                }

                for ($i = (int) $info['bodyStart']; $i <= (int) $info['bodyEnd']; $i++) {
                    $tok = $tokens[$i] ?? null;
                    if (!is_array($tok) || $tok[0] !== T_NEW) {
                        continue;
                    }
                    $short = self::renderClassAfter($tokens, $i);
                    if ($short === null || self::withinAny($i, $bodies)) {
                        continue;
                    }
                    $found[] = new Diagnostic(
                        $this->name(),
                        Diagnostic::ERROR,
                        $file->path(),
                        (int) $tok[2],
                        sprintf(
                            '`new %s()` 不在 createRenderObject / createRenderObjectFromState 内'
                                . ' ⇒ 第二条造盒路径：盒不再由 Widget 的声明面唯一决定，且可能每帧造新盒',
                            $short,
                        ),
                    );
                }
            }
        }

        return $found;
    }

    /**
     * `new` 之后的类短名（只认 `Render*`）。
     *
     * @param list<mixed> $tokens
     */
    private static function renderClassAfter(array $tokens, int $newAt): ?string
    {
        $next = SourceQuery::nextIndex($tokens, $newAt + 1);
        if ($next === null || !is_array($tokens[$next])) {
            return null;
        }
        $tok = $tokens[$next];
        if ($tok[0] === T_STRING) {
            $short = $tok[1];
        } elseif (in_array($tok[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            $parts = explode('\\', ltrim($tok[1], '\\'));
            $short = end($parts);
        } else {
            return null;
        }

        return str_starts_with($short, 'Render') ? $short : null;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private static function withinAny(int $at, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($at >= $from && $at <= $to) {
                return true;
            }
        }

        return false;
    }
}
