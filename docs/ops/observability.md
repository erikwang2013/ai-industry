# 可观测性、健康检查与告警运维手册

对应实现：`config/ops.php`、`App\Domain\Ops\OpsHealthService`、`OpsMetricsController`、`ops:heartbeat`、`ops:health-report`、`maintenance:lifecycle-report`、Filament「运维健康」页。

## 1. 端点与命令

| 入口 | 鉴权 | 说明 |
|------|------|------|
| `GET /healthz` | 无（无会话/无外部调用） | 存活探针：database / queue / storage，失败返回 503 |
| `GET /metrics` | `OPS_METRICS_TOKEN`（`Authorization: Bearer` 或 `X-Metrics-Token`） | Prometheus 文本格式；`?format=json` 或 `Accept: application/json` 返回完整 JSON 报告；未配置 token 时返回 403 |
| `GET /api/v1/admin/ops/health` | `admin:config:read` | 管理 API JSON 报告（含当前租户/全局运行指标） |
| `/admin/ops-health` | Filament 管理端登录 + `admin:config:read` | 运维健康页，可手动刷新 |
| `/admin/queue-monitor` | Filament 管理端登录 + `admin:config:read`（重试需 `admin:config:write`） | 队列积压/失败任务监控页，支持按队列筛选与单条失败任务重试（写 `queue.retry` 审计） |
| `php artisan tenant:usage --tenant=<id\|code> [--json]` | CLI | 租户用量与软配额报告（用户/角色/附件/审计/发件箱/Agent 运行；配额可在 B14 设置 `quota.<metric>`） |
| `php artisan ops:heartbeat [--json]` | CLI | 写入调度心跳缓存 `ops:scheduler:heartbeat` |
| `php artisan ops:health-report [--json] [--fail-on=warn\|critical\|never]` | CLI | 输出健康报告并按阈值设置退出码（默认 `critical`） |
| `php artisan maintenance:lifecycle-report [--json] [--fail-on=warn\|never]` | CLI | 高增长表估算行数/体积与留存建议，详见 `docs/ops/data-lifecycle.md` |

Prometheus 抓取配置 `deploy/monitoring/prometheus.yml` 的目标为 `nginx:80`（`/metrics` 由 nginx 转发到 Laravel；php-fpm 容器自身不监听 HTTP），令牌文件与 `OPS_METRICS_TOKEN` 保持一致；`install.sh` 会在全新 `.env` 中生成该令牌。

调度器已在 `routes/console.php` 配置：`ops:heartbeat` 每分钟、`ops:health-report --fail-on=critical` 每 15 分钟、`maintenance:lifecycle-report --json` 每日调度。生产需确保 `schedule:work` 或 cron 运行。

## 2. 配置项（`config/ops.php`）

| 环境变量 | 默认 | 说明 |
|----------|------|------|
| `OPS_METRICS_TOKEN` | 空（`install.sh` 生成） | `/metrics` 访问令牌；为空时端点禁用并返回 403（安全默认） |
| `OPS_HEARTBEAT_REQUIRED` | `true` | 是否要求调度心跳；关闭后缺失心跳为 `skipped` 而非 `warn` |
| `OPS_BACKUP_REQUIRED` | 生产 `true`，其他 `false` | 是否检查备份批次新鲜度 |
| `BACKUP_DIR` | `storage/app/backups`（Compose 为 `/backups`） | 备份批次目录（与备份脚本一致；Compose 的 app 只读挂载 `backup-data:/backups`） |
| `OPS_QUEUE_BACKLOG_WARN` | `500` | 队列待处理任务数告警阈值 |
| `OPS_QUEUE_OLDEST_WARN_SECONDS` | `600` | 队首任务等待时长告警阈值（秒） |
| `OPS_FAILED_JOBS_WARN` | `10` | 近 24 小时失败任务数告警阈值 |
| `OPS_OUTBOX_BACKLOG_WARN` | `500` | 通知发件箱 pending/sending 数量告警阈值 |
| `OPS_OUTBOX_OLDEST_WARN_SECONDS` | `900` | 发件箱最老待发时长告警阈值（秒） |
| `OPS_HEARTBEAT_STALE_SECONDS` | `180` | 调度心跳过期阈值（秒） |
| `OPS_BACKUP_AGE_WARN_HOURS` | `36` | 最新备份批次过期阈值（小时） |
| `OPS_DRILL_REPORT_DIR` | `storage/app/drills`（Compose 为 `/backups/drills`） | 恢复演练 JSON 报告目录（`restore-drill.sh` 设置 `DRILL_REPORT_DIR` 或 `--report` 写入；backup 服务自动演练写入该目录） |
| `OPS_DRILL_REQUIRED` / `OPS_DRILL_MAX_AGE_HOURS` | 生产 `true` / `192` | 是否要求恢复演练报告新鲜且成功，以及过期阈值（小时，默认 8 天） |
| `OPS_DISK_FREE_PERCENT_WARN` | `10` | 存储目录剩余空间百分比告警阈值 |
| `OPS_LIFECYCLE_WARN_TABLE_MB` | `1024` | 生命周期报告单表体积告警阈值（MB） |

