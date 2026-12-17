# 裁决分卷：异步与资源

> 本卷只登记已拍板的结论；过程与战报进日志，失效条件被触发时先重开裁决再改代码。返回[裁决索引](README.md)。

## 异步与资源

| # | 主题 | 现行结论 | 失效条件 |
|---|---|---|---|
| N1 | 任务单元 | 任务必须是 `Job` 类，不是闭包；参数走 `FIELDS` 一份名单。 | 编译器能安全跨线程传递闭包且反射契约被替代。 |
| N2 | 异步资源基类 | 不建 `AsyncResourceState`；`AsyncValue::fold()` 四态穷尽是优势。 | 出现第二个真实资源消费者，且四态无法表达其状态。 |
| N3 | 取消风险 | 扇出取消用运行时诊断 `future/fanout-cancel`，不升级为持有即校验的 ownership。 | 出现第二个真实踩坑，诊断已不足以定位。 |
| N4 | 图片缓存 | 内存层用 LRU + 字节/条目双上限（默认 48 MiB / 256 条，命中移 MRU，单张超限不缓存）；磁盘层由组合根的可选 `cacheKey` 回调收敛签名 URL，写盘临时文件原子改名，损坏缓存自愈。不做同 URL 在途合并与磁盘容量淘汰。 | 并发同 URL 下载造成可测的带宽浪费，或磁盘目录在长跑中实际堆积告警，或内容失效无法用 `cacheKey` 表达。 |
| N5 | 编程式滚动动画 | `ScrollController::animateTo()` 是定时长 + 曲线的一条独立入口；`scrollTo` / `ensureVisible` / thumb 拖动保持"调完就到"。每帧位移走 State 的 `scrollBy`，用户一动即让位，不返回完成回调。论证见 `_legacy-docs` 下当日设计稿与工作日志。 | 出现需要不同中断语义的消费者，或两条入口互斥导致可复现的交互缺陷。 |
| N6 | UI 线程异步 HTTP | `AsyncHttp` 门面按 body 大小分流：小请求走帧内 curl_multi（`CurlMultiTransport`，每帧 `exec + select(0)`），multipart / 大 body 走进程池 `HttpRequestJob`；两条路共用 `Http::prepare()` / `finish()`，语义只一份。传输后端是 `HttpTransport` 接口，可换。这个分流替掉的是"所有 HTTP 都占 worker"和"为每个小请求配池大小"。 | 出现需要流式双向（WebSocket）或超大并发长连接的真实场景，帧内推进顶帧；或编译器支持 AOT 线程入口后 Swoole 后端能在真机跑通。 |
| N7 | 取消能真停 CPU | `CancelSupport` 四档按"能省多少活"递增，`ProcessTaskHost` 取最高档 `Killable`：在途任务的取消 = 杀掉独占它的 worker + 下帧补池。可行性来自 `pickIdle()` 保证每 worker 在途 ≤1 ⇒ 不连坐；复用超时清扫的 `dropWorker()`，不另造协议。取消不是失败（不投 `Failure` / 不 onError / Future 保持未结算）。**不做**任务内轮询取消标志的 cooperative 检查点：那要改行协议 + 每个 `NamedJob` 配合，而"杀执行单元"用现成设施就够。借鉴 Electron `utilityProcess.kill()` / JavaFX `Future.cancel(true)`。 | 出现"取消必须在任务内部优雅收尾（如回滚半写入的文件）"的真实需求 —— 那时才需要 cooperative 检查点；或一个 worker 允许并发多条在途，"杀 worker 不连坐"的前提不再成立。 |
| N8 | 退出时的任务收尾 | 组合根在**所有窗口关完**后由 `WindowSet::run()` 的 finally 调 `AppScope::dispose()` → `TaskHost::shutdown()`，**不再依赖进程退出时 fclose 管道**。三个后端的"停"语义各自声明：`SyncTaskHost` 空（无后台资源）；`ProcessTaskHost` **立即停**（先 `proc_terminate()` 再 `proc_close()`，因为 AOT 任务可能几分钟）；`ThreadTaskHost` **跑完再退**（`io_pool.cc` 的退出条件是"stop 且队列空"，原生 IO 任务短、中断在途请求没有收益）。要"跑完再退"的业务，自己在 `WindowSet` 的 `release` 闭包里 await 关键 `Future`，再让框架收尾。**不做**隐式等 worker 自然退出：worker 跑长任务时不读 stdin，UI 退出后它跑完才退 ⇒ 关窗后 CPU 还在烧、任务管理器留孤儿进程；且帧循环已停，`sweepTimeouts()` 不跑，卡死的 worker 永远不会被杀。 | 出现"关窗必须等上传完成"成为多数应用的默认期望（那时要引入 `shutdown(gracefulMs)`，而不是让每个业务自己 await）；或 `ProcessTaskHost` 的 terminate 实测会留下半写入的文件（那时要 cooperative 检查点，见 N7 的失效条件）；或 `ThreadTaskHost` 的 join 实测会被一个不响应的 HTTP 请求卡住超过数秒（那时要给它也加 terminate 或超时）。 |

---

返回[裁决索引](README.md)。
