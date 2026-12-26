# 分区表与容量巡检运维说明

本文说明 `core.erik_operation_log` 的 PostgreSQL 声明式分区结构、自动维护命令、扩容方式、B12 追加写与 B16 归档清理边界，以及容量巡检监控的接入方式。

## 1. 现状：`core.erik_operation_log` 月分区

迁移 `database/migrations/2026_12_27_000000_partition_operation_log.php` 将 `core.erik_operation_log` 改为 PostgreSQL 声明式 RANGE 分区表：

- 分区父表：`core.erik_operation_log`，`PARTITION BY RANGE (created_at)`，分区键为 `created_at`（`timestamptz`，统一按 UTC 月份切分）。
- 月分区命名：`core.erik_operation_log_YYYY_MM`，边界为 `[YYYY-MM-01 00:00:00+00, 下月 1 日 00:00:00+00)`。
- 默认分区：`core.erik_operation_log_default`，承接未命中任何月分区的历史或越界数据；`ensurePartitions` 默认会补建它。
- 主键：分区表的唯一约束必须包含分区键，因此主键为 `(id, created_at)`；`id` 仍是 `bigint generated always as identity`，序列为 `core.erik_operation_log_id_seq`。
- 索引：`idx_log_tenant_obj`、`idx_log_req`、`idx_log_tenant_time` 建在父表上，PostgreSQL 会自动为每个子分区创建对应索引；在 `pg_indexes` 中父表定义显示为 `ON ONLY core.erik_operation_log`。
- 追加写约束：`trg_operation_log_append_only` 行级触发器（`BEFORE UPDATE OR DELETE`）与 `trg_operation_log_no_truncate` 语句级触发器（`BEFORE TRUNCATE`）挂在父表上；行触发器会复制到各分区，`TRUNCATE` 语句触发器只作用于父表。数据库层继续以 SQLSTATE `42501` 拒绝 UPDATE / DELETE / TRUNCATE。
- 迁移会保留全部数据及 `id`、`created_at`（`OVERRIDING SYSTEM VALUE`），并按 `min(created_at)` 所在月到 `max(当前月+1, max(created_at) 所在月)` 自动建立月分区；空表则建立当前月、下一月及默认分区。若历史跨度超过 600 个月，迁移会拒绝自动建分区并报错，需要先人工评估。

## 2. 运维命令

### 2.1 `maintenance:partitions`

```bash
# 查看分区状态（默认动作，也可显式 --report）
php artisan maintenance:partitions
php artisan maintenance:partitions --report --json
php artisan maintenance:partitions --table=core.operation_log --json

# 幂等补建当前月、未来 N 个月及默认分区
php artisan maintenance:partitions --ensure --months=2
php artisan maintenance:partitions --ensure --json

# 归档陈旧月分区：默认仅 dry-run 列出候选，不修改数据库
php artisan maintenance:partitions --archive-before=2026-01-01
php artisan maintenance:partitions --archive-before=2026-01-01 --json

# 显式确认后才执行 DETACH + RENAME（保留数据，不 DROP）
php artisan maintenance:partitions --archive-before=2026-01-01 --confirm
```

行为要点：

- `--ensure`：在事务内使用 `pg_advisory_xact_lock` 按表串行化，创建当前月至 `当前月 + months`（默认取 `maintenance.months_ahead`，即 2）的月分区以及默认分区。已存在的分区列入 `existing`，不会重复建；若同名 relation 已存在但未挂到父表会报错而不是覆盖。
- `--archive-before=YYYY-MM-DD`：仅挑选名称匹配 `<prefix>YYYY_MM`、边界与月份一致且**上界 <= cutoff** 的已挂载月分区；默认分区永远不会被归档。不带 `--confirm` 时只输出 `candidates` 并返回 0（`dry_run=true`），数据库不做任何变更。
- 带 `--confirm` 时，按候选逐个执行 `ALTER TABLE ... DETACH PARTITION ...` 再 `RENAME TO erik_operation_log_archive_YYYY_MM`（同 schema 内），数据、索引、约束随分区保留。目标归档表名已存在时整个事务拒绝执行。该命令**绝不执行 DROP**。
- `--archive-before` 不能与 `--ensure` / `--report` 同时使用；`--confirm` 必须与 `--archive-before` 成对出现。
- `--table=core.operation_log` 可限制单表；不传时作用于 `config/maintenance.php` 中注册的全部表。
- 成功时退出码 0；参数非法或执行失败时退出码 1，错误写入日志（`Log::error('maintenance.partitions.failed', ...)`），`--json` 模式输出 `{"error": "..."}`。
- `--ensure` 与 `--archive-before --confirm` 成功后写入 B12 审计日志（`action` 分别为 `maintenance.partitions.ensure`、`maintenance.partitions.archive`，`object_type=partition_maintenance`，`actor_type=system`、`terminal=service`、`tenant_id=0`）。

