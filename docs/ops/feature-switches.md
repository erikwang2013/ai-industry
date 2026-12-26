# 业务关停开关（Feature / Kill Switch）运维手册

对应实现：`config/features.php`、`App\Domain\Feature\FeatureFlagService`、`EnsureFeatureEnabled` 中间件、`FeatureFlagAdminController`、`feature:list`/`feature:set`。

## 1. 生效规则

每个开关的生效值 = **环境急停** AND **租户开关**：

| 层级 | 位置 | 说明 |
|------|------|------|
| 环境急停 | `.env` 的 `FEATURE_<KEY>_ENABLED`（如 `FEATURE_LLM_ENABLED=false`） | 默认 `true`；设为 `0/false/off/no/disabled` 时强制关闭，租户不可覆盖，用于全站紧急止损 |
| 租户开关 | B14 配置 `feature.<key>.enabled`（布尔，默认 `true`） | 按租户关闭/恢复；通过管理 API 或 CLI 修改，写入 B12 审计 |
| 灰度比例 | B14 配置 `feature.<key>.rollout_percent`（整数 0..100，默认 `100`） | 按 `sha256(key:tenant_id)` 确定性分桶；仅影响未关闭的租户开关，用于租户级灰度放量 |
| `BACKUP_ENABLED` | `.env`（默认 `1`） | 备份脚本专用总开关，对应 `backup` 能力；`0/false/off` 时 `backup.sh` 记录 `backup skipped` 并正常退出 |

生效顺序：环境急停 `false` → 租户关闭 `false` → 灰度未命中（`in_rollout=false`）→ 生效；管理 API 返回 `rollout_percent`、`in_rollout`，`source` 为 `env` / `tenant` / `rollout` / `default`。

关闭效果：API 返回 HTTP 503 `{"code":"FEATURE_DISABLED","message":...,"errors":{"feature":"<key>"}}`；Web/H5/管理端返回 503；管理命令、队列任务与事件处理在服务层跳过（如自动化/通知跳过并记录 `feature_disabled`），不产生半提交数据。

## 2. 开关清单（18 项）

| key | 名称 | 类别 | 拦截范围 |
|-----|------|------|----------|
| `llm` | 大模型网关 | ai | `LlmManager::chat/test`、`/api/v1/llm/*`、管理端 LLM 配置 API |
| `automation` | 自动化引擎 | automation | 事件扫描/定时规则执行（`automation` 中间件、命令） |
| `notifications` | 通知引擎 | notification | 模板/发件箱/发送（`SendNotificationJob` 跳过）、通知管理 API |
| `agents` | Agent 运行时 | ai | `AgentRunner::run`、Agent 运行/版本 API、`RunAgentJob` |
| `qa` | AI 问答 | ai | `QaService::ask`、`/api/v1/qa/*` |
| `tools` | Agent 工具网关 | ai | `ToolGateway::invoke`（返回结构化 `FEATURE_DISABLED`） |
| `dashboards` | 看板查询 | analytics | `DashboardQueryService`、`/api/v1/dashboards*` |
| `import` | CSV 导入 | data | `ImportService` 模板/预览/提交、导入 API |
| `data_requests` | 数据主体请求 | governance | `DataRequestService`、`/api/v1/data-requests*` 及处理命令 |
| `retention` | 留存扫描 | governance | `RetentionService`、留存扫描/汇总 API 与命令 |
| `archive_export` | 归档导出 | archive | `ArchiveExportService::export`、归档导出 API |
| `archive` | 归档查询/清理 | archive | `ArchiveQueryService`、归档查询与清理 API/命令 |
| `pack_upgrade` | 行业包升级/回滚 | pack | `PackUpgradeService`、升级管理 API、`pack:upgrade/rollback` |
| `pack_switch` | 行业包受控切换 | pack | `PackSwitchService::create`、切换管理 API、`pack:switch` |
| `tenant_init` | 租户初始化/选行业 | platform | 租户向导/初始化 API 与管理端向导 |
| `admin_panel` | 管理端 | ui | Filament `/admin` 全部页面（返回 503） |
| `h5` | H5 | ui | `/h5` SPA 入口（返回 503） |
| `backup` | 备份 | ops | `scripts/ops/backup.sh`（`BACKUP_ENABLED=0` 跳过） |

## 3. 查看与设置

```bash
# CLI 查看某租户全部开关（含 env/tenant/effective/source/status）
php artisan feature:list --tenant=<id|tenant_code>
php artisan feature:list --tenant=<id|tenant_code> --json

# CLI 关闭/开启（on|off|true|false|1|0）
php artisan feature:set dashboards off --tenant=<id|tenant_code>
php artisan feature:set dashboards on --tenant=<id|tenant_code>

# 设置灰度比例（0..100；确定性按租户分桶，无需重启）
php artisan feature:set dashboards on --rollout=25 --tenant=<id|tenant_code>

# 管理 API（需 admin:config:read / admin:config:write）
curl -H "Authorization: Bearer <token>" "$APP_URL/api/v1/admin/features?tenant_id=1"
curl -X PUT -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"enabled":false,"rollout_percent":100}' "$APP_URL/api/v1/admin/features/dashboards"

# 或只调整灰度比例
curl -X PUT -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"rollout_percent":50}' "$APP_URL/api/v1/admin/features/dashboards"
```

管理 API 返回每项 `env_enabled`、`tenant_enabled`、`rollout_percent`、`in_rollout`、`effective`、`source`（`env`/`tenant`/`default`）与 `status`；修改经 `ConfigService` 写 B12 审计。管理端系统配置页与公开 API 均校验 `feature.<key>.enabled` 布尔值与已知 key。

## 4. 应急流程与恢复

1. **全站急停**：在 `.env` 设置 `FEATURE_<KEY>_ENABLED=false`，执行 `php artisan config:clear`（如启用配置缓存则 `config:cache`）；生效后租户无法自行恢复。
2. **单租户止损**：`php artisan feature:set <key> off --tenant=<tenant>` 或管理 API；确认无新请求/任务进入后排查。
3. **恢复**：开启前确认依赖（如 LLM 供应商密钥、队列 worker 已重启加载新配置）；用 `feature:list` 核对 `effective=true`，再以健康检查与关键 API 验证。
4. **审计**：每次开关变更均可在操作日志中按 `config.set` 与 `config_key=feature.<key>.enabled` 检索。
5. **注意**：`config:cache` 后修改 `.env` 需重新缓存；`FEATURE_*` 未出现在历史配置缓存时以当前环境读取为准（服务直接检查 `$_ENV/$_SERVER/getenv`）。
