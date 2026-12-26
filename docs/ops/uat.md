# UAT 与上线验收清单（P6-UAT-01）

## 1. 环境与账号准备

- 测试/预发环境：PostgreSQL 16、队列 worker、scheduler、backup 容器、对象存储（oss/MinIO）。
- 演示租户：建议每个行业包创建一个演示租户（`INIT1-INIT9` 流程或选行业向导），准备管理员/业务管理员/操作员/只读四类账号。
- 测试数据：通过 `pack:list` 确认包顺序（MOLD 最后）；用 CSV 导入准备不少于 100 条主对象记录与 1 个跨表流程；准备 PDF/PNG/XLSX 附件样本与 1 个 EICAR 测试样本（用于验证扫描拒绝）。
- 环境变量：设置 `OPS_METRICS_TOKEN`、`ATTACHMENT_SCANNER_DRIVER=signature|clamav`、`OPS_BACKUP_REQUIRED=true`、`OPS_DRILL_REQUIRED=true`（按环境），并确认 `scripts/ops/backup.sh` 可用。

## 2. 必测主流程

| 模块 | 场景 | 期望 |
|------|------|------|
| 认证与 MFA | 登录、改密、开启 MFA、退出、恢复码登录、错误码限流 | 密码/恢复码/防重放/审计符合 `docs/ops/security.md` |
| 租户与行业包 | 选行业 → 预览 → 参数 → 安装 → 自检 → 激活；升级/回滚；受控切换演练 | 全程 B6/B12 审计，归档只读，MOLD 始终最后 |
| 实体与表单 | 列表/详情/新建/更新/动作/导出；表单提交与幂等键 | 数据范围/字段裁剪生效，409/422 行为正确 |
| 审批 | 发起、同意、驳回、转交、撤回、超时提醒 | 审批人不可自批，驳回必填意见 |
| 附件 | 上传、预签名上传、下载、预览、删除；恶意文件拒绝 | 扫描拒绝无落库/无残留对象，写审计 |
| 自动化/通知 | 事件触发与 `automation:scan`；五通道投递/重试/降级 | 发件箱状态正确，关停开关可跳过 |
| Agent/AI 问答 | 运行 Agent、问答引用/拒答、评测门禁、Prompt 版本 | 只写 AI 专属字段与 B13，审计完整 |
| 看板 | 看板列表/数据/下钻/缓存 | 权限与数据范围正确，60s SafeCache |
| 运维健康 | `/metrics`、`ops:health-report`、`ops:heartbeat`、备份/演练报告 | 指标/告警/健康页状态一致 |
| 审计导出 | `audit:export`、`audit:archive`、管理 API | NDJSON 可解析、manifest SHA-256 一致、写审计 |
| H5/PWA | 登录、MFA、待办审批、动态表单、扫码/拍照、离线重试、消息中心 | 移动端主流程通过，弱网恢复无重复提交 |

## 3. 非功能验收

- 性能：按 `scripts/perf/k6-smoke.js` 执行基线与加压测试，记录 p95/错误率/队列深度（目标 p95 < 1s、错误率 < 1% 基线内）。
- 安全：执行 `scripts/security/security-check.sh`、独立 SAST/DAST/渗透测试（P6-SEC-04），高危问题清零。
- 备份恢复：至少一次完整恢复演练并保存 JSON 报告，RPO/RTO 实测值与文档一致。
- 监控告警：按 `deploy/monitoring/` 接入并触发一次演练告警（停止 scheduler / 构造队列积压）。
- 关停开关：验证至少 3 个关键开关（如 `llm`、`dashboards`、`h5`）的租户关闭与环境急停行为。

## 4. 上线签字

- 业务负责人：主流程 UAT 通过，遗留问题有 owner 与时限。
- 技术负责人：门禁全绿、备份/演练/回滚方案确认。
- 安全/合规负责人：扫描/渗透/审计导出/WORM 归档确认。
- 运维负责人：监控告警、值班表、runbook 与容量基线确认。
