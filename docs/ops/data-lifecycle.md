# 高增长表生命周期与容量治理手册

对应实现：`config/ops.php` 的 `lifecycle` 配置、`App\Domain\Ops\DataLifecycleService`、`php artisan maintenance:lifecycle-report`；分区能力见 `docs/ops/partitioning.md`。

## 1. 为什么需要

审计日志、通知发件箱、Agent 运行记录、幂等状态、审批记录、数据请求与附件元数据会随时间增长；仅关注磁盘剩余空间不足，需要提前识别体积/行数增长并规划分区、归档与清理。本工具只读 PostgreSQL 统计信息（`pg_class.reltuples` 估算 + `pg_total_relation_size`，分区表会累积分区体积），不扫描全表、不删除任何数据。

## 2. 标准表与建议留存

| 逻辑表 | 说明 | 建议留存天数 | 当前治理 |
|--------|------|--------------|----------|
| `core.operation_log` | 审计日志 B12 | 1800 | 已按月 RANGE 分区（`maintenance:partitions`） |
| `core.notification_outbox` | 通知发件箱 B9 | 180 | 待清理/归档任务（仅终态） |
| `core.agent_run` | Agent 运行记录 B13 | 365 | 待归档/清理任务 |
| `core.job_run_state` | 幂等/作业状态 B18 | 90 | 待清理任务 |
| `core.approval_record` | 审批记录 B11 | 1800 | 随业务归档 |
| `core.data_request` | 数据主体请求 B16 | 1825 | 合规留存，不可随意删除 |
| `core.attachment` | 附件元数据 B7 | 1825 | 与对象存储生命周期对齐 |

以上默认值位于 `config/ops.php` 的 `lifecycle.tables`；可按合规要求调整。`OPS_LIFECYCLE_WARN_TABLE_MB`（默认 1024）用于单表体积告警阈值。

## 3. 命令

```bash
# 人类可读报告
php artisan maintenance:lifecycle-report

# JSON（每日调度）
php artisan maintenance:lifecycle-report --json

# 生产巡检：超过阈值返回非零退出码
php artisan maintenance:lifecycle-report --json --fail-on=warn
```

输出字段：`table`、`label`、`exists`、`partitioned`、`estimated_rows`、`size_bytes`、`size_mb`、`retention_days`、`status`、`recommendation`。若核心表缺失会标记 `exists=false` / `warn`，用于发现迁移/前缀配置异常。

## 4. 处理建议

- **超过阈值**：先评估按 `created_at` 月度 RANGE 分区（参照 `maintenance.partitions.tables` 与 `PartitionManager`），再进行归档/留存清理；不要在高峰期直接大批量 DELETE。
- **清理原则**：只清理终态且超过留存期的行（如发件箱 `sent/delivered/failed/cancelled`、Agent 运行 `succeeded/failed/blocked`）；审计日志只能通过分区 `DETACH` 归档，禁止 DROP 或 UPDATE。
- **合规表**（审批、数据请求、附件元数据）必须保留审计线索与删除证明；与 B16 数据请求/留存审批流程联动。
- **扩展高增长表分区**：后续按任务 P6-DATA-02 将 `notification_outbox`、`agent_run`、`job_run_state` 纳入分区/归档方案并演练；当前先以报告驱动容量规划。
- **对象存储**：附件逻辑删除不删除对象；生产应配置对象存储生命周期规则或异步清理任务，并与附件元数据留存保持一致。

## 5. 与可观测性联动

`ops:health-report` 已检查 `operation_log` 当前月/下月分区是否存在、磁盘剩余百分比与队列/发件箱积压；建议将 `maintenance:lifecycle-report --fail-on=warn` 接入每周巡检告警，详见 `docs/ops/observability.md`。


## 6. 终态数据清理（P6-DATA-01 增量）

`php artisan maintenance:prune` 提供受控的终态行清理（默认 dry-run，生产必须先 dry-run 评审）：

```bash
# 预览候选（仅统计，不删除）
php artisan maintenance:prune --json

# 仅清理某个表（需显式 --confirm）
php artisan maintenance:prune --table notification_outbox --confirm --json
php artisan maintenance:prune --table agent_run --confirm --json
php artisan maintenance:prune --table job_run_state --confirm --json
```

- 仅允许 `notification_outbox`（sent/delivered/failed/cancelled）、`agent_run`（succeeded/failed/schema_failed/blocked）、`job_run_state`（succeeded/failed/skipped）的过期行；普通进行中状态永不清理。
- 留存天数沿用 `config/ops.php` `lifecycle.tables.*.retention_days`（默认 180/365/90 天）；分批删除；`--confirm` 写 B12 `maintenance.prune` 审计。
- 未纳入自动清理的表（operation_log、approval_record、data_request、attachment 等）继续使用分区归档/审批+双人复核流程，禁止直接 DELETE。
- 调度默认不自动执行；业务/合规确认后可通过外部 cron 或调度策略按周/月运行，并纳入监控。
