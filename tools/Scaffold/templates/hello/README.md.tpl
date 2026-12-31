# {{APP_NAME}}

Drift 应用（`php bin/drift new` 生成）。

```bash
composer install
php vendor/bin/drift dev     # 开发态：改 PHP 即刻重启窗口
php vendor/bin/drift build   # AOT 构建：出可执行文件
```

入口 `main.php`，应用代码在 `src/`，组合根在 `bin/Bootstrap.php`，AOT 工程配置在 `project.yml`。
