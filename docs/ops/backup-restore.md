# 备份、恢复与 PITR 运维手册

适用范围：`ai-industry` 单机 Docker Compose 部署与 PHP-FPM/PostgreSQL 主机部署。
对应规划项：T7（备份与灾备）、T14（RPO/RTO 与恢复演练）、SEC13（备份加密、访问控制、异地保存、密钥分离、恢复审批/双人复核与演练记录）、SEC14（留存/销毁/数据主体请求中的备份说明）、P4-DO-01 与 P6-QA-07。

配套脚本位于 `scripts/ops/`，已打包进 `docker/backup/Dockerfile`（镜像内路径 `/usr/local/bin`）：
`backup.sh`、`backup-verify.sh`、`restore.sh`、`restore-drill.sh`（共享函数在 `_common.sh`）。
数据库对象约定：通用底座在 `core` schema，租户业务在 `tenant_<id>`，归档包数据在 `archive_<tenant>_<时间戳>`。 所有物理表默认带 `erik_` 前缀（`DB_PREFIX=erik_`，如 `core.erik_sys_tenant`、`core.erik_operation_log`、`tenant_<id>.erik_*`）；`restore-drill.sh` 的关键表检查按 `erik_` 物理名编写，若修改 `DB_PREFIX` 需同步调整。

## 1. 备份策略

| 层 | 内容 | 频率 / 工具 | 留存 |
|----|------|-------------|------|
| 数据库全量 | `pg_dump -Fc` 整库（含全部 schema） | 每日 `backup.sh`（自动循环由 `backup` 容器执行） | 默认 30 天，至少保留 3 份（`BACKUP_MIN_KEEP`） |
| 单租户/单 schema | 每个 `core`、`tenant_*`、`archive_*` 独立 `pg_dump -Fc --schema` | 每次全量备份同时产出，便于单租户恢复 | 随批次留存 |
| 角色/全局对象 | `pg_dumpall --globals-only` | 每次全量备份；非超级用户无权读取 `pg_authid` 时告警跳过（`manifest.globals=false`） | 随批次留存 |
| WAL / PITR | `wal_level=replica`、`archive_mode=on`、`archive_timeout=60`，归档到 `/wal-archive` | 持续归档（Compose 卷 `postgres-wal-archive`）；backup 循环按 `WAL_RETENTION_DAYS`（默认 30 天）清理过期 WAL 与残留 `.partial` 文件；生产建议外置对象存储 | 按 PITR 窗口（建议 ≥7 天，与全量备份保留对齐） |
| 物理基准备份 | `pg_basebackup -Ft -z -X stream` | `BACKUP_BASEBACKUP=1` 时随每日批次产出（加密为 `basebackup/*.enc`） | 随批次留存，支持基于时间点回放 |
| 附件与对象存储 | `attachments` 卷、OSS/MinIO 桶（`oss-data`） | Compose 的 backup 容器通过 `BACKUP_EXTRA_DIRS=attachments=/attachments` 将附件卷归档为 `attachments.tar.gz`（可扩展 `oss-secrets` 等）；对象存储建议开启版本化 + 复制 | 版本化 + 生命周期策略，默认 30 天 |
| 配置与提示词 | `.env`（密钥走密钥管理）、B14 配置、行业包定义/提示词 | Git 版本化（`config/`、`packs/`、部署编排）；密钥不进 Git | Git 历史 + 发布标签 |
| 运行态表 | `sessions`、`cache`、`jobs`、`failed_jobs`、`notification_outbox`、调度锁等 | 随全量 `pg_dump` 覆盖；恢复后按需清理会话/缓存 | 随批次留存 |

约定：

- 每批次目录名为 `backup_<UTC 时间戳>`（如 `backup_20261226T114831Z`），先写入 `$BACKUP_DIR/.tmp-*`，校验通过后原子 `mv` 发布；失败不会改动既有批次，也不会触发旧批次清理。
- `manifest.json` 记录 `version`、`created_at`/`created_epoch`、`database`、`pg_version`、`schemas`、`files[]`（`name`/`kind`/`schema`/`sha256`/`bytes`/`encrypted`）、`basebackup`、`globals`。
- 同一时刻只允许一个备份任务运行（`flock`，不可用时降级为 `mkdir` 锁），重入直接失败退出非零。
- 备份完成后才按留存策略清理：保留最新 `BACKUP_MIN_KEEP` 份，且仅删除创建时间超过 `BACKUP_RETENTION_DAYS` 的批次；当前批次永不删除；异地同步/外部上传失败时不清理旧批次。

