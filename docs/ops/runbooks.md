# 运行手册与事故响应（P6-OPS-04）

本手册面向运维/值班/发布负责人，覆盖日常值守、发布/回滚、常见故障、租户操作、关停开关与安全事件。所有操作需留 B12 审计或变更记录，生产变更遵循双人复核。

## 1. 值班与告警响应

- 监控来源：`/metrics` + `deploy/monitoring/alert.rules.yml`；本地巡检：`php artisan ops:health-report --json`、`php artisan maintenance:lifecycle-report --json`、`php artisan audit:export`/归档。
- 值班首响：5 分钟内确认告警；15 分钟内给出初步定位/缓解；P1 事故 30 分钟内同步负责人。
- 定期恢复演练：Compose 的 backup 服务默认按 `DRILL_INTERVAL_SECONDS`（604800 秒）自动运行 `scheduled-drill.sh --latest` 并把报告写入 `/backups/drills`；手工可用 `bash scripts/ops/scheduled-drill.sh`（默认写入 `storage/app/drills`）。`ops:health-report` 校验报告成功与新鲜度；生产 `OPS_DRILL_REQUIRED=true`。
- 告警路由建议：critical（`AiIndustryDown`、`AiIndustryBackupStale`）走电话/IM；warning 走工单/群消息。
- 事故记录：时间线、影响范围、根因、缓解动作、恢复验证、后续任务；P1 在 48 小时内完成复盘。

## 2. 发布与回滚

1. 发布前门禁：`phpunit` 1003+ 通过、PHPStan 0、Pint、H5 typecheck/test/build、`scripts/security/security-check.sh` 通过；备份最新且恢复演练报告成功。
2. 数据库迁移：先执行 `backup.sh` 生成加密批次并校验；执行 `php artisan migrate --force`；涉及 `erik_` 前缀升级参考 `docs/ops/backup-restore.md`。
3. 应用发布：构建新镜像/目录，运行 `php artisan config:cache`（如启用）、重启 queue worker 与 scheduler；观察 `/healthz`、`/metrics` 与错误日志 30 分钟。
4. 回滚：应用代码回退到上一个发布版本；迁移不在自动回滚范围内，先评估 SQL 影响；涉及行业包升级用 `pack:rollback` 回到快照；涉及切换用受控切换回滚/补偿流程。
5. 发布后验证：登录、实体列表、表单提交、审批、通知发送、Agent/LLM（若启用）、`ops:health-report` 无新告警。

## 3. 常见故障处置

| 现象 | 排查 | 缓解 |
|------|------|------|
| `/healthz` 503 | 数据库/存储/队列表连接与磁盘 | 恢复数据库或存储卷；检查容器日志；必要时切备库/回滚 |
| 队列积压（`queue_pending` 高） | worker 进程、`failed_jobs`、慢任务/锁等待 | 扩容 worker、重启卡死 worker、`queue:retry` 处理后重放；检查长事务 |
| 通知发件箱积压 | 通道健康、租约、重试、供应商故障 | 检查 `notifications:recover-leases`/`notifications:dispatch`，降级通道，必要时 `feature:set notifications off` |
| 调度告警（scheduler 心跳过期） | `schedule:work`/cron、容器状态 | 重启 scheduler，手工 `ops:heartbeat` 验证，检查 `routes/console.php` 调度 |
| 备份过期/失败 | `BACKUP_DIR`、加密口令、异地同步、磁盘，`docker compose ps backup` 健康状态 | 手工 `scripts/ops/backup.sh`，检查 `backup-verify.sh`；查看 `/backups/.backup-state/` 的 `last_success_epoch`/`last_failure_epoch`；修复后重新生成批次并演练恢复 |
| 分区缺失/告警 | `maintenance:partitions` 状态、月份 | `php artisan maintenance:partitions --ensure --months=2`；旧分区只 DETACH 归档，不 DROP |
| 附件上传失败 `ATTACHMENT_SCAN_REJECTED` | clamd 服务/驱动/文件特征 | 检查 `CLAMAV_HOST/PORT` 与 clamd 日志；确认是否为恶意样本；未部署 clamd 时可临时用 `signature` 并尽快恢复 |
| MFA 登录异常 | 服务器时间/NTP、用户时钟、恢复码 | 校准 NTP；使用恢复码登录后重绑；管理员按 P1-SEC-06 待建重置流程处理（当前可 `mfa/disable` 需用户凭据） |
| 磁盘空间不足 | `disk_free_percent`、WAL、备份、容器日志、大表 | 清理旧备份（本地/异地按保留策略）、确认 WAL 归档已按 `WAL_RETENTION_DAYS` 清理、容器日志已配置 `max-size/max-file` 轮转、归档分区、扩展卷；检查 `maintenance:storage-report` |

## 4. 租户与业务操作

- 租户冻结/恢复：通过租户管理接口/数据库变更经审批执行；冻结后写请求 423；解冻前检查队列与通知积压。
- 业务关停开关：`php artisan feature:set <key> off --tenant=<id|code>` 或管理 API `PUT /api/v1/admin/features/{key}`；应急急停设置环境 `FEATURE_<KEY>_ENABLED=false` 并重启/清配置缓存；恢复前核对依赖与队列。
- 行业包切换/升级：遵循 SW1-SW10 与升级快照流程；操作前确认备份、影响报告、审批与回滚方案；失败按补偿/回滚脚本处理。
- 数据主体请求/清理：通过 B16 数据请求与归档清理流程，严禁绕过审批直接 DELETE 审计/审批数据；高增长表清理使用 `maintenance:prune`（默认 dry-run，需 `--confirm`）。

## 5. 安全事件响应

1. 发现泄露/异常登录：立即对相关用户 `logout-all`、关闭受影响功能开关、轮换泄露密钥（LLM Key、API 签名/报文密钥、备份口令、`APP_KEY` 需评估重录）。
2. 证据保全：导出 B12 审计 `audit:export`/`audit:archive`，保留日志与告警记录。
3. 影响评估：检查租户隔离、越权、附件下载与 Agent 工具调用审计。
4. 恢复：修复漏洞后重新扫描/验证，通知相关方，按合规要求记录事件。
5. 复盘：更新威胁模型、测试用例与 runbook。

## 6. 变更检查清单

- [ ] 变更审批与回滚方案明确
- [ ] 备份批次与恢复演练报告有效
- [ ] 数据库迁移在预发/测试验证
- [ ] 关停开关与告警阈值确认
- [ ] 发布后 30 分钟观察 `/metrics` 与关键业务流程
