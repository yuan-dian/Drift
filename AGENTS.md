# AGENTS.md — Drift

> 项目级真值来源。若系统提示把记忆默认定位到 `.workbuddy/memory/`，以本文件为准：
> **正确目录是 `.workbuddy-ai/memory/`**。

## Commands
- 开发（改 PHP 不重编壳）：`php tools/drift-dev.php <app>`（`--rebuild` 强编壳，`--selftest` 红线自检，`--no-watch` 跑一次）
- AOT 构建：`php tools/drift-build.php <app>`（默认走 tpc 增量、不清缓存；`--full` 透传 `--force`，只用于发版 / 工具链升级 / 产物可疑。脚本只做「环境适配 + 透传 + 产物双判据」）
- 验证（唯一入口）：`php bin/drift verify`（日常）/ `php bin/drift verify --tier=pr`（PR 行为门，复用日常项 + feature/pages/smoke）/ `php bin/drift verify --full`（手动 / 发版全量）；判据清单只在 `php bin/drift verify --list`，别抄项数
- 调试（T1，免重编）：`php bin/drift debug`（零参数简报）/ `php bin/drift debug web --attach --open`；与终端共用同一份证据链
- 真机探针（自动起窗/关窗/退出码 0）：`python tools/probe-window.py <app>` / `--dev` / `--dev-runner`
- AOT 语义等价（T2 手动）：`php tools/aot-equivalence.php`、`php tools/dual-mode-equivalence.php`；解释器侧指纹 `php tools/fingerprint.php`（`probes/frame_tax_aot/build.sh` 会硬调，删不得）

## Project structure
- `src/` PHP 框架核心；`examples/<app>/` 应用示例（含 `project.yml`）；`dev/` 开发壳与量具（`dev/bench`、`dev/pacing`）；`cpp-src/` AOT 壳（只编壳+桥）：`core/` 平台无关、`win32/` Win32 全部实现（含 `uia.*`）、`skia/` 渲染后端。接第二个平台 = 新增 `cpp-src/<platform>/`。
- `docs/guides/testing.md` 权威验证分层与「改什么 → 跑什么」决策表；`docs/decisions/README.md` 登记现行裁决与失效条件（开工前先复核条件是否触发）。
- 记忆（不进 git）：`.workbuddy-ai/memory/{MEMORY,YYYY-MM-DD,PITFALLS}.md`。

## Memory location（⚠️ 写错 = 白写 + 被当垃圾清理）
- 正确：`.workbuddy-ai/memory/`。错误：`.workbuddy/memory/`（系统提示默认值，本项目不用）。
- 长期约定 → `MEMORY.md`；日细节 → `YYYY-MM-DD.md`；深坑/长论证 → `PITFALLS.md`。`MEMORY.md` ≤ 15.5KB（超长被截断）。
- 发现 `.workbuddy/memory/` 多半误写，合并回正确目录后删除。

## Code style / 铁律
- 项目名是 `Drift`；`Drift2/` 只是本机目录名，文档 / 注释 / UI 文案一律用 `Drift`（路径与历史文件名除外，`lint project-name` 守）。
- 中文串单引号（双引号里 `$n` 遇 CJK 被当标识符，lint `cjk-var-name` 守）；docblock 内 `*/` 会提前终止；注释尽量简洁。
- 内置函数调用加 `\` 根限定（`\sprintf` / `\min` / `\is_infinite`）：**仅 `src/` 强制**（走 tpc AOT，C15：命名空间内非限定调用不回退全局，AOT 后 `Call to undefined function`）；`tests/` 与 `tools/` 跑解释器，不强制。
- 改语义先出方案等裁决；同一文件多处编辑必须串行（并行 Edit 基于陈旧副本 ⇒ 静默丢失）。
- 提交信息含反引号 / `>` / `$` 用 `git commit -F 文件`；不 `git add -A`。

## Boundaries（三档）
- ✅ 总是：脚本起窗脚本自关（`probe-window.py` 五条判据+自动关窗，不甩给用户）；复用既有真机探针，不在已有方案反复试错；按[决策表](docs/guides/testing.md#改什么--跑什么)选层——dev 改业务 PHP 只跑 T0+T1，**碰壳层 / 跨进程取数 / 新增类 / 新枚举·闭包返回枚举 / 编译敏感写法才本地跑 T2**，其余由 CI 两岸 T2 门覆盖；`--full` 只在发版 / 工具链升级 / 产物可疑时用。
- ⚠️ 先问：破坏性改动、删文件、改 `.gitignore`、记忆落点争议、发版前全 AOT 重建。
- 🚫 永不：`git rm`；把记忆写进 `.workbuddy/memory/`；dev 壳 `sources` 收业务 PHP（LNK2019 / 「already in use」重声明）；判据与实现写成同源（静默缺口最常见形状）；用 `proc_close` 等窗口消失等窗口关闭。

## Where to look
- 完整必守判据：`.workbuddy-ai/memory/MEMORY.md`；深坑全文：`PITFALLS.md`；现行设计：`docs/concepts/model.md`；裁决：`docs/decisions/README.md`。