### RPO / RTO 目标

| 场景 | 备份方式 | 目标 |
|------|----------|------|
| 默认基线（每日全量 + 异地） | `backup.sh` 每日运行 + 附件/对象异机备份 | **RPO ≤ 24h，RTO ≤ 4h** |
| 增强 PITR（WAL 归档 + 每日 basebackup/全量 + 异地） | `BACKUP_BASEBACKUP=1` + 持续 WAL 归档（优先 pgBackRest/WAL-G + 对象存储） | **目标 RPO ≤ 5m**（`archive_timeout=60`），RTO 视数据量，演练验证 |
| 单租户 schema 误删 | 批次内 `schema_tenant_<id>.dump.enc` | 分钟级恢复单租户，不影响其他租户 |

## 2. 加密、密钥分离、异地与对象锁

- **静态加密**：每份 dump/globals/basebackup 文件用
  `openssl enc -aes-256-cbc -salt -pbkdf2 -pass env:BACKUP_PASSPHRASE` 加密为 `.enc`；
  临时明文写入 `$BACKUP_DIR/.tmp-*`（`umask 077`，目录 700），加密后立即删除明文，失败时 trap 清理。
- **强制口令**：`BACKUP_PASSPHRASE` 为空且未显式设置 `BACKUP_ALLOW_PLAINTEXT=1` 时 `backup.sh` 直接失败退出非零；明文模式仅限本地临时环境，禁止生产使用。
- **密钥分离（SEC13/SEC20）**：口令/密钥存放在与备份存储分离的密钥管理系统（KMS/Vault/Docker Secret/云端 Secret Manager），不写入 `.env` 提交、不进入备份目录、不打印到日志；`PGPASSWORD` 同样只经环境变量传递。轮换口令前先确保旧批次可用旧口令解密，再迁移/重加密。
- **访问控制**：备份目录 700、文件 600；仅备份账号可读；恢复需审批（R1/B16）并双人复核，操作留 B12/B16 记录。
- **完整性**：`backup-verify.sh` 校验 manifest JSON、文件存在/大小/SHA-256；提供口令时逐文件解密并检查 `PGDMP` 头（dump）或 gzip 魔术字节（`.gz.enc` basebackup），拒绝错误口令或篡改文件。
- **异地保存**：
  - `BACKUP_OFFSITE_DIR=/mnt/offsite-backups`：`rsync -a`（无 rsync 时 `cp -a`）原子同步批次目录；
  - `BACKUP_OFFSITE_COMMAND='aws s3 sync --only-show-errors'`：脚本会追加批次目录作为最后一个参数执行（通过 `sh -c`），可用于上传对象存储/异机；
  - 建议目标桶开启**版本化 + Object Lock（合规/治理模式）**与生命周期规则，保留期 ≥ 本地留存期；至少一份备份与生产主机不同账户/不同地域（3-2-1 原则）。
- **生产 PITR 推荐**：Compose 默认的 `postgres-wal-archive` 同机卷只解决单机误删/时间点回放基线。生产建议接入：
  - **pgBackRest**：`repo1-type=s3` + `archive-async=y` + `repo1-retention-full` + S3 Object Lock；
  - **WAL-G**：`WALG_S3_PREFIX`、`WALG_LIBSODIUM_KEY`（客户端加密）、`archive_command=/usr/local/bin/wal-g wal-push %p`、`restore_command=/usr/local/bin/wal-g wal-fetch %f %p`；
  - 或自建异机 `archive_command`（rsync/ssh 到独立存储）并配合本文 PITR 步骤；WAL 与 basebackup 均需加密并限制访问。

## 3. 脚本用法与环境变量

通用环境变量（脚本会读取 `--env-file`/`BACKUP_ENV_FILE`/`ENV_FILE` 或仓库根 `.env`，已存在的环境变量优先）：

