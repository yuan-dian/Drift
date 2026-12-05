<?php
declare(strict_types=1);

namespace Drift\Dev\Build;

/**
 * Web 调试页前后端**清单对账**的判据本体。
 *
 * `Web::route()` 的 match 与前端 `app.js` 的 fetch 是两份手写清单：后端多条路由
 * 永远 404 不报错，前端多调一条要点到按钮才炸。同样的漂移也发生在 `index.html`
 * 的 id 与 `getElementById()` 之间。四条判据加两条防退化断言都在这里，脚本只做 IO。
 *
 * ★ 解析用正则不用词法：路由表就是字面量清单，上词法是把简单问题做复杂；
 *   写歪到正则认不出的形态宁可报红让人看。
 */
final class WebRoutes
{
    /** @return array<string, string> 路径 => 理由（只给外部消费者开的接口） */
    public static function externalRoutes(): array
    {
        return [];
    }

    /**
     * 只看 `route()` 方法体：match arm 的路径字面量 + 提前返回的 `$path === '/api/x'`。
     *
     * @return list<string>
     */
    public static function parseRoutes(string $php): array
    {
        $start = \strpos($php, 'public function route(');
        if ($start === false) {
            return [];
        }
        $end = \strpos($php, 'private function ', $start);
        $body = $end === false ? \substr($php, $start) : \substr($php, $start, $end - $start);

        $routes = [];
        if (\preg_match_all("~'(/[^']*)'~", $body, $m)) {
            foreach ($m[1] as $path) {
                $routes[] = $path;
            }
        }
        if (\preg_match_all("~\\\$path === '(/[^']*)'~", $body, $m)) {
            foreach ($m[1] as $path) {
                $routes[] = $path;
            }
        }

        return \array_values(\array_unique($routes));
    }

    /** @return list<string> */
    public static function parseAssets(string $php): array
    {
        $files = [];
        if (\preg_match_all("~\\\$this->asset\('([^']+)'~", $php, $m)) {
            foreach ($m[1] as $name) {
                $files[] = $name;
            }
        }

        return \array_values(\array_unique($files));
    }

    /**
     * 扫全文而不是只扫 `fetch()`：路径常拼在模板串里或先存进变量。多认只会让
     * 死路由更难藏，方向是对的。
     *
     * @return list<string>
     */
    public static function parseRefs(string $js): array
    {
        $refs = [];
        if (\preg_match_all('~/api/[a-z0-9/-]*~', $js, $m)) {
            foreach ($m[0] as $path) {
                $refs[] = \rtrim($path, '/');
            }
        }

        return \array_values(\array_unique($refs));
    }

    /** @return list<string> */
    public static function parseIds(string $js): array
    {
        $ids = [];
        if (\preg_match_all("~getElementById\\('([^']+)'\\)~", $js, $m)) {
            foreach ($m[1] as $id) {
                $ids[] = $id;
            }
        }

        return \array_values(\array_unique($ids));
    }

    /**
     * 反向不查：`#stage` / `#side` 这些是布局锚点，本就不需要 JS 碰。
     *
     * @return list<string>
     */
    public static function parseHtmlIds(string $html): array
    {
        $ids = [];
        if (\preg_match_all('~\\bid="([^"]+)"~', $html, $m)) {
            foreach ($m[1] as $id) {
                $ids[] = $id;
            }
        }

        return \array_values(\array_unique($ids));
    }

    /**
     * @param list<string>          $routes
     * @param list<string>          $refs
     * @param array<string, string> $external
     * @return list<string>
     */
    public static function diffRoutes(array $routes, array $refs, array $external): array
    {
        $api = [];
        foreach ($routes as $path) {
            if (\str_starts_with($path, '/api/')) {
                $api[] = $path;
            }
        }
        $refs = \array_flip($refs);
        $errors = [];

        foreach ($api as $path) {
            if (!isset($refs[$path]) && !isset($external[$path])) {
                $errors[] = "死路由：{$path} 后端有、前端一次都没引用（要么接上，要么删掉，要么进 externalRoutes 写明理由）";
            }
        }
        $known = \array_flip($api);
        foreach (\array_keys($refs) as $path) {
            if (!isset($known[$path])) {
                $errors[] = "断链：前端在调 {$path}，后端路由表里没有它";
            }
        }

        return $errors;
    }

    /**
     * @param list<string> $refs
     * @param list<string> $defined
     * @return list<string>
     */
    public static function diffIds(array $refs, array $defined): array
    {
        $ok = \array_flip($defined);
        $errors = [];
        foreach ($refs as $id) {
            if (!isset($ok[$id])) {
                $errors[] = "断链：前端 getElementById('{$id}')，index.html 里没有这个 id（取名不报错，页面白屏）";
            }
        }

        return $errors;
    }

    /**
     * 三张表都非空是对账的前提：解析器跟不上新写法时它们会同时变空，下游一条错也
     * 挑不出来 —— 与 `CheckReport` 的 items 非空不变量同一条。
     *
     * @return list<string>
     */
    public static function auditNonEmpty(array $routes, array $refs, array $ids): array
    {
        $errors = [];
        foreach (['后端路由' => $routes, '前端 /api 引用' => $refs, '元素 id' => $ids] as $what => $rows) {
            if ($rows === []) {
                $errors[] = "{$what}解析出 0 条 —— 解析器退化了，这份绿没有含义";
            }
        }

        return $errors;
    }

    /**
     * @param list<string>       $assets
     * @param list<string>       $routes
     * @param callable(string): bool $exists
     * @return list<string>
     */
    public static function auditAssets(array $assets, array $routes, callable $exists): array
    {
        $errors = [];
        foreach ($assets as $name) {
            if (!$exists($name)) {
                $errors[] = "asset 缺文件：{$name}（Web.php 里在 serve 它，web/ 下没有）";
            }
        }

        // 既不是 /api/ 也不是 asset() 吐出的路径 ⇒ 有人加了路由忘了登记来源。
        $known = \array_flip($assets);
        foreach ($routes as $path) {
            if (\str_starts_with($path, '/api/') || $path === '/' || isset($known[\ltrim($path, '/')])) {
                continue;
            }
            $errors[] = "未归类路由：{$path}（既不是 /api/ 也不是 asset() 吐的文件）";
        }

        return $errors;
    }
}