### 2.2 `maintenance:storage-report`

```bash
php artisan maintenance:storage-report
php artisan maintenance:storage-report --json --top=15
php artisan maintenance:storage-report --json --warn-mb=1024
php artisan maintenance:storage-report --json --warn-mb=1024 --fail-on-warn
```

- 只读统计 `core`、`tenant_<id>` 与 `archive_<id>_<UTC timestamp>`（与 `SchemaManager` 的归档 schema 命名一致，标识符带引号创建、保留 `T`/`Z` 大写）下的普通表（`relkind='r'`）。
- 分区父表本身不计入（PG 中父表 `pg_total_relation_size` 为 0），月分区子表作为普通表单独统计，因此不会重复计算。
- 指标：表大小 `table_bytes`、索引大小 `index_bytes`、总大小 `total_bytes`（堆 + TOAST + 索引）、`size_mb`、估算行数 `estimated_rows`（`pg_class.reltuples`，未 ANALYZE 时为近似值/0）、`live_tuples`、`dead_tuples`；按 schema 聚合以及全局 totals，并给出按 `total_bytes` 降序的 `top_tables`。
- 告警：`total_bytes > warn_mb * 1024 * 1024` 的表进入 `warnings`，`warning_count` 为其数量。默认 `warn_mb` 取 `maintenance.storage.warn_table_mb`（1024），`top` 取 `maintenance.storage.top_tables`（15）。
- 退出码：默认始终 0（即使有告警）；加 `--fail-on-warn` 且存在告警时返回 1，便于监控/巡检系统告警；参数非法（如 `--top=0`、`--warn-mb=abc`）返回 1。

### 2.3 调度

`routes/console.php` 已注册每日任务：

```php
Schedule::command('maintenance:partitions --ensure --months=2')->daily();
Schedule::command('maintenance:storage-report --json')->daily();
```

需要主机 Cron 或常驻进程执行 Laravel 调度器：