| 变量 | 默认 | 说明 |
|------|------|------|
| `PG_BIN` | 空 | `pg_dump`/`psql`/`pg_restore`/`pg_basebackup` 所在目录（例如 `/tmp/pg16/usr/lib/postgresql/16/bin` 或 `/usr/lib/postgresql/16/bin`） |
| `PGHOST`/`PGPORT`/`PGUSER`/`PGPASSWORD`/`PGDATABASE` | 回退 `DB_HOST`/`DB_PORT`/`DB_USERNAME`/`DB_PASSWORD`/`DB_DATABASE` | PostgreSQL 连接参数 |
| `BACKUP_DIR` | 仓库 `storage/app/backups`，容器内 `/backups` | 本地备份批次根目录 |
| `BACKUP_PASSPHRASE` | 无（必填） | 加密口令；为空时除非 `BACKUP_ALLOW_PLAINTEXT=1` 否则失败 |
| `BACKUP_ENABLED` | `1` | 备份总开关（与业务关停开关 `backup` 对应）；设为 `0/false/off/no/disabled` 时脚本记录 `backup skipped` 并以专用退出码 3 退出，备份循环不写成功时间戳、备份健康检查报告不健康，不创建批次、不清理旧批次 |
| `BACKUP_ALLOW_PLAINTEXT` | `0` | 显式允许无口令明文备份（仅限本地测试） |
| `BACKUP_RETENTION_DAYS` | `30` | 超过该天数的批次可被清理（仍受 `MIN_KEEP` 保护） |
| `BACKUP_MIN_KEEP` | `3` | 至少保留的批次数（含当前批次） |
| `BACKUP_BASEBACKUP` | `0` | `1` 时额外执行 `pg_basebackup -Ft -z -X stream`（需 REPLICATION 权限/超级用户） |
| `BACKUP_OFFSITE_DIR` | 空 | 异地目录同步目标（rsync/cp） |
| `BACKUP_OFFSITE_COMMAND` | 空 | 外部上传命令；批次目录作为参数追加执行 |
| `BACKUP_VERIFY_AFTER` | `1` | 发布/清理前执行完整校验（含解密校验）；`0` 时仍做哈希校验 |
| `BACKUP_INTERVAL_SECONDS` | `86400` | `docker/backup/entrypoint.sh` 循环间隔（秒） |
| `BACKUP_ON_START` | `1`（Compose 默认） | `1` 时容器启动立即执行一次备份 |
| `WAL_RETENTION_DAYS` | `30` | 备份循环清理超过该天数的 24 位 WAL 归档段与残留 `.partial` 文件（`0` 关闭）；`.history`/`.backup` 标记始终保留，存在保留中的 basebackup 时清理下限不晚于最旧 basebackup（保护 PITR 链）；无 basebackup 时按天数清理并记录 PITR 不可用告警 |
| `DRILL_INTERVAL_SECONDS` | `604800` | 备份循环自动执行恢复演练的间隔（秒，默认每周一次） |
| `BACKUP_EXTRA_DIRS` | 空（Compose 默认 `attachments=/attachments`） | 额外归档目录列表（`name=path,...`），每个目录压缩为 `<name>.tar.gz` 并加密写入批次 |
| `BACKUP_HEALTH_MAX_AGE_SECONDS` | `172800` | 备份容器健康检查允许的最大无成功备份时长（秒） |

### backup.sh

```bash
export PG_BIN=/usr/lib/postgresql/16/bin
export PGHOST=127.0.0.1 PGPORT=5432 PGUSER=ai_industry PGDATABASE=ai_industry
export BACKUP_DIR=/var/backups/ai-industry
export BACKUP_PASSPHRASE='from-secret-manager'
export BACKUP_OFFSITE_DIR=/mnt/offsite/ai-industry
./scripts/ops/backup.sh
```

输出：日志走 stderr（已脱敏，不打印口令/密码），stdout 仅输出最终批次目录绝对路径，便于脚本捕获。

### backup-verify.sh

```bash
BACKUP_PASSPHRASE=... ./scripts/ops/backup-verify.sh --latest
BACKUP_PASSPHRASE=... ./scripts/ops/backup-verify.sh /var/backups/ai-industry/backup_20261226T114831Z
```

- 校验失败退出非零并在 stderr 给出原因（`sha256 mismatch` / `size mismatch` / `decryption failed` 等）。
- 未提供口令时跳过解密校验并告警（仅哈希校验通过）；生产校验应提供口令。

### restore.sh

