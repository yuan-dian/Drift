<?php
declare(strict_types=1);

namespace Drift\App\Io;

use Drift\Async\Future;

/**
 * 网络中间件 —— 业务侧的请求 / 响应拦截入口。
 *
 * ## 只挂在异步门面（AsyncHttp）
 *
 * Job 里直接调 `Http::get()` 的路径不经过这里：worker 进程只跑 `jobs()`，
 * 不执行应用的 `start()`，UI 侧注册的中间件在 worker 里根本不存在。要拦截
 * 请走 `AsyncHttp`；这条边界写进调试文档，不假装覆盖。
 *
 * ## 洋葱模型
 *
 * `handle()` 收到当前请求与"下一环"，调 `$next($request)` 继续。不调就是短路
 * （mock / 离线响应），返回值仍是一条 Future；短路会被记成 `mock`，不会被
 * 伪装成一次真实的网络往返。响应改写直接在返回的 Future 上 `then()`，
 * `HttpResponse` 的 `with*` 返回新值对象。
 *
 * @api
 */
interface HttpMiddleware
{
    /**
     * @param callable(HttpRequest): Future $next 下一环；不调 = 短路
     */
    public function handle(HttpRequest $request, callable $next): Future;
}
