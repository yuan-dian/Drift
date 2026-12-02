# `dev/` 内部工具

这里放框架维护者用的开发态壳与量具，不是应用示例。给应用开发者看的示例在 [`examples/`](../examples/)。

| 路径 | 作用 | 产物 |
|---|---|---|
| `dev/`（根工程） | 开发态 AOT 壳：壳静态编译，业务 PHP 运行期动态加载 | `dev.exe` |
| [`bench/`](bench/) | v7 阶段 0 微基准：装箱 / 阶段耗时 | `bench.exe` + `build/bench-out.txt` |
| [`pacing/`](pacing/) | 帧节奏量具：真窗口量 `waitEvents()` 间隔分布 | `pacing.exe` + `build/pacing-out.txt` |

## 构建

```bash
php tools/drift-build.php dev
php tools/drift-build.php bench
php tools/drift-build.php pacing
```

开发壳由 `php tools/drift-dev.php <app>` 驱动；日常改 `examples/<app>/src/` 下的 PHP 不需要重编壳。