```bash
# 恢复全量到新库（目标库必须不存在，或 --force 才允许覆盖/写入既有库）
./scripts/ops/restore.sh --backup-dir /var/backups/ai-industry/backup_20261226T114831Z \
  --target-db ai_industry_restored --confirm

# 恢复单个租户 schema 到既有库（显式 --force；脚本会先 DROP 该 schema CASCADE 再恢复）
./scripts/ops/restore.sh --backup-dir /var/backups/ai-industry/backup_20261226T114831Z \
  --target-db ai_industry --schema tenant_42 --confirm --force

# 全量恢复并应用 globals（角色）
./scripts/ops/restore.sh --backup-dir ... --target-db ai_industry_restored --confirm --with-globals
```

- 必须带 `--confirm`，否则拒绝执行；目标库已存在且未带 `--force` 拒绝；目标库名等于 manifest 中源库名且未带 `--force` 拒绝。
- 解密只写临时目录（700，trap 清理），恢复前校验 manifest 中对应文件的大小与 SHA-256；失败非零。
- 全量恢复默认不应用 globals，会输出提示；`--with-globals` 先通过 `psql -f` 应用角色脚本（对已存在角色报错不中止，`ON_ERROR_STOP=0`）。
- 仅恢复 `--schema` 时要求备份 manifest 中存在对应 `kind=schema` 条目。

### restore-drill.sh

```bash
export BACKUP_PASSPHRASE=...
./scripts/ops/restore-drill.sh --latest
./scripts/ops/restore-drill.sh --backup-dir /var/backups/ai-industry/backup_20261226T114831Z --report /tmp/drill-report.json
```

流程：`backup-verify.sh` → 创建唯一临时库 `ai_industry_restore_drill_<UTC>_<pid>` → 全量恢复 → sanity 检查 → 删除临时库（无论成败，trap 兜底）。stdout 输出结构化 JSON 报告（`success`、`backup_dir`、`temp_database`、`started_at`/`finished_at`、`duration_seconds`、`checks[]`、`error`）；失败退出非零。

检查项：`backup_dir`、`backup_verify`、`restore_full`、`core_key_tables`（8 张 core 关键表；默认 `DB_PREFIX=erik_` 对应 `erik_sys_tenant` 等物理表名）、`operation_log_queryable`（B12）、`sys_tenant_queryable`、`schema_count`（与 manifest 一致）、`temp_database_cleanup`。

## 4. 恢复步骤

### 4.1 全库误删/灾难恢复

1. **止损与审批**：停止 `nginx`/`app`/`worker`/`scheduler`（`docker compose stop app worker scheduler nginx`），冻结写入；记录事件并完成恢复审批与双人复核（SEC13/SEC15），操作全程写 B12/B16。
2. **选定批次并校验**：`backup-verify.sh <batch>`（必须带 `BACKUP_PASSPHRASE` 通过解密校验）；若为异地恢复，先取回完整批次并校验 manifest/SHA-256。
3. **准备目标 PostgreSQL**：确认目标主机/集群版本 ≥ 备份 `pg_version` 主版本；准备足够磁盘与权限（超级用户或具备建库/CREATE 权限的角色）。
4. **恢复到新库**：优先恢复到新库（如 `ai_industry_recovered`），避免直接覆盖原库：

   ```bash
   ./scripts/ops/restore.sh --backup-dir "$BATCH" --target-db ai_industry_recovered --confirm
   # 新集群缺少角色时：
   ./scripts/ops/restore.sh --backup-dir "$BATCH" --target-db ai_industry_recovered --confirm --with-globals
   ```

   若需就地恢复原库名：先停止所有连接，使用 `--target-db ai_industry --force`（脚本先拒绝，`--force` 才允许；对既有库使用 `pg_restore --clean --if-exists --single-transaction`）。
5. **启动前检查**：核对 `core.erik_sys_tenant`、`core.erik_operation_log`、`core.erik_migrations` 可查询；检查租户 schema 数量与 manifest 一致；核对关键业务表行数/最近更新时间抽样。
6. **切换应用**：修改 `.env` 的 `DB_DATABASE`（或重命名数据库）指向恢复库；启动服务；观察 `/healthz`、队列 worker、scheduler；重试失败任务；执行抽样业务核对并登记演练/恢复记录。
7. **附件/对象存储恢复**：按同一时间点恢复 OSS/MinIO 桶版本或 `attachments` 卷快照；核对附件记录与对象存在性（B7/附件表）。

### 4.2 单租户 schema 误删恢复（逐租户）

适用于某个 `tenant_<id>` 被误删/误改，其他租户正常：