```cron
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

## 3. 配置

`config/maintenance.php`：

```php
'partitions' => [
    'tables' => [
        'core.operation_log' => [
            'strategy' => 'monthly',
            'key' => 'created_at',
            'prefix' => 'operation_log_',
            'archive_prefix' => 'operation_log_archive_',
            'default_partition' => 'operation_log_default',
        ],
    ],
],
'months_ahead' => (int) env('MAINTENANCE_PARTITION_MONTHS_AHEAD', 2),
'storage' => [
    'warn_table_mb' => (int) env('MAINTENANCE_STORAGE_WARN_TABLE_MB', 1024),
    'top_tables' => (int) env('MAINTENANCE_STORAGE_TOP_TABLES', 15),
],
```

> 配置键与 `prefix`/`archive_prefix`/`default_partition` 写逻辑名；`PartitionManager` 会按连接 `DB_PREFIX`（默认 `erik_`）自动为父表、月分区、归档表和默认分区加物理前缀，实际关系如 `core.erik_operation_log_2026_12`、`core.erik_operation_log_default`、`core.erik_operation_log_archive_2026_01`。`--table=core.operation_log` 仍使用注册的逻辑表名。

| 环境变量 | 默认值 | 说明 |
| --- | --- | --- |
| `MAINTENANCE_PARTITION_MONTHS_AHEAD` | `2` | `--ensure` 预建未来月数（不含当前月） |
| `MAINTENANCE_STORAGE_WARN_TABLE_MB` | `1024` | 存储报告单表告警阈值（MB，整数） |
| `MAINTENANCE_STORAGE_TOP_TABLES` | `15` | 存储报告列出的最大表数量 |

## 4. 为未来大表启用分区

1. 在 `config/maintenance.php` 的 `partitions.tables` 注册 `schema.table`，声明 `strategy=monthly`、`key`（时间/日期列）、`prefix`（以 `_` 结尾的小写标识符前缀）、`archive_prefix`、`default_partition`。所有标识符必须匹配 `SchemaManager` 的严格小写规则（`^[a-z][a-z0-9_]{2,62}$` 等），否则配置校验直接报错。
2. 在迁移中把普通表转换为分区表（参考 `2026_12_27_000000_partition_operation_log.php`）：新建 `PARTITION BY RANGE (key)` 父表 → 建月分区与默认分区 → `INSERT ... OVERRIDING SYSTEM VALUE` 迁移数据 → 删除旧表 → 重命名新表与约束/序列 → 补建索引与触发器。整个过程放在事务内。
3. 分区约束（PostgreSQL 要求，必须提前检查）：
   - 分区表上的**主键和唯一约束/唯一索引必须包含分区键列**；仅 `(id)` 的唯一约束无法直接建在分区父表上，需要改为 `(id, key)` 或改为普通索引由应用层校验。
   - 外键不能引用分区表的非分区键唯一约束；分区表引用其他表的外键可以正常创建（会复制到子分区）。
   - 父表上创建的索引会自动在每个子分区创建同名索引；`CREATE INDEX`/`CREATE UNIQUE INDEX` 需写列清单且若不包含分区键只能为非唯一索引。
   - 行级触发器会复制到子分区；语句级 `TRUNCATE` 触发器只建在父表，`DETACH` 后需注意归档表上的触发器是否仍满足保留策略。
4. 执行 `php artisan maintenance:partitions --ensure --table=<schema.table> --months=2` 验证分区管理逻辑，并把该表加入监控。

## 5. B12 追加写与 B16 归档清理边界

- B12：`core.erik_operation_log` 数据库触发器拒绝 UPDATE / DELETE / TRUNCATE（SQLSTATE `42501`），应用模型 `OperationLog` 的 `save()`/`delete()` 也会抛出 `LogicException`。
- 分区归档：`maintenance:partitions --archive-before=<date> --confirm` 只做 `DETACH PARTITION` + `RENAME`，把旧月分区变为同 schema 下的普通表 `erik_operation_log_archive_YYYY_MM`。归档表仍保留原始数据、索引和约束，可正常查询；从父表 `SELECT`/`COUNT` 中不再出现。
- **不自动删除**：本功能不提供、也不执行任何 DROP 或 DELETE 归档表的操作。归档表保留用于 B16 数据请求/审批后的保留期清理；满足 `retention.log_days` 等保留策略后，仍需按 B16 审批流程人工/受控执行清理（并在清理前确认备份/导出及审计要求）。
- 归档后的表名仍在 `core` schema；如需对账/导出请直接读取 `core.erik_operation_log_archive_YYYY_MM`。注意下游若依赖父表汇总数据，`DETACH` 后其范围会缩小，应提前通知或改为显式读取归档表。
- 只有匹配 `prefixYYYY_MM` 且边界校验通过的月分区会被归档，默认分区不会被自动归档。

## 6. 容量巡检与监控接入

- 调度任务每天执行 `maintenance:storage-report --json`；CI/监控侧可直接解析 JSON：
  - `warnings[]` / `warning_count`：超过阈值的表（含 `schema`、`table`、`total_bytes`、`size_mb`、`index_bytes`、`estimated_rows`、`dead_tuples`）。
  - `top_tables[]`：全局最大表排行（含各月分区，便于发现单月分区异常膨胀）。
  - `schemas[]` 与 `totals`：按 schema 汇总，覆盖 `core`、`tenant_*`、`archive_*`。
- 建议监控使用 `php artisan maintenance:storage-report --json --fail-on-warn` 的非零退出码触发告警，同时保留 JSON 指标用于趋势看板；也可通过 `--warn-mb`/`--top` 按环境覆盖阈值。
- 统计口径来自系统目录与统计视图（`pg_class.reltuples`、`pg_stat_all_tables`），依赖 ANALYZE/autovacuum 更新，属于近似值；`dead_tuples` 持续偏高时应结合 `autovacuum`/回收策略排查。

## 7. 生产迁移与备份/PITR 协调

- 迁移文件：`2026_12_27_000000_partition_operation_log.php`，在事务中执行 DDL（PostgreSQL DDL 事务安全，失败会整体回滚；注意序列重命名/`setval` 不受回滚影响，失败后重试前需核对序列名和数据）。
- 锁与窗口：迁移期间会 `DROP TABLE core.erik_operation_log`（AccessExclusive 锁并重写数据到新分区表）、重建索引与触发器，属于重负载 DDL。请安排在维护窗口、暂停写入并评估磁盘临时空间（旧表 + 新表副本在切换前并存）。迁移会按历史数据范围创建月分区，历史数据量大时建分区和复制耗时更长。
- 归档 `ALTER TABLE ... DETACH PARTITION`（未使用 CONCURRENTLY）会对父表加 AccessExclusive 锁，建议在低峰维护窗口执行；命令按表获取 advisory lock，避免并发运维操作冲突。
- 回滚：`migration down()` 会新建普通表、复制当前已挂载分区数据（含默认分区）、删除分区父表及子分区、恢复主键 `(id)`、序列、索引与触发器。**已 DETACH 的归档表（`erik_operation_log_archive_*`）不在父表内，不会被 down() 复制回主表，也不会被删除**；回滚前需确认这些归档表的保留/归档方案。
- 备份与 PITR：分区表与归档表都是普通 PostgreSQL relation，WAL 归档、基础备份和 PITR 会自动覆盖；`pg_dump`（≥16）会先输出分区父表定义再输出各分区 `CREATE TABLE ... PARTITION OF` 及数据，默认分区也会被导出。恢复/逻辑备份时请确认工具版本与目标 PostgreSQL 16 兼容，且备份保留周期覆盖 B16 归档清理前的数据保留要求。对 `core.erik_operation_log` 做逻辑导出时，父表 SELECT 只包含仍挂载的分区；如需包含已归档月份，需同时导出 `core.erik_operation_log_archive_*` 表。

## 8. 已知限制

- 仅支持 PostgreSQL，且仅支持单列按月 RANGE 分区；不支持按天/按周、多列分区键或非 `monthly` 策略。
- 仅管理 `config/maintenance.php` 中注册的表；分区名/归档名前缀必须满足严格小写标识符规则。
- 默认分区中若已落入未来某月的数据，之后为该月创建月分区会因默认分区约束冲突失败；`--ensure` 会报错，需先将默认分区中对应月份数据迁出（或人工处理）后再建分区。历史默认分区数据不会被 `archiveBefore` 自动归档，需单独评估。
- 自动建分区依赖调度器运行（`schedule:run`）；未运行调度时若写入时间超出预建范围，数据会落入 `erik_operation_log_default`，可在之后执行 `--ensure` 前先评估/迁移默认分区中的该月数据。
- `maintenance:partitions --ensure/--confirm` 成功后写 B12 审计到 `core.erik_operation_log`；若 `operation_log` 本身尚未迁移/不可写，命令会报错返回非零（DDL 事务已提交的部分需人工核对）。
- 存储报告的 `estimated_rows`/`live_tuples`/`dead_tuples` 为统计估算值；归档 schema 匹配要求保留 `T`/`Z` 大小写的带引号标识符命名（与 `SchemaManager::archiveSchemaName` 一致）。
- 归档仅做 DETACH + RENAME，不提供重新挂载（ATTACH）命令；归档表清理必须遵循 B16 审批流程，不在本功能范围内自动执行。