## 3. 检查项与指标

检查项：`database`、`queue`、`outbox`、`scheduler`、`backup`、`restore_drill`、`partitions`、`disk`、`attachment_scanner`。每项返回 `status`（`ok/warn/critical/skipped`）、`message` 与数值 `metrics`；整体 `status` 在任一 critical 时为 `critical`，否则任一 warn 为 `warn`。所有检查不发起外部网络调用（数据库、队列表、缓存、文件系统均为本地状态）。

Prometheus 输出：

- `ai_industry_up`：整体非 critical 为 1
- `ai_industry_check_status{check="..."}`：ok=1、warn/critical=0、skipped=-1
- `ai_industry_<metric>`：如 `queue_pending`、`queue_oldest_seconds`、`failed_jobs_24h`、`outbox_pending`、`outbox_oldest_seconds`、`heartbeat_age_seconds`、`backup_age_seconds`、`restore_drill_age_seconds`、`restore_drill_success`、`disk_free_percent`、`operation_log_partition_current`、`operation_log_partition_next`、`operation_log_partition_rows`、`operation_log_partition_bytes`、`attachment_scanner_noop`

## 4. 建议告警规则

```yaml
- alert: AiIndustryDown
  expr: ai_industry_up == 0
  for: 2m
- alert: AiIndustryCheckDegraded
  expr: ai_industry_check_status{check=~"queue|outbox|scheduler|backup|partitions|disk"} == 0
  for: 10m
- alert: AiIndustryQueueBacklog
  expr: ai_industry_queue_pending > 500 or ai_industry_queue_oldest_seconds > 600
  for: 10m
- alert: AiIndustryOutboxBacklog
  expr: ai_industry_outbox_pending > 500 or ai_industry_outbox_oldest_seconds > 900
  for: 10m
- alert: AiIndustryBackupStale
  expr: ai_industry_backup_age_seconds > 129600
  for: 30m
- alert: AiIndustryRestoreDrillStale
  expr: ai_industry_check_status{check="restore_drill"} == 0
  for: 30m
- alert: AiIndustryDiskLow
  expr: ai_industry_disk_free_percent < 10
  for: 15m
- alert: AiIndustryNoopScanner
  expr: ai_industry_attachment_scanner_noop == 1
  for: 1h
```

## 5. 排障顺序

1. 看 `/healthz` 判断存活；503 时先查数据库/存储/队列表。
2. 看 `ops:health-report --json` 或 `/metrics?format=json` 定位具体检查项。
3. 队列积压：检查 worker 进程、`failed_jobs`、慢任务与锁等待；可登录管理端 `/admin/queue-monitor` 查看积压队列与失败任务并按需单条重试（写 `queue.retry` 审计）；发件箱积压检查通道健康与重试。
4. 心跳过期：确认 scheduler/cron、`storage/logs` 与 `ops:heartbeat` 手工执行。
5. 备份告警：检查 `BACKUP_DIR` 最新批次、备份任务日志与异地同步；不要跳过恢复演练。
6. 分区告警：执行 `php artisan maintenance:partitions --ensure --months=2` 并核对未来月份。