1. 审批并确认租户 `tenant_<id>`（B5 绑定、B12 近期 DDL/归档记录）；暂停该租户写入或冻结租户（`frozen`）。
2. 校验批次：`backup-verify.sh <batch>`。
3. 恢复单个 schema 到目标库（通常为原库）：

   ```bash
   ./scripts/ops/restore.sh --backup-dir "$BATCH" --target-db ai_industry \
     --schema tenant_<id> --confirm --force
   ```

   `--force` 会先 `DROP SCHEMA "tenant_<id>" CASCADE` 再导入该 schema 的 dump；如仅需导出数据到临时库核对，可指定一个新库名：

   ```bash
   ./scripts/ops/restore.sh --backup-dir "$BATCH" --target-db ai_industry_tenant_check \
     --schema tenant_<id> --confirm
   ```

4. 恢复后核对：业务表关键行数、附件引用、`core` 底座中该租户配置/绑定；如有归档 schema（`archive_<tenant>_*`），按需用同法单独恢复对应 schema（dump 已按 schema 拆分）。
5. 解冻租户，写恢复审计与双人复核记录。

> 注意：`archive_*` schema 同样会在备份中单独 dump；误删归档 schema 时按 `--schema archive_<tenant>_<ts>` 恢复。

### 4.3 误删单行/单对象（优先 PITR 到临时库）

不要直接在生产库回灌全量。使用 PITR（或最近全量恢复到临时库）找到误删前状态，导出目标行/表后人工审核回填：

```sql
-- 在临时恢复库导出
\copy (select * from tenant_42.mold_order where id = 12345) to '/tmp/row.csv' csv header
-- 审核后回填生产（事务内）
```

### 4.4 PITR 回放步骤

前置：已启用 WAL 归档（Compose 的 `/wal-archive` 卷或外置 pgBackRest/WAL-G/S3），且存在不晚于目标时间的全量备份或 `BACKUP_BASEBACKUP=1` 产出的 basebackup。

1. **确定恢复目标时间**：从 B12 `operation_log`、应用日志或数据库日志确定误操作时间 `T`，取略早于 `T` 的时间点（UTC）。
2. **准备恢复目录与 WAL**：
   - Compose 卷：停止 `postgres`，把 `postgres-wal-archive` 卷内容复制到恢复主机目录 `/restore/wal-archive`（`docker run --rm -v ai-industry_postgres-wal-archive:/wal:ro -v /restore:/restore alpine cp -a /wal/. /restore/wal-archive/`）；生产应直接从 S3/异机对象存储拉取 WAL。
   - 备选全量 dump：将全量 dump 恢复到新库后只能做逻辑回放准备，PITR 本身需要物理 basebackup + WAL。
3. **解开 basebackup**（若使用 `BACKUP_BASEBACKUP=1` 批次）：
   - 批次内文件为 `basebackup/<name>.enc`；逐一解密到恢复目录：
     ```bash
     for f in "$BATCH"/basebackup/*.enc; do
       rel=$(basename "$f" .enc)
       openssl enc -d -aes-256-cbc -pbkdf2 -pass env:BACKUP_PASSPHRASE -in "$f" -out "/restore/$rel"
     done
     ```
   - 解压 `base.tar.gz` / `pg_wal.tar.gz` 到 PGDATA 与 `pg_wal`（`tar -xzf`），确保 `PG_VERSION` 与权限（`chown -R postgres:postgres`）正确；`-Ft -z -X stream` 的 WAL 包只包含备份所需 WAL，后续由归档补齐。
4. **配置恢复参数**（在 PGDATA 下 `postgresql.auto.conf` 或 `postgresql.conf`）：
   ```
   restore_command = 'test ! -f /restore/wal-archive/%f && cp /restore/wal-archive/%f %p'
   recovery_target_time = '2026-12-26 11:30:00+00'
   recovery_target_action = 'promote'
   recovery_target_inclusive = true
   ```
   （使用 pgBackRest/WAL-G 时使用其 `restore_command`/`archive_mode` 配置或 `pgbackrest --type=time --target=... restore` / `wal-g backup-fetch` + `WALG_*`。）
   创建空文件 `recovery.signal`（PostgreSQL 12+）以进入归档恢复。
5. **启动并验证**：以 `postgres` 单用户/容器启动恢复实例；观察日志 `recovery stopping before/after target time`、`archive recovery complete`、`database system is ready to accept connections`。通过临时端口只读核查：`core.erik_sys_tenant`、`core.erik_operation_log`、相关租户 schema 数据是否处于目标时间点。
6. **切换/提升**：确认无误后提升为主库（`pg_ctl promote` 或 `recovery_target_action=promote` 自动提升）；停应用写入，切换连接串/卷，启动应用；做健康检查与抽样核对；保留恢复实例只读一段时间用于对照。
7. **记录**：记录时间点、WAL 区间、basebackup 批次、恢复耗时与校验结果；若 RPO 目标 ≤5m，确认 WAL 归档延迟告警与 `archive_timeout=60` 生效。

### 4.5 恢复演练与门禁

- **定期演练**：默认每季度 ≥1 次，上线/大版本升级前必做。CI/运维定时任务可执行：
  ```bash
  BACKUP_PASSPHRASE=... ./scripts/ops/restore-drill.sh --latest --report /var/log/ai-industry/drill-$(date -u +%F).json
  ```
  退出码非 0 或 JSON `success=false` 触发告警；报告留存作为 SEC13/TC-BASE-18 证据。
- **发布 / 切换 / 升级前门禁**：
  1. 最近一次备份成功且 `backup-verify.sh --latest` 通过（含解密校验）；
  2. `restore-drill.sh --latest` 成功并归档 JSON 报告；
  3. 行业包切换/升级前额外创建快照/备份（含 `archive_*` schema dump），核对 B12/B16 审批与双人复核；
  4. 迁移前确认保留可回滚批次与数据库版本兼容，记录恢复演练结果与 RTO 实测；
  5. 备份口令/密钥与备份介质分离检查、异地副本同步状态检查。

## 5. Docker Compose 部署说明与生产加固

- `postgres` 服务通过 `command` 启用 `wal_level=replica`、`archive_mode=on`、`archive_timeout=60`、幂等 `archive_command`（先写 `.partial` 再 `mv` 到 `/wal-archive/%f`，已存在则跳过）；`docker/postgres/entrypoint.sh` 在官方 entrypoint 之前修正 `/wal-archive` 命名卷属主（`postgres`）。
- `backup` 服务由 `docker/backup/entrypoint.sh` 按 `BACKUP_INTERVAL_SECONDS` 循环执行 `backup.sh`，默认启动即执行一次（`BACKUP_ON_START=1`），`SIGTERM`/`SIGINT` 优雅退出；`BACKUP_VERIFY_AFTER=1` 时完整解密校验在发布与清理之前执行；成功写 `/backups/.backup-state/last_success_epoch`，失败写 `last_failure_epoch`，`backup-healthcheck.sh` 据此报告容器健康；成功后按 `WAL_RETENTION_DAYS` 清理 WAL 归档，并按 `DRILL_INTERVAL_SECONDS` 自动运行 `scheduled-drill.sh --latest`（报告写入 `/backups/drills`，app 以只读方式挂载 `backup-data:/backups` 供 `ops:health-report` 读取）
- `.env` 必须设置强随机 `BACKUP_PASSPHRASE`（不要提交），生产可改用 Docker Secret/外部密钥注入；`backup-data` 卷仅备份容器可写；`postgres-wal-archive` 对 backup 只读挂载。
- Compose 为 postgres 挂载 `docker/postgres/pg_hba.conf`（`hba_file`）并允许 `replication` 使用 SCRAM-SHA-256，`BACKUP_BASEBACKUP=1` 可在同一 Compose 网络内使用备份账号完成 `pg_basebackup`；备份服务使用 schema owner 凭据（`DB_SCHEMA_ADMIN_USERNAME/PASSWORD`）。
- 限制：Compose 默认的 `postgres-wal-archive` 与 `backup-data` 位于同一主机/同一 Docker 主机磁盘，无法防御主机/磁盘丢失；生产按第 2 节外置异地对象存储，并接入 pgBackRest/WAL-G/S3 或异机归档与对象锁。
- 镜像构建：`docker compose build backup`（`docker/backup/Dockerfile` 基于 `postgres:16-alpine`，安装 `bash openssl jq coreutils util-linux`）。

## 6. 常见故障排查

| 现象 | 原因 / 处理 |
|------|-------------|
| `BACKUP_PASSPHRASE is required` | 未设置口令；设置 `BACKUP_PASSPHRASE`（推荐密钥管理注入），仅本地临时可显式 `BACKUP_ALLOW_PLAINTEXT=1` |
| `another backup is already running` | 已有备份进程持有 `$BACKUP_DIR/.backup.lock`（flock）或 `.backup.lock.d`；等待结束或确认无进程后清理陈旧锁目录 |
| `sha256 mismatch` / `size mismatch` | 备份文件被截断/篡改/同步不完整；丢弃该文件并从异地副本取回完整批次；检查磁盘/rsync/上传命令 |
| `decryption failed` / `not a pg_dump custom-format archive` | `BACKUP_PASSPHRASE` 错误或文件损坏；核对密钥轮换记录；用正确口令重试并复验 SHA-256 |
| `pg_dumpall --globals-only failed` 告警 | 备份角色非超级用户无法读 `pg_authid`；使用具备权限的备份角色，或从受控渠道导出角色定义；`manifest.globals=false` 时恢复需手工准备角色 |
| `pg_basebackup failed` | 角色缺少 REPLICATION 权限/未配置 replication `pg_hba.conf`/`max_wal_senders` 不足；授予 REPLICATION 或改用 `BACKUP_BASEBACKUP=0` 并依赖全量 dump |
| `target database ... already exists` | 默认禁止覆盖；确认目标后加 `--force`；优先恢复到新库名 |
| `refusing to restore into source database` | 目标库名等于 manifest 源库名；误操作保护，确需就地恢复时显式加 `--force` 并先停写/复核 |
| 恢复后权限/属主错误 | 目标集群缺少角色或属主；先 `--with-globals`，或先在目标集群创建相同角色；跨集群恢复时确认 `pg_dumpall --globals-only` 已纳入 |
| `archive_command` 失败 / WAL 堆积 | 检查 `/wal-archive` 属主与磁盘空间（`docker compose logs postgres | grep archive`、`SELECT * FROM pg_stat_archiver`）；确保卷可写、失败后自动重试 |
| `restore-drill` 失败 | 查看 JSON `error` 与 `checks[].detail`；先 `backup-verify.sh` 定位校验/解密问题；确认本地测试库/角色有建库与删库权限 |
| 日志担心泄露 | 脚本不打印 `BACKUP_PASSPHRASE`/`PGPASSWORD`；不要用 `set -x` 运行；`.env` 不入库，备份日志按日志留存策略管理 |

## 7. 备份脚本/清单速查

- 批次目录：`backup_YYYYMMDDTHHMMSSZ[-N]/`
  - `manifest.json`
  - `full.dump.enc`（或明文 `full.dump`，仅显式允许）
  - `schema_<schema>.dump.enc`（每个 `core`/`tenant_*`/`archive_*`）
  - `globals.sql.enc`（若 globals 成功）
  - `basebackup/<file>.enc`（若 `BACKUP_BASEBACKUP=1`）
- 校验：`backup-verify.sh --latest`（需 `BACKUP_PASSPHRASE` 做解密校验）。
- 演练：`restore-drill.sh --latest`（自动清理临时库）。
- 恢复：`restore.sh --backup-dir <dir> --target-db <db> --confirm [--schema <schema> --force] [--with-globals]`。


## 恢复演练报告与健康检查（v1.6.0）

- `scripts/ops/restore-drill.sh --latest --report storage/app/drills/latest.json`（或导出 `DRILL_REPORT_DIR=...` 自动写入带时间戳的报告）输出结构化 JSON 报告。
- 定期演练包装脚本：`bash scripts/ops/scheduled-drill.sh`（默认 `DRILL_REPORT_DIR=storage/app/drills`，失败返回非零）；Compose 的 backup 服务默认按 `DRILL_INTERVAL_SECONDS=604800` 每周自动执行并写入 `/backups/drills`（`DRILL_REPORT_DIR`），也可保留手工 cron 执行。
- 建议每周执行一次恢复演练并保留报告；`ops:health-report` / `/metrics` 的 `restore_drill` 检查会读取 `OPS_DRILL_REPORT_DIR`（默认 `storage/app/drills`）最新报告，校验 `success=true` 且年龄不超过 `OPS_DRILL_MAX_AGE_HOURS`（默认 192 小时）。
- `OPS_DRILL_REQUIRED` 默认生产为 `true`，缺失或失败会给出 warn；演练与 RPO/RTO 记录纳入发布/合规证据。
