[English](README.en.md) | 简体中文

# AI Industry — 多行业协同管理平台（自建版：通用底座 + 行业包）

> 自主建设的多行业全流程协同管理系统：通用底座 + 可插拔行业包；后台选行业，自动套用该行业的表结构、流程、角色、表单、自动化、Agent 与看板
>
> 在线站点：[中文](https://package.erik.xyz/ai-industry/) · [English](https://package.erik.xyz/ai-industry/en/)

## 简介

本仓库为**方案 B（自建版）**的代码、文档与静态站点仓库，对应多平台版 `../ai-industry-saas`（钉钉 / 企业微信 / 飞书）。自建版去除对第三方平台的依赖，将表格、卡片表单、自动化、审批、通讯录权限、Agent 工具网关全部自建，形成独立可控的业务系统。

采用「**通用底座 + 行业包**」架构：

- **通用底座**：租户/用户/角色权限、通用数据表 B1-B20、审计、通知、审批、Agent 工具网关与运行时、行业包引擎、动态表单/看板查询框架，以及**后台选行业初始化**与**受控行业切换/升级**机制。
- **行业包**：声明式定义该行业的主对象、数据表、状态机流程、角色、表单、自动化、Agent、看板、字典/编码与防呆规则。租户初始化时选择一次行业，系统自动在租户 schema 建表并套用全部配置；后续切换行业或升级行业包走受控流程。
- **文档与站点**：文档（规划、详细设计、开发任务规划、14 个行业包配置）、代码与中英双语静态站点（`site/`）统一在 `main` 分支维护。
- **状态（v1.15.1，2027-01-02）**：P1-P5 后端与界面主体集中落地。v1.5.0 新增：Agent 运行时（AgentRunner/工具循环/JSON Schema 校验修复/Token 费用与 B13）、AI 问答（权限/引用校验/拒答/反馈）、提示词与 schema 版本/评测门禁（`agents:run`/`agent:eval`）；同包升级/快照/回滚、B20 租户覆盖层、漂移巡检/修复/对账；受控切换 SW1-SW10、归档只读查询与审批+双人复核清理；业务 HTTP API（元数据/实体 CRUD/动作/导出、表单提交、附件、审批中心）；Filament 5 管理端（动态实体/表单/选行业向导/配置与主数据/通知模板/Agent 运行页）；Vue 3 H5/PWA（登录改密、待办审批、动态表单/草稿/弱网重试、扫码拍照上传、消息中心与偏好）；14 个行业包（TEXT/CONS/CHGR/LIGHT/FURN/DSGN/HW/COMP/CRAFT/TOY/PKG/MED/GARM/MOLD）完整声明式配置；业务关停开关框架（`feature.<key>.enabled` + `FEATURE_<KEY>_ENABLED` 全局急停，API `503 FEATURE_DISABLED`/CLI/队列生效）；行业展示排序统一 MOLD 置后。此前能力包括认证/RBAC/包引擎/表单/状态机/RecordService/审批/工作日历/附件/LLM 网关/API 加固/SafeCache/备份 PITR/日志分区/`erik_` 表前缀等全部保留。v1.15.0 完成删除治理与二次确认、订单锁单/冻结动作执行、英文基础语言 + zh_CN 多语言切换与全量文档/站点同步。v1.15.1 修复剩余多语言限制：行业包业务元数据/提示词英文词典、配置注释英文、Laravel 校验与框架消息完整 zh_CN 翻译、H5 响应式切换与中文词典按需加载。推进中：P6 联调试运行与安全验收、行业包跨表业务动作与边界补全、其余二期扩展。
- **v1.6.0 生产就绪加固（已发布）**：可观测性与运维健康（`/metrics` 令牌保护、`ops:heartbeat`、`ops:health-report`、`/api/v1/admin/ops/health`、Filament 运维健康页）；MFA/TOTP 双因子（API、管理端登录与账号安全页、H5 登录与个人中心绑定/恢复码/限流）；附件恶意文件扫描（`signature` 内置特征 / `clamav` 流式扫描，失败关闭并审计）；审计日志 NDJSON 导出（API/CLI）；高增长表生命周期报告（`maintenance:lifecycle-report`）；安全门禁脚本（密钥扫描、SBOM、`scripts/security/security-check.sh`）；其余生产化/运营/生态任务已列入 `docs/开发任务规划.md` 新增任务清单。
- **v1.7.0 延续批次（P0 生产/安全/运维）**：`deploy/monitoring/`（Prometheus 抓取、8 条告警规则、Grafana 仪表盘与接入文档）；恢复演练证据链（`restore-drill.sh` 自动报告目录 + `ops:health-report` 的 `restore_drill` 新鲜度/成功检查）；`audit:archive`（NDJSON + SHA-256 manifest + WORM 上传钩子）；`maintenance:prune`（高增长表终态行 dry-run/确认清理与审计）；管理端「账号安全（MFA）」页 `/admin/account-security`；`docs/ops/{runbooks,performance,uat}.md`、`scripts/perf/k6-smoke.js`。
- **v1.8.0 安全会话增量（已发布）**：API 会话管理（`/me/sessions*` 列表/撤销/撤销其他，管理端会话管理，`session.revoke*` 审计）；管理员 MFA 重置 API（`POST /api/v1/admin/users/{id}/mfa/reset`，`mfa.admin_reset` 审计）与管理端账号安全页 API 会话区；功能开关租户级灰度 `feature.<key>.rollout_percent`（API/CLI/Validator，确定性分桶）；`scripts/security/dast-smoke.sh` 未认证 DAST 冒烟脚本；商业授权联系 `erik@erik.xyz`。
- **v1.9.0 运维管理台与故障注入批次（已发布）**：管理端审计日志只读页 `/admin/audit-logs`（`admin:audit:read`，筛选/详情/租户隔离/脱敏）；故障注入测试（发件箱积压、`failed_jobs`、备份缺失/过期、恢复演练失败）；`scripts/ops/scheduled-drill.sh` 定期恢复演练包装；`docs/ops/runbooks.md`/`backup-restore.md`/`security.md` 更新。
- **v1.10.0 管理端运营中心与安全策略批次（已发布）**：队列与任务监控页 `/admin/queue-monitor`（积压/最久等待/失败统计、按队列筛选、失败任务单条重试与 `queue.retry` 审计）；租户用量与软配额（`TenantUsageService`、`/admin/tenant-usage`、`tenant:usage` CLI、`config/tenancy.php` 与 B14 `quota.<metric>` 校验/80% 告警）；强制 MFA 策略（`MfaPolicyService`、B14 `security.mfa.require_all`/`required_roles`、管理端未绑定重定向账号安全页、`/api/v1/admin/*` 403 `MFA_SETUP_REQUIRED`、登录/`me` 返回 `mfa_setup_required`）；`docs/ops/{observability,security}.md` 与任务规划更新。
- **v1.11.0 一键安装与静态站点公开边界（已发布）**：新增根目录 `install.sh` 一键安装脚本（自动检测 Docker Compose 环境、克隆仓库、生成 `.env` 密钥与配置、构建启动、等待 `/healthz`、初始化 OSS 访问密钥与 bucket）与 `php artisan system:bootstrap` 初始化命令（创建平台租户与 `BASE_PLATFORM_ADMIN` 管理员、幂等发布 7 个内置行业包）；README/静态站点补充一键安装教程；静态站点移除版本日志与开发任务清单/开发功能规划/内部设计文档等敏感内容，仅保留公开产品介绍、安装与使用说明；GitHub Actions CI 保持仅 `workflow_dispatch` 手动触发、不随 push/PR 自动执行。
- **v1.11.1 一键安装与 Docker 构建修复（已发布）**：修复全新 Docker 构建与一键安装阻塞问题——`docker/Dockerfile` 不再依赖未提交的 `composer.lock` 并移除 PHP 8.5 已内置的 OPcache 重复安装；新增 `docker/oss/Dockerfile` 从固定 oss 发行包构建并复制 Cargo `vendor/` 补丁，同步更新 `docker-compose.yml`/`docker/oss/oss.toml`/`docker/README.md`；修复全新安装 `/healthz` 在 `core,public` 搜索路径下找不到 `public.erik_jobs` 的问题（`HealthController` 增加 PostgreSQL `to_regclass()` 回退）；`install.sh` 增加 `--oss-port`、按 `config/app.php` 对齐 `APP_VERSION`、识别 OSS 访问密钥已存在的中文响应；完成隔离环境端到端安装、健康检查、OSS bucket 初始化、平台管理员创建、7 包发布、API 登录与幂等重跑验证。
- **v1.12.0 安全加固、H5 修复与客户端 API 域名配置（已发布）**：强制改密（API `EnsurePasswordChanged` 返回 403 `PASSWORD_CHANGE_REQUIRED`，管理端重定向 `/admin/account-security` 并新增页面改密；新增 `php artisan user:reset-password` 重置租户用户密码、解除锁定并强制下次登录改密；租户初始化向导一次性展示生成的初始密码）；LLM 端点安全（`base_url` 默认拒绝回环/私网/链路本地/云元数据地址，本地目录 Provider 允许回环，`LLM_ALLOW_PRIVATE_NETWORKS=true` 显式放开私网，LLM HTTP 客户端禁用重定向）；B17 往来主数据联系方式经 Encryptable 落库加密并加宽列（`contact_phone` 255 / `contact_email` 512）；H5 客户端 API 基础地址可配置（`H5_API_BASE_URL` → `window.__H5_CONFIG__.apiBaseUrl`，默认 `/api/v1`，支持跨域名绝对 URL）；H5 修复（按 `record_id` 加载表单、允许动作直接执行、附件上传/分片直传与失败保留、站内消息并发已读、外链打开、焦点恢复、离线队列版本保留）；管理端修复（租户向导会话恢复与步骤校验、往来主数据分页/筛选、当前租户上下文）；根路径 `/` 重定向 `/admin`；CI 增加 H5 类型检查/测试/构建任务；Docker Nginx/PHP 上传限制放宽至 100MB（内存 512M），`OSS_ENDPOINT` 可由 `.env` 覆盖，`install.sh` 可对齐既有 `APP_URL`/`APP_VERSION`；静态站点英文内链与搜索重试修复。
- **v1.15.1 多语言限制项修复**：行业包业务元数据（字段标签/帮助/占位符、表单/分组/动作、字典项、状态/角色/看板/Agent 名称、主对象、行业包名称与描述）通过 `PackI18n` 与 14 包 `packs/<pack>/i18n/en.json` 按 UI locale 输出英文（YAML 源码与已安装定义保持中文源，未命中回退中文）；英文 locale 下 `PromptRegistry` 自动读取 `packs/<pack>/prompts/en/*.md`（103 个提示词），缺失回退中文；`config/security.php`、`config/plugin/erikwang2013/encryptable/app.php`、`config/app.php` 注释全部改为英文；`lang/zh_CN/validation.php` 补齐 Laravel 全部内置校验规则并新增 `lang/zh_CN/{auth,passwords,pagination}.php`；H5 语言切换响应式即时生效（移除整页刷新，服务端偏好仅在浏览器无本地选择时应用），中文词典拆为独立异步 chunk 按需加载（主包约 193KB→162KB，gzip 71KB→59KB）；新增 `PackI18nTest` 与 H5 响应式切换/校验规则用例，全量 PHPUnit 1102 项（1097 通过 / 5 skipped / 155215 断言）与 H5 Vitest 99 项通过。
- **v1.15.0 多语言、删除治理与订单锁单（已发布）**：应用、管理端、H5 与行业包外显文案改为英文基础语言并内置 `lang/zh_CN.json` / H5 中文词典，支持 `X-Locale`、用户 `locale` 偏好（`PATCH /api/v1/me/locale` + `sys_user.locale`）、租户 `locale` 与 `Accept-Language` 解析，H5 登录/个人中心与管理端提供中英文切换；删除治理（业务记录 `DELETE /api/v1/entities/{entity}/{id}` 必须 `confirm=true`，仅 `admin:data:destroy` 超级权限默认物理删除并可 `hard=false` 软删，其他账号仅软删且硬删 403；往来/字典/工作日历非超管仅停用或软删、超管硬删，工作日历新增 `deleted_at` 软删与部分唯一索引；附件/草稿/队列删除二次确认）；订单锁单（状态机执行 `freeze/unfreeze/record` 动作，冻结记录写保护 423 `RECORD_FROZEN`，仅超级权限显式解冻或状态机解冻迁移）；修复软删默认状态为 `cancelled`/`voided` 以匹配包字典约束；文档与静态站点同步至 v1.15.0（1097 测试 / 119953 断言）。
- **v1.14.0 新增 7 个行业包与全量缺陷修复（已发布）**：新增 HW/COMP/CRAFT/TOY/PKG/MED/GARM 七个行业包（内置 14 包 / 241 张业务表 / 199 角色 / 368 表单 / 317 自动化 / 103 Agent / 119 看板），行业包目录排序加入新包（MOLD 仍置最后）；状态机写保护与审批闭环（禁止更新直写状态机 `status`、`approve/reject` 表单走状态迁移、动作接口/表单支持 `approval_id` 且审批证据绑定 transition 并一次性消费、审批通过自动执行绑定迁移、新增 `POST /api/v1/approvals/{businessType}/{businessId}/request`、`approval.route.default` 兜底）；修复 TEXT 定时扫描（内联 scan + 校验器校验 `trigger.scan`）、自动化失败告警按 `system_admin` 角色解析、批次覆盖并发加锁、迁移跳过高于 manifest 版本的未来块、索引重名前置校验、Guard 嵌套深度上限与 `not in`/null 语义、`pack:validate` 小写包 ID、`create_approval` 审计 actor_type；安全修复（MFA 校验行锁防重放、LLM DNS rebinding 连接 IP 固定、审批详情敏感附件元数据过滤与 schema 缺失脱敏失败关闭、附件删除统一可写校验、`/metrics` 排除拒绝审计并限流）；H5 修复并重建 `public/h5`（bigint/decimal 精度、扫码多字段匹配、离线队列自动 flush 状态、字典缓存登出清理、单附件 `multiple` 生效、待办页码/消息计数、触控目标 44px、上传/下载 URL 校验、表单 lookup 标签刷新、日期时间秒保留、弹窗焦点陷阱）；运维加固（Nginx 修复 `/h5` 目录 403、HTTP 安装关闭 apidoc HTTPS 强制、恢复后重放运行角色默认权限、WAL 归档 `.history` 保留与 basebackup 锚定及归档监控告警、备份禁用不再记为成功、磁盘检查多卷、worker 停机宽限 960s、发布构建复制 `packs/` 且缺失时 bootstrap 失败、`install.sh` 密钥改 stdin、恢复/演练脚本错误检测与重试）；测试与文档（全新库自动建 `core` schema、角色隔离测试使用密码认证、OSS 签名断言范围化、14 包站点/README/llms/search-index/sitemap 同步）；删除治理与锁单（业务记录默认软删、仅 `admin:data:destroy` 可硬删，所有删除接口与界面要求二次确认；往来/字典/工作日历非超管仅停用或软删、超管硬删；附件与草稿删除确认；状态机 `freeze/unfreeze/record` 动作落地、冻结记录写保护 423 `RECORD_FROZEN`）；多语言（英文基础语言 + `lang/zh_CN.json` 翻译；`SetLocale` 按 `X-Locale`/用户 `locale`/租户 locale/`Accept-Language` 解析；API `PATCH /api/v1/me/locale` 保存用户语言；H5 与 Filament 管理端文案改为英文源 + 中文词典并支持中/英文切换；新增 `sys_user.locale` 与工作日历 `deleted_at` 迁移）。
- **v1.13.0 安全加固、运维加固与 H5 修复（已发布）**：一键安装默认 `APP_ENV=production` / `APP_DEBUG=false` / `LOG_LEVEL=info`，Docker 首次初始化创建非超级用户数据库运行角色（`DB_RUNTIME_*` / `DB_SCHEMA_RUNTIME_ROLE`），迁移/DDL 使用 schema owner；默认 `APIDOC_AUTH_ENABLE=true`，安装脚本生成 `APIDOC_PASSWORD` / `APIDOC_SECRET_KEY` / `OPS_METRICS_TOKEN`；附件下载按业务记录校验读权限与 DataScope；LLM `base_url` 拒绝短写/八进制/十六进制 IP 及解析到私网的域名并在读取已存配置时复检、错误不回显上游正文；通知 outbox 去重键与行业包幂等键改为按租户唯一；审批动作在事务内锁定 subject 并条件更新状态；MFA 策略查询 fail-closed、MFA 失败计数原子化与独立限流、改密撤销其他会话、登录错误统一；WAL 归档按 `WAL_RETENTION_DAYS` 清理并增加容器日志轮转；备份默认启动即跑、失败写状态并带健康检查、自动执行恢复演练、完整校验先于发布/清理、支持附件卷归档与异地保留；Prometheus 抓取目标改为 `nginx:80`；worker/job 超时与 `retry_after` 对齐、`RunAgentJob` 事务提交后派发；新增 `config/cors.php` 与 `CORS_ALLOWED_ORIGINS`；提交 `composer.lock`、补齐 `.dockerignore`；H5 审批中心字段/空状态/分页修复、预签名上传字段修复、草稿落盘、加载更多保留列表、iOS 扫码提示、静态站点移除第三方统计；新增跨租户唯一约束与回归测试。
- **不做**：微服务拆分、消息中间件、原生 App、一期不做小程序与 SSO。

## 架构设计

<img src="docs/diagrams/zh/architecture.svg" alt="AI Industry 总体架构图：客户端、HTTPS/Nginx、Laravel 13 中间件链、已落地领域服务（含自动化、通知、工具网关、看板、导入/数据治理与初始化 API）、LLM 网关、PostgreSQL 16 与对象存储、队列/调度器及运维治理（备份/PITR、分区、erik_ 前缀）" width="980">

- **客户端与入口**：PC 管理端 Filament（Livewire/Blade + Widgets + ECharts）与移动端 H5/PWA（Vue 3 + TypeScript + Vite）均已落地，统一经 HTTPS / Nginx（TLS 终止、反向代理）进入 Laravel 13（php-fpm）；API 客户端（H5、第三方服务、系统集成）走 `/api/v1`。
- **API v1 中间件链**：RequestId → security-php → AuditContext / DenialAudit → `throttle:api` → `api-signature`（可选）→ `api-encrypt`（可选）→ `auth:sanctum` → `tenant` → RBAC / FieldMasker → Controller V1 → Service 层，详见[请求周期](#请求周期)。
- **模块化单体**：一个代码仓库，按 通用底座 / 行业包定义 / 业务 API / Filament 管理端 / 移动 H5 / 自动化 / Agent / 通知 分层，不拆服务。
- **领域服务层**：单一写入口、单一事务边界、B12 仅追加审计；已落地 Auth V1/RBAC、Pack 引擎（DDL/迁移/安装激活/健康检查/目录）、Automation（引擎/扫描/动作执行/幂等/audit）、Notification（服务/模板/偏好/收件人/通道适配/发送任务/升级扫描/通道健康）、Config B14/字典 B19/往来主数据 B17/工作日历 B15 API、Form/Import/DataRequest/Retention/ArchiveExport、Query 安全查询 DSL、Dashboard 查询服务、Agent 工具网关（9 工具）、Calendar、Attachment、SafeCache、LLM 网关（`App\Domain\Llm`）。
- **LLM 网关**：`ProviderCatalog` 内置 21 个 Provider（国际 6 / 国内 13 / 本地与自定义 2），三套协议适配器（OpenAI 兼容 / Anthropic / Gemini），统一 `LlmManager::chat()` / `test()`；租户配置 `llm.default_provider` / `llm.providers` 写入 B14，`api_key` 以 `enc:v1:` AES-256-GCM 密文落库；管理端 `/api/v1/admin/llm/*` 与业务对话 `/api/v1/llm/chat`，外部模型 API 均在数据库事务外经 Laravel HTTP 客户端调用。详见[大模型支持与管理配置](#大模型支持与管理配置llm-gateway)。
- **多租户与行业隔离**：`core` schema 放通用表 B1-B20 与行业包元数据；每租户 `tenant_<id>` schema 放当前行业包业务表；切换/升级归档为只读 `archive_<tenant_id>_<时间戳>` schema。所有物理表统一使用 `erik_` 前缀（`DB_PREFIX=erik_`，如 `core.erik_sys_user`、`core.erik_operation_log`、`tenant_<id>.erik_mold_project`）；manifest 中的 `table_name` 仍写逻辑名，连接前缀与 DDL 自动映射到物理名。
- **存储与异步**：PostgreSQL 16（业务 + B12 + B18 + 领域事件同一事务提交，核心表与租户表统一 `erik_` 前缀；`core.erik_operation_log` 按 `created_at` 月度 RANGE 分区）；附件表单文件（默认 ≤20MB，可按租户配置至 100MB）存本地挂载卷，设计/大文件走 [oss](https://github.com/erikwang2013/oss) 或 [MinIO](https://github.com/minio/minio)（S3 兼容，预签名下载、版本可追溯）；Queue Worker / Laravel Schedule 承担定时扫描、通知发送与升级、留存扫描、分区维护与存储巡检；备份服务 `docker/backup` 负责持续 WAL 归档、加密基线备份、校验与恢复演练（PITR）。
- **部署**：Docker Compose（nginx + php-fpm + queue worker + scheduler + backup + postgres + oss/MinIO），单机 4C8G / 100GB 起步，HTTPS 必须开启（H5 相机扫码依赖安全上下文）；备份/PITR、日志分区与存储巡检见 `docs/ops/backup-restore.md` 与 `docs/ops/partitioning.md`。
- **运行态与一致性**：任务锁用数据库锁，不引入 Redis；每个写命令只有一个 PostgreSQL 事务边界（业务表 + B12 审计 + B9 发件箱 + B18 幂等记录 + 队列任务同事务提交），事务内禁止外部网络调用；写接口支持 `Idempotency-Key` 幂等重放，队列与发件箱用租约抢占和过期回收，外部副作用按 at-least-once 处理，长流程失败按补偿清单回滚。
- **安全与平台组件**：erikwang2013/security-php（WAF 与安全响应头）、encryptable（敏感字段加密）、encryption（LLM API Key 加密使用）、apidoc-php（`/apidoc`）；LLM `api_key` 以 `enc:v1:` 密文存储并只回显掩码，`scripts/obfuscate-release.php` 负责发布构建混淆。

### 技术选型

| 层 | 选型 |
|----|------|
| 后端 | PHP 8.5 + Laravel 13 + Laravel Sanctum；Filament + Filament Shield 在前端阶段接入 |
| PC 管理端 | Filament（Livewire/Blade）+ Widgets + ECharts |
| 移动端 | Vue 3 + TypeScript + Vite + PWA（响应式 H5，可添加到主屏） |
| 数据库 | PostgreSQL 16（`core` schema 通用表 B1-B20 + 租户 schema 行业包业务表） |
| 对象存储 | [oss](https://github.com/erikwang2013/oss) 或 [MinIO](https://github.com/minio/minio)（S3 兼容） |
| 认证与权限 | 会话登录（后台）/ Sanctum 令牌（H5）+ RBAC + 服务层行级数据范围 + 动态授权 |
| 安全与接口文档 | erikwang2013/security-php（安全中间件与响应头）+ encryptable（敏感字段加密）+ encryption + apidoc-php（`/apidoc` 接口文档）；应用层限流、HMAC 签名防重放与报文加解密（`config/api_security.php`、`config/rate_limit.php`） |
| 缓存防护 | 自研 `SafeCache`（Cache Aside + 互斥锁 + 负缓存 + TTL 抖动 + 过期回退，`config/cache_safe.php`） |
| 定时与队列 | Laravel Schedule + database queue + Supervisor 常驻 worker |
| 通知 | 通道适配器：企业微信 webhook / 微信服务号模板消息 / SMTP 邮件 / 短信（降级） |
| AI | 多厂商 LLM 网关 `App\Domain\Llm`：ProviderCatalog 内置 21 个 Provider，OpenAI 兼容 / Anthropic / Gemini 三协议适配，Laravel HTTP 客户端调用；租户级 B14 配置（`base_url` / `api_key` / `model`）加密存储，支持管理端 API 与 CLI 配置、测试、对话；行业包定义 Agent/提示词/schema 与 JSON Schema 结构化输出 |
| 部署运维 | Docker Compose + Nginx + Let's Encrypt + 结构化日志 + `/healthz` + 每日备份；发布构建见[代码混淆与发布构建](#代码混淆与发布构建) |

## 功能设计

<img src="docs/diagrams/zh/features.svg" alt="AI Industry 功能设计图：基础后端能力、v1.4.0/1.5.0 新增能力（自动化、通知、管理配置 API、导入与数据治理、工具网关与看板、选行业初始化、Agent 运行时/问答、升级与受控切换、业务 API、管理端/H5、关停开关、备份/PITR、分区与 erik_ 前缀）与 P2-P6 剩余路线图" width="980">

**已落地（后端服务层 / 管理端 / H5 / 行业包）**：认证与账号安全；RBAC / 数据范围 / 字段裁剪 / Gate；行业包引擎（含 `pack:list` / `pack:health` 与目录排序 MOLD 最后）；后台选行业初始化 API（INIT1-6/8/9，租户创建、预览、安装、参数、激活、操作进度与自检报告）；管理端配置 API（B14 通用配置、B19 字典项、B17 往来主数据、B15 工作日历）；动态表单；状态机 / Guard DSL；RecordService 统一写入口；通用审批；附件服务；LLM 网关与多厂商接入；自动化引擎（事件触发 + `automation:scan` 定时扫描 + 动作白名单 + B18 幂等/递归防护/连续失败告警）；通知引擎与消息中心（模板/偏好/收件人、通道适配与降级、租约重试、`notifications:*` 命令、升级扫描）；CSV 导入（预览 dry-run + HMAC 批次令牌 + 单事务提交/幂等/失败回滚）；数据请求 B16 与留存扫描（`retention:scan` 生成清理待办，不物理删除）；归档导出包（zip/JSON、NDJSON、脱敏、校验和与审计）；Agent 工具网关（9 个受控工具、字段脱敏与 DataScope、结构化错误）与安全查询 DSL/看板 API（`/api/v1/dashboards`、60s SafeCache、B20 覆盖合并）；API 安全加固；SafeCache；备份/PITR/恢复演练脚本与 `docker/backup`；`core.erik_operation_log` 月度分区与 `maintenance:*` 命令；`erik_` 表前缀与旧库升级迁移；平台组件（security-php、encryptable、encryption、apidoc-php、`scripts/obfuscate-release.php`）。

**推进中 / 规划（3 项）**：P6 联调试运行与安全验收；行业包跨表业务动作与边界补全（各包 shortcut 标注项）；其余二期扩展 X1-X25（INIT7 初始数据导入走已提供的 CSV 导入 API）。

## 请求周期

<img src="docs/diagrams/zh/request-lifecycle.svg" alt="AI Industry 请求周期图：从客户端到统一响应包络的中间件顺序、LLM 分支、v1.4.0/1.5.0 领域/异步分支（自动化、通知、导入、数据请求、Agent、升级/切换、关停开关、工具网关/看板、管理配置/初始化、归档、运维治理）、错误路径与单一事务边界" width="980">

### 中间件顺序

1. **全局前置**：`RequestId`（校验或生成 `X-Request-Id` 并在响应头回写，含异常响应）→ `security-php` 的 `SecurityMiddleware`（WAF 与安全响应头，先于路由与认证，阻断请求不触达数据库）。
2. **全局后置**：`AuditContextMiddleware`（审计上下文：IP / 终端 / 来源）→ `DenialAuditMiddleware`（401/403/423 拒绝写入 B12 审计）。
3. **`/api/v1` 路由组**（`routes/api.php`）：`throttle:api` → `api-signature` → `api-encrypt`，再按优先级插入 `auth:sanctum` → `AuditIdentityMiddleware` → 绑定与授权（`SubstituteBindings` → `Authorize`）。优先级在 `bootstrap/app.php` 定义：限流早于签名，签名早于报文加解密，认证排在加解密之后，`AuditIdentityMiddleware` 紧随认证。
4. **登录路由**：`POST /api/v1/auth/login` 额外叠加 `throttle:login` 与 `throttle:login-ip`，不挂 `auth:sanctum` 与 `tenant`（登录请求内按 `tenant_code` 解析租户）。
5. **认证与业务路由**：`POST /api/v1/auth/logout`、`POST /api/v1/auth/logout-all`、`GET /api/v1/me`、`PUT /api/v1/me/password` 挂 `auth:sanctum` + `tenant`；LLM 路由（`admin/llm/*`、`llm/chat`）、管理端配置（`admin/configs*`、`admin/dictionaries/*`、`admin/partners*`、`admin/work-calendar*`、`admin/tenant*`、`admin/packs*`、`admin/pack-operations/*`、`admin/retention/summary`、`admin/archives/export`、`admin/archives*`、`admin/notification-templates*`、`admin/features*`、`admin/pack-switch*`、`admin/tenants/{id}/overrides*`、`admin/tenants/{id}/pack-upgrade*`）、通知中心（`notifications*`、`me/notification-preferences`）、导入（`import/preview|commit|template`）、数据请求（`data-requests*`）、看板（`dashboards*`）、业务 API（`meta/*`、`lookup`、`entities/*`、`forms/{code}/submit`、`attachments/*`、`approvals/*`）、Agent/问答（`agents*`、`agent-runs*`、`qa/*`）与关停开关均挂 `auth:sanctum` + `tenant`（或 `feature:<key>`）并按 `admin:*` / 业务权限校验；详细路由与权限见[v1.5.0 能力](#v150-新增能力全栈主体升级切换业务-api-与关停开关)与[v1.4.0 能力](#v140-能力后端-api-与领域能力)；`tenant` 解析 active 绑定（`tenant_<id>` / `pack_id` / `pack_version`），终止租户返回 403 `TENANT_TERMINATED`，缺失返回 403 `TENANT_NOT_FOUND`，冻结租户的写方法（POST/PUT/PATCH/DELETE，`/api/v1/auth/*` 豁免）返回 423 `TENANT_FROZEN`。
6. **业务处理**：RBAC / FieldMasker 判定权限与数据范围 → Controller V1 校验（422）→ Service 层在单一 PostgreSQL 事务内落库（业务表 + B12 审计 + B18 幂等 + 领域事件）；通知经 outbox/队列任务（`SendNotificationJob` 租约、重试、降级通道）发送；自动化由事件或 `automation:scan` 定时触发，动作白名单默认拒绝 `call_webhook`；工具网关、看板与 Agent 运行时在服务层统一应用 DataScope/FieldMasker 与安全查询 DSL 限制；业务关停开关在中间件与服务层同时生效。
7. **响应**：`ApiResponse` 输出统一 envelope；`X-Request-Id` 始终回写；异常响应经由 `exceptions->respond` 钩子补 `request_id`，加密请求的异常响应同样加密返回。

### 安全开关（默认关闭）

- **接口签名**（`api-signature`，`API_SIGNATURE_ENABLED=false` 默认关闭）：开启后要求 `X-Timestamp`、`X-Nonce`、`X-Signature` 三个请求头。时间戳须为纯数字且与服务器时间偏差在容忍窗口内（默认 300 秒）；nonce 匹配 `[A-Za-z0-9._-]{8,64}`；签名串为 `METHOD\nREQUEST_URI\nTIMESTAMP\nNONCE\nsha256(raw body)` 的 HMAC-SHA256（64 位小写十六进制，比较常量时间）；HMAC 校验通过后才用 `Cache::add` 记录 nonce 防重放（默认 TTL 600 秒）。
- **报文加解密**（`api-encrypt`，`API_PAYLOAD_ENCRYPTION_ENABLED=false` 默认关闭；`API_PAYLOAD_ENCRYPTION_FORCE=true` 强制所有 `/api/v1` 请求按加密处理）：请求体为 JSON 对象/数组密文的 base64；响应加密为 base64 并带上 `X-Payload-Encrypted: 1`、`Content-Type: text/plain; charset=UTF-8`；支持 `aes-256-gcm`（默认）、`aes-256-cbc-hmac`、`sm4-cbc`、`zuc-128`，以及启用 sodium 扩展时的 `sodium-xchacha20`。

### 错误码

| HTTP | code | 触发场景 |
|------|------|----------|
| 429 | `RATE_LIMITED` | `throttle:api` / `throttle:login` / `throttle:login-ip` 越限，响应带 `Retry-After` 头 |
| 401 | `SIGNATURE_MISSING` | 开启签名但缺少签名请求头 |
| 401 | `SIGNATURE_EXPIRED` | 时间戳超出容忍窗口 |
| 401 | `SIGNATURE_INVALID` | 时间戳/nonce/签名格式非法或 HMAC 校验失败 |
| 409 | `REPLAY_DETECTED` | nonce 重放（缓存已存在） |
| 500 | `SIGNATURE_MISCONFIGURED` | 开启了签名但 secret 为空或少于 16 字符（fail-closed） |
| 400 | `PAYLOAD_DECRYPT_FAILED` | 请求体解密失败 |
| 400 | `PAYLOAD_INVALID` | 解密后的明文不是 JSON 对象/数组 |
| 500 | `PAYLOAD_ENCRYPTION_MISCONFIGURED` | 开启了报文加密但 key 非法或 cipher 不支持（fail-closed） |
| 401 | `UNAUTHENTICATED` | `auth:sanctum` 未认证或令牌失效 |
| 403 | `TENANT_TERMINATED` / `TENANT_INACTIVE` | 租户已终止 / 未激活（仅在用户名与密码校验通过后返回） |
| 423 | `TENANT_FROZEN` | 冻结租户发起写操作（`/api/v1/auth/*` 豁免） |
| 403 | `FORBIDDEN` | RBAC / 数据范围越权（同时写入拒绝审计） |
| 422 | `VALIDATION_FAILED` | 请求校验失败，`errors` 给出字段明细 |
| 401 / 422 / 423 / 503 | `INVALID_CREDENTIALS` / `PASSWORD_POLICY_VIOLATION` / `PASSWORD_REUSED` / `INVALID_OLD_PASSWORD` / `ACCOUNT_LOCKED` / `MFA_LOCKED` / `MFA_POLICY_UNAVAILABLE` 等 | 认证与账号安全业务错误（`AuthException` 统一渲染）；未知租户、用户名不存在、重名未提供租户编码与密码错误统一返回 401 `INVALID_CREDENTIALS`；账号锁定只在密码正确后返回 423 `ACCOUNT_LOCKED`；强制 MFA 策略查询异常 fail-closed 返回 503；启用 MFA 后登录需 `mfa_code` |
| 403 | `PASSWORD_CHANGE_REQUIRED` | 用户 `must_change_password=true` 时调用业务 API（仅放行 `/api/v1/me`、`/api/v1/me/password` 与登出） |

### 统一响应 envelope

- 成功：`{"code": 0, "message": "ok", "data": ..., "request_id": "..."}`
- 失败：`{"code": "ERROR_CODE", "message": "...", "errors": {...}, "request_id": "..."}`（`errors` 仅校验类错误出现）

## v1.5.0 新增能力（全栈主体、升级切换、业务 API 与关停开关）

v1.5.0 在 v1.4.0 后端闭环之上补齐管理端、H5、Agent、升级/切换/归档与业务关停开关；全部能力沿用 `auth:sanctum` + `tenant` + RBAC/DataScope/FieldMasker 与 B12 审计。

### Agent 运行时、AI 问答与评测（`App\Domain\Agent`）

- **Agent 运行时**：`AgentRunner` 以受约束 JSON 工具调用协议循环执行（`{"tool_call":...}` / `{"final":...}`），`AgentRegistry` / `AgentDefinition` / `PromptRegistry` / `AgentModelClient` / `AgentPromptBuilder` / `AgentRunStore` 负责定义加载、模型调用、运行记录与 B13 `agent_run`；`JsonSchemaValidator` 校验工具参数与最终输出并在失败时修复重试（最多 2 次）；累计 Token 费用与耗时；`RunAgentJob` 异步执行，`php artisan agents:run` 手动触发。
- **AI 问答**：`QaService` 按角色/数据范围/字段裁剪校验，回答要求主对象与记录引用，无依据时拒答；`POST /api/v1/qa/ask`、`POST /api/v1/qa/feedback` 记录问答与反馈。
- **提示词版本与评测**：提示词与 JSON Schema 版本激活/回滚；`AgentEvalService` 与 `php artisan agent:eval`（别名 `prompt:eval`）执行定义校验与红队评测门禁。
- **管理 API**：`/api/v1/agents`、`/api/v1/agents/{code}/run|versions`、`/api/v1/agent-runs*`，权限由 `agent` 资源与角色原型匹配。

### 行业包升级、覆盖层与漂移治理

- **同包升级**：`PackSnapshotService` / `PackUpgradePreviewer` / `PackUpgradeService` / `PackUpgradeFailureHandler` / `PackManifestDiff` 支持预览差异、升级前快照、执行与失败回滚；命令 `pack:preview`、`pack:upgrade`、`pack:rollback`（`--tenant` / `--to` / `--operation`）；管理 API `/api/v1/admin/tenants/{id}/pack-upgrade*` 与 `/api/v1/admin/pack-operations/{opId}/rollback`。
- **B20 租户覆盖层**：`TenantOverrideService` / `TenantOverrideValidator` / `TenantOverrideMergeService` / `TenantOverrideEffects` / `TenantOverrideDashboardValidator`，管理 API `/api/v1/admin/tenants/{id}/overrides*`；看板查询合并 B20 覆盖。
- **漂移治理**：`PackDriftService` / `PackRepairService` / `PackReconcileService`，命令 `pack:drift`、`pack:reconcile`、`pack:repair`（只读报告/安全修复/每日对账调度 `pack:reconcile`）。

### 受控切换、归档查询与清理

- **SW1-SW10 受控切换**：`PackSwitchService` / `PackSwitchApprovalService` / `PackSwitchExecutionService` / `PackSwitchCompensator` / `PackSwitchImpactService` / `PackSwitchMappingService`；命令 `pack:switch` 与管理 API `/api/v1/admin/pack-switch*`；覆盖申请、影响报告、审批、冻结、快照/归档只读、安装、映射、校验激活与失败补偿。
- **归档**：`ArchiveQueryService` 只读查询/导出归档 schema；`ArchiveCleanupService` 按留存策略生成候选并需审批（B16 `retention_cleanup`）+ 双人复核后清理（`pack:archive-status`、`pack:cleanup-archives`），保留删除证明与 B12 审计。

### 业务 HTTP API（V1 目录）

- `app/Http/Controllers/Api/V1/{Meta,Entity,Form,Attachment,Approval}`：元数据/表单/字典/工作日历/查找（`/api/v1/meta/*`、`/api/v1/lookup`）、实体 CRUD/动作/导出（`/api/v1/entities/*`）、表单提交（`/api/v1/forms/{code}/submit`）、附件预签名/完成/存储/下载/预览/删除（`/api/v1/attachments/*`）、审批待办/已办/详情/同意/驳回/转交/撤回（`/api/v1/approvals/*`）；`RecordApiQuery`、`RelationSummaryResolver`、`RecordApprovalSubjectStore` 复用数据范围、字段裁剪、幂等与审计。

### Filament 管理端与 Vue 3 H5/PWA

- **管理端 `/admin`**：Filament 5 独立 `admin` guard/provider（`SysUser implements FilamentUser`），页面包括动态实体列表/详情/表单、行业包目录、租户列表与选行业向导、系统配置（含 LLM Provider/Key）、字典/往来/工作日历/通知模板与 Agent 运行记录；由 `feature:admin_panel` 保护。
- **H5/PWA `/h5`**：Vue 3 + TypeScript + Vite（`resources/js/h5`、`public/h5` 构建产物、manifest/service worker 与图标），支持登录改密、待办与审批、动态表单/草稿/弱网重试、扫码/拍照上传、消息中心与个人偏好（中文产品名「行业智脑」）；由 `feature:h5` 保护。客户端 API 基础地址通过 `H5_API_BASE_URL`（`config/app.php` 的 `h5_api_base_url`）配置并注入 `window.__H5_CONFIG__.apiBaseUrl`，默认 `/api/v1`，可设为跨域名绝对 URL（如 `https://api.example.com/api/v1`）。

### 14 个行业包完整声明式配置

- `packs/{text,cons,chgr,light,furn,dsgn,hw,comp,craft,toy,pkg,med,garm,mold}/` 全部包含 manifest、entities、states、roles、forms、automations、agents/prompts/schemas、dashboards、dictionaries、coding_rules 与 poka_yoke（CONS/LIGHT 含 poka_yoke）及专属契约/完整测试；`pack:list` 顺序固定 `TEXT → CONS → CHGR → LIGHT → FURN → DSGN → HW → COMP → CRAFT → TOY → PKG → MED → GARM → 其他 → MOLD`（MOLD 最后）。

### 业务关停开关（Feature / Kill Switch）

- `config/features.php` 定义 18 项：`llm`、`automation`、`notifications`、`agents`、`qa`、`tools`、`dashboards`、`import`、`data_requests`、`retention`、`archive_export`、`archive`、`pack_upgrade`、`pack_switch`、`tenant_init`、`admin_panel`、`h5`、`backup`。
- 生效值 = 环境急停 `FEATURE_<KEY>_ENABLED`（默认 `true`，设为 `0/false/off/no/disabled` 时全站强制关闭、租户不可覆盖）AND 租户 B14 `feature.<key>.enabled`（默认 `true`）。
- API/Web 返回 503 `FEATURE_DISABLED`（`errors.feature` 指明 key）；`feature:<key>` 中间件挂载到对应路由，服务层（`LlmManager`、`AutomationEngine`、`NotificationService`/`NotificationSender`、`AgentRunner`、`QaService`、`ToolGateway`、`DashboardQueryService`、`ImportService`、`DataRequestService`、`RetentionService`、`ArchiveExportService`、`ArchiveQueryService`、`PackUpgradeService`、`PackSwitchService` 等）同拦截；`scripts/ops/backup.sh` 遵循 `BACKUP_ENABLED`。
- 管理 API `GET /api/v1/admin/features`、`PUT /api/v1/admin/features/{key}`（`admin:config:read/write`，写 B12 审计）；CLI `feature:list` / `feature:set <key> <on|off> --tenant=...`；`FeatureFlagValidator` 接入 `ConfigValidator`；运维手册 `docs/ops/feature-switches.md`。

## v1.4.0 能力（后端 API 与领域能力）

v1.4.0 补齐了 P2/P3/P4 的后端闭环，全部能力沿用 `auth:sanctum` + `tenant` + RBAC/DataScope/FieldMasker 与 B12 审计。

### 自动化引擎（`App\Domain\Automation`）

- `AutomationEngine` 消费领域事件，`AutomationScanner` 按 `AutomationDefinitionLoader` 载入行业包 A 系列规则并通过 `ScanRegistry` 提供扫描入口；`php artisan automation:scan` 每 10 分钟调度。
- `AutomationActionExecutor` 仅允许白名单动作：`create_record`、`update_record`、`transition`、`create_task`、`update_ai_field`、`notify`、`create_approval`、`invoke_agent`；`call_webhook` 默认拒绝（`config/pack.php` 的 `allow_webhook_automation=false`）。`notify` 经 `NotificationServiceSender` 接入通知引擎。
- 写动作统一走 `RecordService` 与 B18 幂等（`core.erik_job_run_state`），带递归防护与连续失败告警；每次执行写入 B12 审计。

### 通知引擎与消息中心（`App\Domain\Notification`）

- 服务层：`NotificationService`、`TemplateService`（渲染/校验与通道长度限制）、`PreferenceService`、`RecipientResolver`、`NotificationRuleCatalog`、`EscalationScanner`、`ChannelHealthMonitor` / `NotificationAlertService`；通道适配器 `inapp` / `wecom` / `wechat` / `smtp` / `sms`。
- 投递链路：`SendNotificationJob` 租约抢占、重试（退避 `1/5/15/60/240` 分钟、最多 5 次）、降级通道与失败阈值告警；命令 `notifications:dispatch`（每分钟）、`notifications:recover-leases`、`notifications:digest`（每日 08:30）、`notifications:scan-escalations` 由调度器执行。
- API：`GET /api/v1/notifications`、`POST /api/v1/notifications/{id}/read`、`POST /api/v1/notifications/read-all`；`GET/PUT /api/v1/me/notification-preferences`；管理端 `GET/POST/PUT/DELETE /api/v1/admin/notification-templates` 与 `POST /api/v1/admin/notification-templates/{id}/test`。

### 管理端配置与主数据 API（B14/B19/B17/B15）

| 方法与路径 | 说明 |
|------------|------|
| `GET/PUT /api/v1/admin/configs`、`GET /api/v1/admin/configs/{key}` | B14 通用配置读写；`llm.*` 强制经 `/api/v1/admin/llm/*` 管理，敏感值掩码返回（`admin:config:read` / `admin:config:write`） |
| `GET/POST/PUT/DELETE /api/v1/admin/dictionaries/{dict_code}/items` | B19 字典项 CRUD，引用与来源保护 |
| `GET/POST/PUT/DELETE /api/v1/admin/partners` | B17 往来主数据；编码不可变，被引用时保护、可停用，联系方式掩码与审计掩码（`admin:partner:*`） |
| `GET/PUT/DELETE /api/v1/admin/work-calendar` | B15 工作日历查询、单条或批量原子 upsert、删除（`admin:calendar:*`） |

### 导入、数据请求、留存与归档导出

- **CSV 导入（`App\Domain\Import`）**：`GET /api/v1/import/template` 下载 UTF-8/BOM CSV 模板；`POST /api/v1/import/preview` 做 dry-run 并返回 HMAC 批次令牌（15 分钟有效）；`POST /api/v1/import/commit` 校验令牌后在单事务内提交（幂等、失败整体回滚）；限制 5MB / 5000 行，XLSX 不支持；权限 `admin:import:*`。
- **数据请求 B16（`App\Domain\DataRequest`）**：`GET/POST /api/v1/data-requests`、`GET /api/v1/data-requests/{id}`、`POST /api/v1/data-requests/{id}/process`；状态 `pending → processing → completed / rejected`，记录步骤时间线，完成需校验删除证明附件，可选择是否要求审批证据；权限 `admin:data:*`。
- **留存扫描**：`RetentionService` + `php artisan retention:scan` 按 B14 `retention.*` 规则生成 `retention_cleanup` 待办（不物理删除）；`GET /api/v1/admin/retention/summary` 查看汇总。
- **归档导出（`App\Domain\Archive`）**：`ArchiveExportService` 生成 zip/JSON 归档包（NDJSON 数据、字段脱敏、校验和、审计），`POST /api/v1/admin/archives/export` 触发导出。

### 工具网关、安全查询 DSL 与看板 API

- `App\Domain\Agent\ToolGateway` / `ToolRegistry` / `ToolReadHandler` / `ToolWriteHandler` 提供 9 个受控工具：`read_entity`、`query_aggregate`、`search_records`、`get_record_detail`、`update_ai_summary`、`update_ai_impact_summary`、`create_outbox_notification`、`list_dictionaries`、`get_work_calendar`；统一白名单、字段脱敏、DataScope、B12 审计与结构化错误；AI 字段写回经 `RecordService` 带 `WriteContext::aiAgent` 标记；外发通知经 `NotificationServiceGateway`。
- `App\Domain\Query` 安全查询 DSL：实体/字段/操作符/聚合白名单，limit ≤1000，参数化查询，DataScope 与 FieldMasker 统一生效；`App\Domain\Dashboard\DashboardQueryService` 读取 `core.erik_pack_installed_definition` 中 `def_type=dashboard` 定义并合并 B20 覆盖层，结果经 SafeCache 缓存 60 秒，支持 Widget 与下钻并写审计。
- API：`GET /api/v1/dashboards`、`GET /api/v1/dashboards/{code}/data`。

### 后台选行业初始化 API 与行业包运维

- API：`POST /api/v1/admin/tenants`（创建租户）；`GET /api/v1/admin/packs`、`GET /api/v1/admin/packs/{packId}`；`POST /api/v1/admin/tenants/{id}/pack-preview|pack-install|activate`；`PUT /api/v1/admin/tenants/{id}/pack-params`；`GET /api/v1/admin/pack-operations/{opId}`（含 `/health`）；`GET /api/v1/admin/tenants/{id}/bootstrap-report`。对应 INIT1-6/8/9（创建租户、选包、预览、参数、安装、自检、激活）。权限：`admin:tenant:create`、`admin:pack:read`、`admin:pack:install`。
- 服务：`TenantProvisioningService`、`PackCatalogService`、`PackInstallJob` / `TenantPackInstallService`、`PackOperationService`、`PackHealthChecker` / `PackHealthInspector`、`TenantActivationService`、`TenantPackParamsService`；CLI `pack:list`（目录固定排序 `TEXT → CONS → CHGR → LIGHT → FURN → DSGN → 其他 → MOLD`，MOLD 最后）、`pack:health --tenant=`。
- 边界：INIT7 初始导入走已提供的 CSV 导入 API；`pack:upgrade` / `pack:switch` / `pack:rollback`、覆盖层写入与 Filament 选行业向导已在 v1.5.0 交付。

### 运维治理（备份/PITR、分区、表前缀）

- **备份与 PITR**：`docker/backup` 服务 + `scripts/ops/{backup,backup-verify,restore,restore-drill}.sh`；持续 WAL 归档并按 `WAL_RETENTION_DAYS` 清理、加密基线备份（`BACKUP_PASSPHRASE`）、按保留策略与最小份数清理（含异地副本）、完整解密校验先于发布/清理、默认启动即备份（`BACKUP_ON_START=1`）与失败状态健康检查、备份循环内按 `DRILL_INTERVAL_SECONDS` 自动执行恢复演练；`BACKUP_EXTRA_DIRS` 默认将附件卷归档为 `attachments.tar.gz`；`restore.sh` 负责逻辑备份恢复，基础备份 + WAL 回放按 `docs/ops/backup-restore.md` 手册执行。详见 `docs/ops/backup-restore.md`。
- **日志分区与存储巡检**：迁移 `2026_12_27_000000_partition_operation_log.php` 将 `core.erik_operation_log` 改为按月 RANGE 分区（`core.erik_operation_log_YYYY_MM` + default，保留主键/索引与 append-only 触发器）；`PartitionManager` 提供 `maintenance:partitions`（默认报告、`--ensure` 幂等建未来分区、`--archive-before ... --confirm` 安全摘除归档不 DROP）与 `maintenance:storage-report`（Top 表/索引体积与阈值告警），每日调度。详见 `docs/ops/partitioning.md`。
- **`erik_` 表前缀与旧库升级**：默认 `DB_PREFIX=erik_`，物理表为 `core.erik_*`、`tenant_<id>.erik_*` 与 Laravel 系统表 `erik_*`；manifest `table_name` 保持逻辑名；旧库执行 `php artisan migrate --force`，预检先重命名 `core.erik_migrations`，再由兼容迁移 `2026_12_26_235000_rename_legacy_tables_to_erik_prefix.php` 批量重命名旧表。

## 大模型支持与管理配置（LLM Gateway）

v1.3.0 新增多厂商 LLM 网关与管理端配置：`ProviderCatalog` 内置 21 个 Provider，统一封装 OpenAI 兼容 / Anthropic / Gemini 三种协议；管理端通过 API 或 CLI 配置 `base_url`、`api_key`、`model` 并测试连通性，业务端统一经 `POST /api/v1/llm/chat` 调用。

### Provider 目录与协议

Provider 目录由 `App\Domain\Llm\ProviderCatalog` 驱动（21 个：国际 6、国内 13、本地与自定义 2），实时列表见 `php artisan llm:providers` 或 `GET /api/v1/admin/llm/providers`。

| 分类 | Provider ID | 协议 | 默认地址 / 代表模型 |
|------|-------------|------|---------------------|
| 国际（6） | `openai`、`anthropic`、`gemini`、`openrouter`、`xai`、`mistral` | `openai`、`anthropic`、`gemini` | OpenAI `https://api.openai.com/v1`（`gpt-4o`）；Anthropic `https://api.anthropic.com`（`claude-sonnet-5`）；Gemini `https://generativelanguage.googleapis.com`（`gemini-2.5-flash`）；OpenRouter `https://openrouter.ai/api/v1`（`openai/gpt-4o`）；xAI `https://api.x.ai/v1`（`grok-4`）；Mistral `https://api.mistral.ai/v1`（`mistral-large-latest`） |
| 国内（13） | `deepseek`、`qwen`、`zhipu`、`moonshot`、`doubao`、`hunyuan`、`baidu_qianfan`、`minimax`、`siliconflow`、`spark`、`baichuan`、`stepfun`、`lingyiwanwu` | 全部 `openai` | DeepSeek `https://api.deepseek.com/v1`（`deepseek-chat`）；通义千问 `https://dashscope.aliyuncs.com/compatible-mode/v1`（`qwen-plus`）；智谱 `https://open.bigmodel.cn/api/paas/v4`（`glm-4-plus`）；另含 Kimi、豆包、混元、文心千帆、MiniMax、硅基流动、讯飞星火、百川、阶跃星辰、零一万物 |
| 本地 / 自定义（2） | `ollama`、`custom` | `ollama` 用 `openai`（无需 Key）；`custom` 可选 `openai` / `anthropic` / `gemini` | Ollama `http://localhost:11434/v1`（`llama3.1`）；`custom` 需填写 `base_url` 与 `model`（也可使用合法自定义 ID，匹配 `^[a-z][a-z0-9_]{0,31}$`） |

- **OpenAI 兼容**：`POST {base_url}/chat/completions`，`Authorization: Bearer <key>`，`messages` 原样传递，支持 `temperature` / `max_tokens`。
- **Anthropic**：`POST {base_url}/v1/messages`，请求头 `x-api-key` 与 `anthropic-version: 2023-06-01`；`system` 提升为顶层字段，`max_tokens` 必填，用量映射为 `input_tokens` / `output_tokens`。
- **Gemini**：`POST {base_url}/v1beta/models/{model}:generateContent`，请求头 `x-goog-api-key`（不放查询串）；`system` 映射 `systemInstruction`，`assistant` 映射为 `model` 角色，用量取 `usageMetadata`。
- 统一返回 `{provider, protocol, model, content, usage}`；连接失败 / 非 2xx / 响应结构非法归一化为 502 `LLM_PROVIDER_UNREACHABLE` / `LLM_PROVIDER_ERROR` / `LLM_INVALID_RESPONSE`，错误信息中的 Key 脱敏为 `[REDACTED]`。

### 管理端配置 API

先经 `POST /api/v1/auth/login`（`tenant_code`、`username`、`password`）获取 `data.token`；管理接口与对话接口均挂 `auth:sanctum` + `tenant` + RBAC。

| 方法与路径 | 权限 | 说明 |
|------------|------|------|
| `GET /api/v1/admin/llm/providers` | `admin:config:read` | Provider 目录与 `protocols` |
| `GET /api/v1/admin/llm/config` | `admin:config:read` | 默认 Provider、已配置 Provider（`api_key_masked` / `has_api_key`）与 `defaults` |
| `PUT /api/v1/admin/llm/config` | `admin:config:llm` | 局部合并保存：未提交的 Provider 保留，省略或空 `api_key` 保留旧 Key |
| `POST /api/v1/admin/llm/test` | `admin:config:llm` | 最小对话探测，返回 `ok`、`provider`、`model`、`content`、`usage`、`latency_ms` |
| `POST /api/v1/llm/chat` | `ai.ask` | 业务对话：`messages`（`system`/`user`/`assistant`），可选 `provider`、`model`、`temperature`（0-2）、`max_tokens`（1-32768） |

```bash
TOKEN=$(curl -sS -X POST http://127.0.0.1:8000/api/v1/auth/login -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"tenant_code":"acme","username":"admin","password":"<password>"}' | jq -r '.data.token')
# 目录与当前配置
curl -sS http://127.0.0.1:8000/api/v1/admin/llm/providers -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
curl -sS http://127.0.0.1:8000/api/v1/admin/llm/config -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
# 保存配置（deepseek/qwen/openai/anthropic/gemini 示例；base_url 可按需覆盖）
curl -sS -X PUT http://127.0.0.1:8000/api/v1/admin/llm/config -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"default_provider":"deepseek","providers":{"deepseek":{"api_key":"sk-...","model":"deepseek-chat","base_url":"https://api.deepseek.com/v1"},"qwen":{"api_key":"sk-...","model":"qwen-plus","base_url":"https://dashscope.aliyuncs.com/compatible-mode/v1"},"openai":{"api_key":"sk-...","model":"gpt-4o","base_url":"https://api.openai.com/v1"},"anthropic":{"api_key":"sk-ant-...","model":"claude-sonnet-5","base_url":"https://api.anthropic.com"},"gemini":{"api_key":"AIza...","model":"gemini-2.5-flash"}}}'
# 测试连接与对话
curl -sS -X POST http://127.0.0.1:8000/api/v1/admin/llm/test -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' -d '{"provider":"deepseek"}'
curl -sS -X POST http://127.0.0.1:8000/api/v1/llm/chat -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"messages":[{"role":"user","content":"用一句话介绍你自己"}],"provider":"deepseek"}'
```

- **权限**：`system_admin` 拥有 `admin:config:*`（`admin:config:read` / `admin:config:llm`），`executive` 拥有 `ai.ask`；其他角色返回 403 `FORBIDDEN` 并由 `DenialAuditMiddleware` 写入 B12 拒绝审计。
- **存储与加密**：配置写入 B14 `sys_config` 的 `llm.default_provider` / `llm.providers`（tenant 作用域）；`api_key` 经 `LlmSecretCipher`（erikwang2013/encryption AES-256-GCM，密钥由 `APP_KEY` 按固定上下文派生）加密后以 `enc:v1:` + base64 落库。管理 API 仅返回 `api_key_masked`（`****` + 末 4 位）与 `has_api_key`，不返回明文或密文；仅接受 `protocol` / `base_url` / `model` / `enabled` / `api_key`，未知字段 422；启用需 Key 的 Provider 但未配置 Key 返回 422 `LLM_API_KEY_REQUIRED`；`default_provider` 必须已配置且启用，否则 422 `LLM_CONFIG_INVALID`。
- **审计与校验**：保存经 `ConfigService` 写 B12 `config.set`（前后值 JSON 不含明文 Key 与 `enc:v1:` 密文）；`llm.chat` / `llm.test` 记录 Provider、协议、模型、耗时与用量（用量以 `prompt` / `completion` / `total` 中性键记录，避免脱敏规则误伤 `token`）；`ConfigValidator` 将 `llm.*` 路由至 `LlmConfigValidator`（Provider ID、URL 仅 http(s) 且 ≤255 并对回环/私网/链路本地/云元数据地址做安全校验、model ≤128、api_key ≤4096）；LLM HTTP 客户端禁用自动重定向。
- **CLI**：`php artisan llm:providers [--json]`；`php artisan llm:configure --tenant=<id|code> --provider=<id> [--base-url=] [--api-key=] [--model=] [--protocol=] [--default] [--disable] [--json]`；`php artisan llm:test --tenant=<id|code> [--provider=<id>]`。

### 环境变量回退

`config/llm.php`：`LLM_TIMEOUT_SECONDS`（默认 `30`，限制 1-120）、`LLM_MAX_TOKENS`（默认 `1024`，限制 1-32768）、`LLM_ALLOW_PRIVATE_NETWORKS`（默认 `false`，显式允许私网/回环端点），以及 `LLM_PROVIDER`、`LLM_PROTOCOL`（默认 `openai`）、`LLM_BASE_URL`、`LLM_API_KEY`、`LLM_MODEL`。解析优先级：请求/CLI 显式 `provider` > 租户 B14 `llm.default_provider` > 环境变量回退（仅在租户未设置默认 Provider 且显式 Provider 与回退 ID 一致时生效，需 `LLM_PROVIDER` + `LLM_BASE_URL` + `LLM_MODEL`）。指定 Provider 未配置 / 已禁用 / 缺 Key 返回 422 `LLM_PROVIDER_NOT_CONFIGURED` / `LLM_PROVIDER_DISABLED` / `LLM_API_KEY_MISSING`；无可用配置返回 422 `LLM_NOT_CONFIGURED`。

### LLM 错误码

| HTTP | code | 触发场景 |
|------|------|----------|
| 422 | `LLM_NOT_CONFIGURED` | 无默认 Provider、无显式 Provider 且环境变量回退不完整 |
| 422 | `LLM_PROVIDER_NOT_CONFIGURED` | 指定的 Provider 未配置 |
| 422 | `LLM_PROVIDER_DISABLED` | 指定的 Provider 已禁用 |
| 422 | `LLM_API_KEY_MISSING` | 需要 Key 的 Provider 缺少可用 Key |
| 422 | `LLM_API_KEY_REQUIRED` | 保存配置时启用需要 Key 的 Provider 但未提供 Key |
| 422 | `LLM_INVALID_REQUEST` | `messages` 为空 / 角色非法 / 参数越界 |
| 422 / 500 | `LLM_CONFIG_INVALID` | 保存校验失败（422）；已存配置协议不支持、缺 base_url/model 或解密失败（500） |
| 502 | `LLM_PROVIDER_UNREACHABLE` / `LLM_PROVIDER_ERROR` / `LLM_INVALID_RESPONSE` | 上游连接失败 / 非 2xx / 响应结构或 JSON 非法 |

## 生命周期

<img src="docs/diagrams/zh/lifecycle.svg" alt="AI Industry 生命周期图：行业包/租户绑定生命周期（含 INIT1-6/8/9 初始化与健康检查）、业务记录生命周期、LLM 配置生命周期、运维治理生命周期（备份/PITR、恢复演练、分区、erik_ 前缀旧库升级）与 P0-P6 交付阶段带" width="980">

### 行业包 / 租户绑定生命周期

`provisioning`（创建租户、待选行业包；`POST /api/v1/admin/tenants` 已实现）→ `preview`（安装预览：DDL / 资源 / 冲突；`PackInstaller::preview` 与 `pack-preview` API 已实现）→ `installing`（单一事务/JOB 安装、advisory lock、B18 幂等、补偿回滚；`pack-install` 与操作进度查询已实现）→ `active`（参数配置、自检报告、激活绑定；`pack-params` / `activate` / `bootstrap-report` / `pack:health` 已实现）→ `frozen`（只读、写操作返回 423，作为升级/受控切换前置状态；冻结闸门已实现，切换流程 P4 后续）→ `archived`（`archive_<tenant>_<ts>` 只读、`archive_reader` 只读查询；归档导出 API 已实现）→ `retention cleanup`（留存扫描生成待办、数据请求步骤与删除证明；`retention:scan` 与 B16 API 已实现，物理销毁仍需人工执行）。

### 业务记录生命周期

`create`（校验 + RBAC/FieldMasker，`version = 1`，B12 审计、领域事件，B18 `Idempotency-Key`）→ `update / transition`（update 校验乐观锁 `version`；transition 由状态机 Guard DSL 求值，可带审批闸门与领域事件；冲突或非法转移回滚事务；Agent 写回携带 `WriteContext::aiAgent` 来源标记）→ `softDelete`（`record_status` 标记逻辑删除，B12 审计与 B18 幂等键，记录仍可审计查询）→ 归档 / 只读（冻结或归档后只读，`archive_reader` 只读查询，归档导出生成 zip/JSON 包；留存扫描生成清理待办）。以上写路径均由 `RecordService` 落地，SchemaManager 已支持归档只读。

**贯穿约束**：B12 审计仅追加（写操作 + 拒绝）；B18 幂等键重放首次结果；领域事件随事务提交；乐观锁防并发覆盖。

### LLM 配置生命周期

`configure`（管理端 PUT 或 CLI 写入 `base_url` / `api_key` / `model` / `protocol`）→ `encrypt & store`（`api_key` 经 AES-256-GCM 加密为 `enc:v1:` 密文写入 B14 `llm.providers`，B12 记录不含密钥的配置审计）→ `test`（`POST /api/v1/admin/llm/test` 或 `llm:test` 发送最小探测）→ `chat`（`POST /api/v1/llm/chat` 按显式 Provider > 租户默认 > 环境回退解析配置并调用外部 LLM API）→ `audit`（`llm.chat` / `llm.test` 记录 Provider、协议、模型、耗时与用量，不落密钥与对话正文）。

### 交付阶段 P0 → P6

| 阶段 | 状态 |
|------|------|
| P0 口径 / 安全基线 | 已收口 |
| P1 基础平台 | 已收口 |
| P2 核心引擎 | 已落地（自动化/通知/导入/数据请求/留存/归档导出、14 个行业包与 Filament/H5 界面均已交付） |
| P3 Agent / 看板 / 问答 | 已落地（LLM 网关、9 工具工具网关、安全查询 DSL/看板 API、Agent 运行时、AI 问答、提示词/schema 版本与评测） |
| P4 选行业初始化 / 切换 / 覆盖层 | 已落地（INIT1-6/8/9 API 与向导、INIT7 走导入 API、升级/回滚、覆盖层、漂移/对账、SW1-SW10 受控切换与归档清理） |
| P5 行业包 | 已落地 14 个行业包完整声明式配置（TEXT/CONS/CHGR/LIGHT/FURN/DSGN/MOLD + HW/COMP/CRAFT/TOY/PKG/MED/GARM；业务端到端动作继续补全） |
| P6 联调 / 试运行 / 验收 | 规划 |

## 首批行业包

> 行业包目录/API 排序固定为 `TEXT → CONS → CHGR → LIGHT → FURN → DSGN → HW → COMP → CRAFT → TOY → PKG → MED → GARM → 其他 → MOLD`，**MOLD 始终排在最后**；下表展示顺序将 MOLD 置于最后（文档编号保持原编号）。

| 编号 | 行业包 | 包标识 | 主对象（主线键） | 文档 |
|------|--------|--------|------------------|------|
| 02 | 纺织 | TEXT | 布号/订单号（fabric_no/order_no） | [`docs/industry-packs/02-纺织行业包.md`](docs/industry-packs/02-纺织行业包.md) |
| 03 | 3C | CONS | 工单号（work_order_no） | [`docs/industry-packs/03-3C行业包.md`](docs/industry-packs/03-3C行业包.md) |
| 04 | 充电器 | CHGR | 批次号（batch_no）/订单号 | [`docs/industry-packs/04-充电器行业包.md`](docs/industry-packs/04-充电器行业包.md) |
| 05 | 照明灯具 | LIGHT | 订单号（order_no）/产品型号 | [`docs/industry-packs/05-照明灯具行业包.md`](docs/industry-packs/05-照明灯具行业包.md) |
| 06 | 家具 | FURN | 订单号（order_no） | [`docs/industry-packs/06-家具行业包.md`](docs/industry-packs/06-家具行业包.md) |
| 07 | 设计 | DSGN | 项目号（project_no） | [`docs/industry-packs/07-设计行业包.md`](docs/industry-packs/07-设计行业包.md) |
| 08 | 五金加工制造 | HW | 加工单号（job_no） | [`docs/industry-packs/08-五金加工制造行业包.md`](docs/industry-packs/08-五金加工制造行业包.md) |
| 09 | 元器件 | COMP | 订单号（order_no） | [`docs/industry-packs/09-元器件行业包.md`](docs/industry-packs/09-元器件行业包.md) |
| 10 | 手工品 | CRAFT | 订单号（order_no） | [`docs/industry-packs/10-手工品行业包.md`](docs/industry-packs/10-手工品行业包.md) |
| 11 | 玩具制造 | TOY | 订单号（order_no） | [`docs/industry-packs/11-玩具制造行业包.md`](docs/industry-packs/11-玩具制造行业包.md) |
| 12 | 包装 | PKG | 订单号（order_no） | [`docs/industry-packs/12-包装行业包.md`](docs/industry-packs/12-包装行业包.md) |
| 13 | 医疗器械 | MED | 订单号（order_no） | [`docs/industry-packs/13-医疗器械行业包.md`](docs/industry-packs/13-医疗器械行业包.md) |
| 14 | 服装 | GARM | 订单号（order_no） | [`docs/industry-packs/14-服装行业包.md`](docs/industry-packs/14-服装行业包.md) |
| 01 | 模具 | MOLD | 模号（mold_no） | [`docs/industry-packs/01-模具行业包.md`](docs/industry-packs/01-模具行业包.md) |

每个行业包均按同一详略模板给出：行业定位、端到端流程与状态机、数据表字典（D 系列，通用支撑映射 B 表）、角色与入口（R 系列）、表单与卡片（F 系列）、自动化触发（A 系列）、AI Agents（G 系列）、看板与 AI 问答（DB 系列）、编码规则/字典/样例数据、防呆规则（PY 系列）、初始化套用与验收清单、行业默认参数与决策、专属二期扩展、仓库落地差异。

## 核心功能

| 模块 | 主要能力 |
|------|----------|
| 行业包引擎 | 行业包注册/版本/签名、兼容性校验、安装预览（DDL/资源清单）、事务安装与补偿回滚、租户覆盖层、升级、受控切换、归档只读、健康检查 |
| 后台选行业初始化 | Filament 向导：创建租户→选行业包→预览→参数→审批确认→租户 schema 建表与资源配置→初始导入→自检→激活 |
| 受控切换与升级 | 申请→影响报告→审批→冻结→快照/导出→归档旧 schema 只读→安装目标包→数据映射→校验→激活→审计→留存期满清理 |
| 通用底座 | 租户/用户/组织、RBAC + 行级范围 + 动态授权、B1-B20 通用表、审计日志（仅追加）、通知中心、审批中心、工作日历、字典/编码、数据请求与销毁 |
| 自动化与工作流 | 状态机、事件钩子 + Laravel Schedule 定时扫描、提醒/升级/汇总/静默、写请求幂等键与首次结果重放、单事务边界与中断回滚、队列/发件箱租约恢复、乐观锁 |
| AI Agent 与问答 | 进程内受控 service 工具层、JSON Schema 校验、写回白名单、人工确认闸门、运行记录与人工反馈、管理层 AI 问答（附记录依据）；多厂商 LLM 网关（21 个 Provider、OpenAI 兼容 / Anthropic / Gemini 协议）、管理端配置（URL/Key/模型/测试/对话）与 CLI |
| 看板 | 安全查询 DSL + `DashboardQueryService`（`/api/v1/dashboards`、60s SafeCache、B20 覆盖合并、Widget/下钻）；Filament Widgets + ECharts 前端规划中 |
| 数据治理与安全 | 附件与设计文件保护（鉴权下载/水印/审计）、数据分级与脱敏、留存扫描与数据请求 B16、归档导出、备份/PITR/恢复演练、日志分区与存储巡检、主机与数据库加固、LLM 数据最小化、提示词注入防护 |
| 接口安全与缓存防护 | 命名限流（`api` / `login` / `login-ip`，429 + `Retry-After`）、HMAC-SHA256 签名与 nonce 防重放、请求/响应报文加解密、租户冻结/终止闸门；SafeCache 防击穿（互斥锁 + 双重检查 + 过期回退）、防穿透（负缓存）、防雪崩（TTL 抖动 + 过期副本） |
| 移动端 H5/PWA | 元数据驱动动态表单/任务卡、我的待办、站内消息中心、扫码、拍照上传、补录、个人中心与账号安全 |

### 开发加固与安全

- **限流**：`RateLimitServiceProvider` 注册 `api`（按主体 + 路由：已认证按 `user:<id>`，匿名按 `ip:<ip>`，默认 120 次/分）、`login`（按 IP + 用户名 + `tenant_code`，默认 10 次/分）、`login_ip`（按来源 IP，默认 30 次/分）；越限统一返回 429 `RATE_LIMITED` 并透传 `Retry-After`。
- **接口签名与防重放**：`ApiSignatureMiddleware` / `config/api_security.php`，默认关闭；开启后 HMAC-SHA256 覆盖方法、URI、时间戳、nonce 与请求体哈希；secret 少于 16 字符时 fail-closed（500 `SIGNATURE_MISCONFIGURED`）；nonce 在 HMAC 校验通过后写入缓存，重放返回 409 `REPLAY_DETECTED`。
- **报文加解密**：`ApiPayloadCipher` + `ApiPayloadEncryptionMiddleware`，默认关闭；请求体密文 base64 解密后替换 request 输入，响应密文 base64 输出并带 `X-Payload-Encrypted: 1`；异常响应（含签名错误）同样走 `maybeEncryptResponse`，配置错误 fail-closed。
- **租户闸门与拒绝审计**：终止/缺失租户 403，冻结租户写操作 423（`/api/v1/auth/*` 豁免）；401/403/423 拒绝由 `DenialAuditMiddleware` 写入 B12。
- **缓存防护 SafeCache**：`SafeCache::remember($key, $loader, $options)` 封装 Cache Aside；每键互斥锁（`lock_prefix + key`）+ 双重检查；锁等待超时先复查主缓存，再回退过期副本，否则 `fail_open=true` 直算或抛出 `CacheLockTimeoutException`；空值负缓存（默认 30 秒）；TTL 抖动（默认 60 秒）与过期副本（默认 300 秒）；锁 10 秒、等待 3 秒；支持 `ttl/jitter/negative_ttl/stale_ttl/lock_seconds/lock_wait_seconds/store/fail_open` 选项，配置见 `config/cache_safe.php`。
- **敏感数据与接口文档**：encryptable 加密 `SysUser.mobile/email`、`SysTenant.contact_phone/contact_email` 与 B17 `PartnerMaster.contact_phone/contact_email`（列加宽迁移 + `ENCRYPTION_KEY`）；security-php 安全响应头；apidoc-php 挂在 `/apidoc`，生产必须开启鉴权或网关拦截。
- **LLM 密钥保护**：`llm.providers` 中的 `api_key` 以 AES-256-GCM（`enc:v1:`，密钥由 `APP_KEY` 派生）加密落库；API 仅回显 `api_key_masked`（`****` + 末 4 位）；错误信息中的 Key 脱敏为 `[REDACTED]`；B12 配置审计与 `llm.chat` / `llm.test` 运行日志均不含明文 Key、密文或对话正文；权限收口为 `admin:config:*`（配置/测试）与 `ai.ask`（对话）。
- **供应链**：`composer audit --no-dev` 纳入 CI 与本地检查。

### 当前实现进度（v1.5.0）

**v1.5.0 新增落地**
- Agent 运行时与 AI 问答：`AgentRunner`/`AgentRegistry`/`AgentDefinition`/`PromptRegistry`/`AgentModelClient`/`AgentPromptBuilder`/`AgentRunStore`/`JsonSchemaValidator`/`AgentSleeper`、B13 `agent_run`、`RunAgentJob` 与 `agents:run`；`QaService` 与 `POST /api/v1/qa/ask|feedback`；`AgentAdminService`/`AgentEvalService` 与 `/api/v1/agents*`、`/api/v1/agent-runs*`、`agent:eval`/`prompt:eval`。
- 升级/覆盖/漂移：`PackSnapshotService`、`PackUpgradePreviewer`、`PackUpgradeService`、`PackUpgradeFailureHandler`、`PackManifestDiff`、`MigrationBlockParser`、`PackDriftService`、`PackRepairService`、`PackReconcileService`、`TenantOverride*` 与管理 API/命令（`pack:preview|upgrade|rollback|drift|reconcile|repair`）。
- 受控切换与归档：`PackSwitch*`（SW1-SW10、审批/执行/补偿/影响/映射）、`ArchiveQueryService`/`ArchiveCleanupService`/`ArchiveExportService`；命令 `pack:switch`、`pack:archive-status`、`pack:cleanup-archives`；管理 API `/api/v1/admin/pack-switch*`、归档查询/清理。
- 业务 HTTP API：`Meta`/`Entity`/`Form`/`Attachment`/`Approval` V1 控制器与 `RecordApiQuery`、`RelationSummaryResolver`、`RecordApprovalSubjectStore`。
- 管理端与 H5：Filament 5 管理端 `/admin`（动态实体/表单/行业包/租户向导/系统配置/主数据/通知模板/Agent 运行）与 Vue 3 H5/PWA `/h5`（登录改密、待办审批、动态表单/草稿/弱网重试、扫码拍照上传、消息中心/偏好）。
- 行业包：14 个行业包（TEXT/CONS/CHGR/LIGHT/FURN/DSGN/HW/COMP/CRAFT/TOY/PKG/MED/GARM/MOLD）完整声明式配置与专属契约/完整测试，展示与目录 MOLD 最后。
- 业务关停开关：`config/features.php` 18 项、`FeatureFlagService`/`FeatureDisabledException`/`EnsureFeatureEnabled`、管理 API `GET/PUT /api/v1/admin/features[/{key}]`、CLI `feature:list|set`、`BACKUP_ENABLED` 与全部服务层守卫。

**v1.4.0 新增落地**
- 自动化：`AutomationEngine` / `AutomationScanner` / `AutomationActionExecutor`（8 个白名单动作，`call_webhook` 默认拒绝）、`AutomationDefinitionLoader` / `ScanRegistry`、B18 幂等与递归防护、连续失败告警、`automation:scan` 每 10 分钟调度，`notify` 接入通知引擎。
- 通知：`NotificationService` / 模板 / 偏好 / 收件人 / 规则目录 / 升级扫描 / 通道健康监控；5 通道适配；`SendNotificationJob` 租约/重试/降级；消息中心与偏好 API、管理端模板 CRUD + 测试；`notifications:dispatch|recover-leases|digest|scan-escalations` 调度。
- 管理端配置 API：B14 配置读写（敏感值掩码、`llm.*` 走 LLM 专用接口）、B19 字典项 CRUD、B17 往来主数据（编码不可变/引用保护/停用/掩码审计）、B15 工作日历（查询/批量原子 upsert/删除），权限 `admin:config:read|write` 等。
- 数据与导入：CSV 模板/预览（HMAC 批次令牌）/提交（单事务、幂等、失败回滚，5MB/5000 行，不支持 XLSX）；数据请求 B16 状态流转、步骤时间线与删除证明附件校验；`retention:scan` 生成清理待办与汇总 API；归档导出 zip/JSON/NDJSON、脱敏、校验和与审计。
- Agent 与看板：9 个工具的工具网关（白名单/脱敏/DataScope/B12/结构化错误，AI 字段经 `RecordService` 写回，通知经 `NotificationServiceGateway`）；安全查询 DSL（白名单/参数化/limit ≤1000）；看板查询服务（B20 合并 + 60s SafeCache + 下钻审计）与看板 API。
- 后台初始化与行业包运维：INIT1-6/8/9 API（租户创建、目录、预览、安装 Job、参数、激活、操作进度/健康、自检报告）、`pack:list`（MOLD 最后）/ `pack:health`、相关服务与权限。
- 运维治理：`docker/backup` + `scripts/ops/{backup,backup-verify,restore,restore-drill}.sh`（加密基线、WAL 归档/PITR、校验、演练）；`core.erik_operation_log` 月度分区与 `maintenance:partitions`、`maintenance:storage-report` 每日调度；`DB_PREFIX=erik_` 统一前缀与旧库升级迁移。

**此前已落地的后端服务**
- 认证与账号安全：登录/改密/登出/登出全部、Sanctum 8 小时令牌、密码策略（≥10 位且 3/4 类字符）与最近 3 次历史、连续失败 5 次锁定 30 分钟、B12 审计、统一错误 envelope。
- 权限：RBAC（角色原型默认权限 + 显式配置并集）、DataScope（all/self/owner_or_org/org_tree/dynamic）、FieldMasker 字段掩码、Laravel Gate 集成与越权审计。
- 行业包引擎：`pack:validate` / `pack:publish`、字段类型映射、确定性 DDL 生成、声明式迁移执行、`PackInstaller::preview/install/activate`（advisory lock、B18 幂等键、事务与补偿回滚、资产/定义/角色/字典/编码规则写入）。
- 通用底座：B14 `ConfigService`（tenant/pack 作用域、版本与生效时间、审计）与 B19 `DictionaryService`（引用与来源保护）。
- 流程引擎：动态表单 schema/校验/条件可见/动作注册、状态机与 Guard DSL（乐观锁、审批闸门、领域事件）、`RecordService` 统一写入口（单事务边界、B18 幂等重放、审计）、通用审批框架（路由、审批/驳回/转交/撤回、超时提醒）、工作日历与阈值服务、附件服务（白名单/大小/张数、预签名、短时下载、逻辑删除）。
- 大模型网关：`ProviderCatalog`（21 个 Provider：国际 6 / 国内 13 / 本地与自定义 2）、`OpenAiCompatibleClient` / `AnthropicClient` / `GeminiClient` 三协议适配、`LlmManager::chat()` / `test()` 统一调用与错误归一化；`LlmConfigService`（B14 `llm.default_provider` / `llm.providers`、AES-256-GCM `enc:v1:` Key 加密与掩码、`LlmConfigValidator`）；管理端 API（providers / config / test）与 `POST /api/v1/llm/chat`（`admin:config:*` / `ai.ask`，越权 403 审计）；CLI `llm:providers` / `llm:configure` / `llm:test`；环境变量回退（`config/llm.php`）。
- API 安全加固：命名限流（`api` / `login` / `login-ip`）、HMAC-SHA256 接口签名与 nonce 防重放（默认关闭）、报文加解密（默认关闭，支持 AES-256-GCM / AES-256-CBC-HMAC / SM4-CBC / ZUC-128 / sodium-xchacha20）、租户终止/冻结/缺失闸门（403/423）与拒绝审计、异常响应统一补 `request_id` 并按加密请求加密。
- 缓存防护：`SafeCache`（互斥锁 + 双重检查 + 过期回退、负缓存、TTL 抖动、过期副本、可配置选项）。
- 平台增强：security-php 安全中间件与安全响应头、encryptable 敏感字段加密（`SysUser.mobile/email`、`SysTenant.contact_phone/contact_email` 及列加宽迁移）、apidoc-php 接口文档（`/apidoc`）；API 版本化目录（`routes/api/v1.php`、`app/Http/Controllers/Api/V1`、`app/Domain/Auth/V1`）；发布混淆构建 `scripts/obfuscate-release.php`；根目录 `NOTICE` 与 `composer.json` homepage/authors 元数据。

**推进中 / 规划**：P6 联调试运行、安全验收、容量/恢复演练与二期扩展 X1-X25。

**质量门禁**：1102 项自动化测试（155215 断言，5 项跳过）全部通过（另有备份恢复脚本测试 5 项 / 209 断言，本地 PostgreSQL 通过）、PHPStan level 6（0 错误）、Pint、CI 依赖审计；H5 Vitest 99 项通过；GitHub Actions CI 仅保留 `workflow_dispatch` 手动触发。

## 项目目录

```
ai-industry/
├── app/
│   ├── Console/Commands/        # automation:scan / notifications:* / retention:scan / maintenance:* / pack:* / feature:* / agents:run / agent:eval / llm:* 等
│   ├── Domain/                  # 领域服务层（模块化单体核心）
│   │   ├── Agent/               # Agent 运行时、工具网关（9 工具）、AI 问答与评测、提示词/schema 版本
│   │   ├── Feature/             # FeatureFlagService / FeatureDisabledException 业务关停开关
│   │   ├── Ops/                 # OpsHealthService / DataLifecycleService 可观测与生命周期
│   │   ├── Archive/             # 归档只读查询、导出与审批+双人复核清理
│   │   ├── Pack/                # 包引擎、快照/升级/回滚、覆盖层、漂移、受控切换
│   │   ├── Api/                 # ApiPayloadCipher 报文加解密
│   │   ├── Approval/            # 通用审批框架（路由/审批/转交/撤回/超时）
│   │   ├── Archive/             # ArchiveExportService 归档导出（zip/JSON/NDJSON/脱敏/校验和）
│   │   ├── Attachment/          # 附件服务（白名单/预签名/短时下载/逻辑删除）
│   │   ├── Audit/               # 审计上下文、OperationLogger、脱敏
│   │   ├── Auth/                # V1 认证（登录/改密/登出）与 RBAC/DataScope/FieldMasker/Gate
│   │   ├── Automation/          # 自动化引擎/扫描/动作执行/幂等/递归防护/失败告警
│   │   ├── Cache/               # SafeCache 缓存防护（防击穿/穿透/雪崩）
│   │   ├── Calendar/            # 工作日历与超时阈值服务
│   │   ├── Config/              # B14 ConfigService、B19 DictionaryService、B17 往来、B15 日历与校验器
│   │   ├── Dashboard/           # DashboardQueryService（B20 合并/60s 缓存/Widget/下钻）
│   │   ├── DataRequest/         # B16 数据请求状态流转、时间线、删除证明校验
│   │   ├── Flow/                # 状态机、Guard DSL、领域事件
│   │   ├── Form/                # 动态表单 schema/校验/条件可见/动作
│   │   ├── Import/              # CSV 模板/预览（HMAC 批次令牌）/提交（单事务/幂等/回滚）
│   │   ├── Llm/                 # 多厂商 LLM 网关（ProviderCatalog / LlmManager / LlmConfigService / 协议客户端）
│   │   ├── Meta/                # 元模型（字段类型映射、表单 schema）
│   │   ├── Notification/        # 通知服务/模板/偏好/收件人/通道适配/SendNotificationJob/升级/健康
│   │   ├── Pack/                # 行业包校验/DDL/迁移/安装器/目录/健康检查/租户初始化服务
│   │   ├── Query/               # 安全查询 DSL（白名单/参数化/limit/DataScope/FieldMasker）
│   │   ├── Record/              # RecordService 统一写入口（B18 幂等/乐观锁）
│   │   ├── Retention/           # RetentionService 留存扫描（生成清理待办，不物理删除）
│   │   ├── Storage/             # 对象存储适配（oss / MinIO）
│   │   └── Tenancy/             # 租户上下文、TenantContextMiddleware、SchemaManager、EntityRegistry
│   ├── Http/
│   │   ├── Controllers/Api/V1/  # /api/v1 控制器（Auth、Llm、Admin、Notification、Import、DataRequest、Dashboard 等子目录）
│   │   ├── Middleware/          # RequestId、签名、报文加解密、审计、租户等中间件
│   │   ├── Requests/Api/V1/     # 表单请求校验（含 Admin/Llm/Notification/Import/DataRequest 等）
│   │   └── Responses/           # ApiResponse 统一响应 envelope
│   ├── Jobs/                    # 队列任务（SendNotificationJob、PackInstallJob 等）
│   ├── Filament/                # Filament 5 管理端页面（实体/行业包/租户向导/配置/通知/Agent）
│   ├── Jobs/                    # RunAgentJob / SendNotificationJob / PackInstallJob 等
│   ├── Models/                  # B1-B20 通用表与平台 Eloquent 模型
│   ├── Providers/               # App / Authorization / RateLimit / Automation / Notification / Attachment 服务提供者
├── bootstrap/                   # 应用引导：中间件优先级/别名、异常渲染、服务提供者
├── config/                      # api_security、rate_limit、cache_safe、security、apidoc、audit、pack、rbac、database、encryptable、llm、notification、import、data_request、maintenance 等
├── database/migrations/         # core B1-B20（erik_ 前缀）、Sanctum、密码历史、加密列加宽、旧表前缀升级、operation_log 分区
├── docker/backup/               # 备份/PITR 服务入口脚本
├── docs/
│   ├── design/                  # 00-04 详细功能设计（含各批次实现补充）
│   ├── industry-packs/          # 01-14 行业包完整配置
│   ├── ops/                     # backup-restore.md、partitioning.md、feature-switches.md 运维手册
│   ├── pet/                     # 小业（Xiaoye）中英文图集
│   ├── diagrams/                # README 架构/功能/请求周期/生命周期 SVG（zh / en）
│   ├── 开发任务规划.md
│   └── 通用底座-项目规划与功能拆分.md
├── packs/                       # 14 个行业包声明式定义（mold/text/cons/chgr/light/furn/dsgn/hw/comp/craft/toy/pkg/med/garm）
├── public/                      # Web 入口（index.php）与 H5 构建产物（public/h5）
├── resources/                   # Blade 视图与 Vue 3 H5 源码（resources/js/h5）
├── routes/
│   ├── api.php                  # /api 分组：throttle:api + api-signature + api-encrypt + v1 前缀
│   ├── api/v1.php               # /api/v1 全部路由（auth、llm、admin、meta/entities/forms/attachments/approvals、agents/qa、features 等）
│   ├── console.php              # 调度任务 / 控制台路由
│   └── web.php                  # Web 路由
├── scripts/ops/                 # backup.sh / backup-verify.sh / restore.sh / restore-drill.sh
├── scripts/security/            # scan-secrets.php / generate-sbom.php / security-check.sh
├── config/features.php          # 18 项业务关停开关定义（FEATURE_<KEY>_ENABLED + 租户 B14）
├── scripts/obfuscate-release.php # 发布构建：复制运行时文件、去注释/空白、php -l、build-manifest.json
├── site/                        # 中英双语静态站点（产品介绍/功能特性/一键安装/使用说明，不含版本日志与内部规划）
├── tests/                       # Unit + Feature（PHPUnit 12）
├── docker/                      # Dockerfile、nginx、php、worker、scheduler、backup、oss 配置
├── install.sh                   # 一键安装脚本（Docker Compose 环境准备、启动、OSS 初始化、平台管理员与行业包发布）
├── docker-compose.yml           # nginx + app + worker + scheduler + backup + postgres + oss（WAL 归档卷）
├── composer.json                # Composer 依赖声明（composer.lock 由本地安装生成，*.lock 不入库）
├── phpstan.neon / phpunit.xml
├── NOTICE / LICENSE / README.md / README.en.md
└── .env.example
```

## 项目宠物 · 小业（Xiaoye）

<img src="docs/pet/zh/xiaoye-onduty.svg" width="150" alt="小业（Xiaoye）值守形态">

**小业（Xiaoye）** 是 AI Industry 的项目宠物，一只在蜂巢里值班的小蜜蜂：通用底座是巢，行业包是蜂房，十四个行业流程围着同一个中心转。五种状态跟着平台场景切换，十二种表情跟着你点；在[项目站点](https://package.erik.xyz/ai-industry/)里它还担任首屏主角、404 页的巡检员，以及「只有宠物图片、没有文字」的返回顶部按钮。中英文各有一套独立图集（`docs/pet/zh/` 与 `docs/pet/en/`）。

| 值守 `(⌐■_■)` | 选型 `(・_・)?` | 巡检 `(⊙_⊙)` | 迁移 `(￣▽￣)ノ` | 警觉 `(>_<)!` |
|---|---|---|---|---|
| <img src="docs/pet/zh/xiaoye-onduty.svg" width="80" alt="值守"> | <img src="docs/pet/zh/xiaoye-selecting.svg" width="80" alt="选型"> | <img src="docs/pet/zh/xiaoye-inspecting.svg" width="80" alt="巡检"> | <img src="docs/pet/zh/xiaoye-migrating.svg" width="80" alt="迁移"> | <img src="docs/pet/zh/xiaoye-alarmed.svg" width="80" alt="警觉"> |
| 平台待命，底座与包绑定一致 | 后台选行业，预览后套用 | 核对租户 schema、权限与审计 | 受控切换，旧 schema 归档只读 | 拦截非法迁移与越权写回 |

十二种表情：笑、欢乐、哭、沮丧、惊恐、愤怒、撒娇、卖萌、讨好、敲打、捂脸、吐舌头（`docs/pet/zh/expressions/`）。

## 适用行业

已内置 14 个行业包，每个行业包可独立启用：

1. **纺织**：织造/印染/后整理，布号/订单主线，打样-采购-织造-印染-验布-出货
2. **3C**：消费电子/配件/智能硬件制造，工单主线，NPI-BOM-采购-IQC-SMT/组装-测试-出货-ECN/追溯
3. **充电器**：电源适配器/充电器/快充/无线充，批次主线，规格评审-采购-IQC-组装-老化安规-出货-认证追溯
4. **照明灯具**：LED 灯具/商业/户外/家居照明，订单主线，设计选型-采购-组装-老化光电测试-出货-工程安装
5. **家具**：定制/板式/实木/软体家具，订单主线，量尺-拆单-开料封边打孔-涂装组装-包装-配送安装
6. **设计**：品牌/平面/工业/空间/UI 设计服务，项目主线，商机提案-合同-立项-设计评审-交付验收-回款
7. **五金加工制造**：五金件下料/冲压/CNC/焊接/表面处理外协，加工单主线，图纸评审-采购-生产-质检-出货
8. **元器件**：电阻/电容/电感/连接器等电子元器件制造，订单主线，规格确认-采购-生产-电性能测试-质检-出货
9. **手工品**：木艺/陶艺/织绣等手工艺品定制，订单主线，需求确认-打样-备料-手作-质检-包装-出货
10. **玩具制造**：毛绒/塑胶/电子/益智玩具制造，订单主线，设计评审-采购-生产-安规测试-质检-出货-召回
11. **包装**：瓦楞纸箱/彩盒/包装袋/标签印刷制造，订单主线，设计打样-采购-印刷模切糊盒-质检-出货
12. **医疗器械**：医疗器械研发制造，订单主线，技术评审-采购-生产-灭菌-质检-放行-出货-不良事件
13. **服装**：服装设计打样与生产制造，订单主线，样衣确认-面辅料采购-裁剪车缝后整-质检-包装出货
14. **模具**：注塑/压铸/冲压/吹塑等模具制造，模号主线，设计-采购-加工-外发-交付全流程

后续可按行业包规范扩展更多行业。

## 安装与使用

### 环境要求

- PHP 8.5（启用 `pdo_pgsql`）与 Composer
- PostgreSQL 16
- Docker Engine + Compose v2（推荐）
- 对象存储：[oss](https://github.com/erikwang2013/oss) 或 [MinIO](https://github.com/minio/minio)（S3 兼容）

### 一键安装（推荐）

在已安装 Docker Engine + Compose v2 的 Linux 主机上，一条命令完成获取仓库、生成 `.env`、构建启动、健康检查、OSS 初始化、平台管理员创建与内置行业包发布（首次构建会编译 oss，约 10 分钟）：

```bash
curl -fsSL https://raw.githubusercontent.com/erikwang2013/ai-industry/main/install.sh | bash
```

已经在仓库根目录时可直接执行：

```bash
bash install.sh
```

脚本自动完成：

1. 检测 `docker compose`、`curl` 与 `openssl`；不在仓库内运行时自动克隆到 `./ai-industry`（可用 `--repo` / `--branch` / `--dir` 指定）。
2. 从 `.env.example` 生成 `.env`（已存在时保留原配置）：写入 `APP_KEY`、`ENCRYPTION_KEY`、数据库 owner/运行角色凭据（`DB_SCHEMA_ADMIN_*` / `DB_RUNTIME_*` / `DB_SCHEMA_RUNTIME_ROLE`）、`OPS_METRICS_TOKEN`、`APIDOC_PASSWORD` / `APIDOC_SECRET_KEY`（并启用 `APIDOC_AUTH_ENABLE=true`）、`OSS_ACCESS_KEY_ID` / `OSS_SECRET_ACCESS_KEY`、`OSS_BUCKET`、`BACKUP_PASSPHRASE` 与 `APP_PORT`；全新安装强制 `APP_ENV=production` / `APP_DEBUG=false` / `LOG_LEVEL=info`，HTTPS `APP_URL` 时自动设置 `SESSION_SECURE_COOKIE=true`，HTTP 安装自动设置 `APIDOC_REQUIRE_HTTPS=false` 以便本地打开 `/apidoc`。
3. 执行 `docker compose up -d --build` 启动 nginx、app、worker、scheduler、backup、postgres 与 oss，并等待 `http://127.0.0.1:8000/healthz` 就绪。
4. 通过 oss 管理接口自动创建 `.env` 中的 S3 访问密钥与 bucket（`--skip-storage` 可跳过）。
5. 执行 `php artisan system:bootstrap`：创建平台租户与平台管理员、发布 14 个内置行业包（MOLD 最后）；初始管理员密码仅在首次创建时打印一次。

常用参数（`bash install.sh --help` 查看全部参数）：

| 参数 | 默认 | 说明 |
|------|------|------|
| `--dir <目录>` | 当前仓库或 `./ai-industry` | 安装目录 |
| `--port <端口>` | `8000` | 对外 HTTP 端口（写入 `APP_PORT`） |
| `--oss-port <端口>` | `9000` | 对象存储 OSS 端口（写入 `OSS_PORT`，端口冲突时修改） |
| `--oss-endpoint <URL>` | `http://127.0.0.1:<OSS_PORT>` | 浏览器访问预签名 URL 的 OSS 端点（写入 `OSS_ENDPOINT`） |
| `--repo <地址>` / `--branch <分支>` | 官方仓库 / `main` | 远程安装使用的仓库与分支 |
| `--admin-username <名称>` / `--admin-password <密码>` | `admin` / 自动生成 | 初始平台管理员；密码必须满足密码策略（≥10 位且含至少 3 类字符），显式传入时会重置已有管理员密码 |
| `--platform-tenant <编码>` | `platform` | 平台租户编码 |
| `--skip-storage` | 关闭 | 跳过 OSS 访问密钥与 bucket 自动初始化（使用 MinIO 或已有 OSS 时） |
| `--no-build` | 关闭 | 复用已构建镜像，不重新 build |
| `--dry-run` | 关闭 | 仅打印执行计划，不修改文件、不启动容器 |

安装完成后：

- 访问首页 `http://127.0.0.1:8000/`、管理端 `http://127.0.0.1:8000/admin`、H5/PWA `http://127.0.0.1:8000/h5`、API 文档 `/apidoc`、健康检查 `/healthz`。
- 在管理端登录页填写平台租户编码（默认 `platform`）与用户名（默认 `admin`），输入脚本输出的初始密码；登录后按页面提示在「账号安全」修改初始密码，再在「租户初始化向导」中创建业务租户并安装行业包。
- 脚本可安全重跑：保留已有 `.env`、Docker 数据卷与管理员密码（仅在显式传入 `--admin-password` 时重置），行业包发布幂等。
- 安装脚本生成的 `APIDOC_PASSWORD`、`OPS_METRICS_TOKEN` 与数据库运行角色凭据保存在 `.env`（权限 600）；`/apidoc` 默认开启鉴权，请使用生成的凭据或改由网关拦截。
- 生产环境仍需配置 HTTPS 反向代理、强数据库/备份口令、MinIO 或外部对象存储与监控告警，详见下文 Docker Compose 手动步骤、`docker/README.md` 与 `docs/ops/`。

### Docker Compose 手动启动

1. 准备环境变量（`.env` 不要提交）：

```bash
cp .env.example .env
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
sed -i "s|^ENCRYPTION_KEY=.*|ENCRYPTION_KEY=base64:$(openssl rand -base64 32)|" .env
# 生成接口文档登录密码/签名密钥与 /metrics 令牌
sed -i "s|^APIDOC_PASSWORD=.*|APIDOC_PASSWORD=$(openssl rand -hex 12)|" .env
sed -i "s|^APIDOC_SECRET_KEY=.*|APIDOC_SECRET_KEY=$(openssl rand -hex 24)|" .env
sed -i "s|^OPS_METRICS_TOKEN=.*|OPS_METRICS_TOKEN=$(openssl rand -hex 24)|" .env
# 数据库 owner（postgres 超级用户）与运行角色凭据（生产必须使用随机口令）
sed -i "s|^# DB_SCHEMA_ADMIN_PASSWORD=.*|DB_SCHEMA_ADMIN_PASSWORD=$(openssl rand -hex 16)|" .env
DB_RUNTIME_PASS="$(openssl rand -hex 16)"
cat >> .env <<EOF
DB_SCHEMA_ADMIN_USERNAME=ai_industry
DB_RUNTIME_PASSWORD=${DB_RUNTIME_PASS}
DB_SCHEMA_RUNTIME_ROLE=ai_industry_app
EOF
sed -i "s|^DB_USERNAME=.*|DB_USERNAME=ai_industry_app|" .env
sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=${DB_RUNTIME_PASS}|" .env
# 在 .env 中填写 OSS_ACCESS_KEY_ID、OSS_SECRET_ACCESS_KEY
```

2. 构建并启动 nginx、app、worker、scheduler、postgres 与 oss：

```bash
docker compose up -d --build
curl -fsS http://127.0.0.1:8000/healthz
```

首次构建会编译 oss（约 10 分钟）。直接以 HTTP 访问时（非 HTTPS）需在 `.env` 设置 `APIDOC_REQUIRE_HTTPS=false` 才能登录 `/apidoc`；外层 TLS 反向代理请把 `X-Forwarded-Proto: https` 透传到 Nginx（compose 配置已传递）并设置 `APIDOC_TRUST_PROXY=true`。启动后按 [docker/README.md](docker/README.md) 初始化 oss 管理员密码、S3 密钥与 bucket；改用 MinIO 时设置 `OBJECT_STORAGE_DISK=minio` 与 `MINIO_*` 即可，无需改动代码。容器内命令通过 `docker compose exec app php artisan ...` 执行。

### 本地运行

```bash
composer install
cp .env.example .env
php artisan key:generate
# 生成敏感字段加密密钥（32 字节，AES-256-GCM）
sed -i "s|^ENCRYPTION_KEY=.*|ENCRYPTION_KEY=base64:$(openssl rand -base64 32)|" .env
# 生成接口文档登录密码/签名密钥与 /metrics 令牌
sed -i "s|^APIDOC_PASSWORD=.*|APIDOC_PASSWORD=$(openssl rand -hex 12)|" .env
sed -i "s|^APIDOC_SECRET_KEY=.*|APIDOC_SECRET_KEY=$(openssl rand -hex 24)|" .env
sed -i "s|^OPS_METRICS_TOKEN=.*|OPS_METRICS_TOKEN=$(openssl rand -hex 24)|" .env
# 按 .env 准备 PostgreSQL 数据库（默认 ai_industry / ai_industry）
php artisan migrate --force
php artisan serve --host=127.0.0.1 --port=8000
curl -fsS http://127.0.0.1:8000/healthz
```

本地可另开终端运行 `php artisan queue:work` 与 `php artisan schedule:work`。接口文档默认挂在 `/apidoc`；认证接口位于 `/api/v1/auth/*` 与 `/api/v1/me`。

### 环境变量与安全配置（API 加固 / 缓存防护 / LLM）

以下变量均可在 `.env` 配置；`.env.example` 提供通用模板（通知/导入/数据请求/维护配置、`H5_API_BASE_URL`、`LLM_ALLOW_PRIVATE_NETWORKS` 未列出时使用下表默认值）；限流与缓存防护默认启用，接口签名与报文加密默认关闭；LLM 配置优先读写租户 B14，环境变量仅作回退。

| 变量 | 默认值 | 说明 |
|------|--------|------|
| `FEATURE_<KEY>_ENABLED` | `true` | 业务关停开关全局急停（如 `FEATURE_LLM_ENABLED=false` 强制关闭且租户不可覆盖）；也可通过 B14 `feature.<key>.enabled` 按租户关闭；详见 `docs/ops/feature-switches.md` |
| `BACKUP_ENABLED` | `1` | 备份脚本/`backup` 服务开关；`0/false/off` 时跳过备份并正常退出 |
| `OPS_METRICS_TOKEN` | 空（安装脚本生成） | `/metrics` 访问令牌（`Authorization: Bearer` 或 `X-Metrics-Token`）；为空时禁用返回 403 |
| `CORS_ALLOWED_ORIGINS` | 空 | 允许跨域访问 `api/*` 的精确源列表（逗号分隔）；H5 使用跨域名 `H5_API_BASE_URL` 时必须配置，空值表示不开放跨域 |
| `RATE_LIMIT_MFA_PER_MINUTE` | `10` | `/me/mfa/*` 管理端点每用户/IP 每分钟限流 |
| `DB_RUNTIME_USERNAME` / `DB_RUNTIME_PASSWORD` / `DB_SCHEMA_RUNTIME_ROLE` | 安装脚本生成 | Docker Compose 首次初始化创建非超级用户运行角色；应用连接使用该角色，`DB_SCHEMA_ADMIN_*` 作为 schema owner 负责迁移与租户/归档 DDL |
| `OPS_HEARTBEAT_REQUIRED` / `OPS_BACKUP_REQUIRED` | `true` / 生产 `true` | 是否要求调度心跳与备份新鲜度检查 |
| `OPS_QUEUE_BACKLOG_WARN` / `OPS_QUEUE_OLDEST_WARN_SECONDS` / `OPS_FAILED_JOBS_WARN` | `500` / `600` / `10` | 队列积压、队首等待与近 24h 失败任务告警阈值 |
| `OPS_OUTBOX_BACKLOG_WARN` / `OPS_OUTBOX_OLDEST_WARN_SECONDS` | `500` / `900` | 通知发件箱积压与最老待发告警阈值 |
| `OPS_HEARTBEAT_STALE_SECONDS` / `OPS_BACKUP_AGE_WARN_HOURS` / `OPS_DISK_FREE_PERCENT_WARN` | `180` / `36` / `10` | 心跳过期、备份过期与磁盘剩余百分比告警阈值；见 `docs/ops/observability.md` |
| `ATTACHMENT_SCANNER_DRIVER` | `signature` | 附件扫描驱动：`signature` / `clamav` / `noop`（生产建议 `clamav`）；`CLAMAV_HOST` / `CLAMAV_PORT` / `CLAMAV_TIMEOUT_SECONDS` 配置 clamd |
| `OPS_LIFECYCLE_WARN_TABLE_MB` | `1024` | 高增长表单表体积告警阈值（MB）；见 `docs/ops/data-lifecycle.md` |
| `OPS_DRILL_REPORT_DIR` / `OPS_DRILL_REQUIRED` / `OPS_DRILL_MAX_AGE_HOURS` | `storage/app/drills` / 生产 `true` / `192` | 恢复演练 JSON 报告目录、是否要求报告新鲜成功、过期阈值（小时） |
| `OPS_AUDIT_ARCHIVE_DIR` | `storage/app/audit-archives` | `audit:archive` 审计归档默认输出目录（NDJSON + SHA-256 manifest） |
| `DB_PREFIX` | `erik_` | 数据库物理表前缀（`core.erik_*`、`tenant_<id>.erik_*`、Laravel 系统表 `erik_*`）；manifest `table_name` 保持逻辑名，Laravel 连接/DDL 自动加前缀；已有旧库升级执行 `php artisan migrate --force`（预检重命名 `core.erik_migrations`，兼容迁移 `2026_12_26_235000_rename_legacy_tables_to_erik_prefix.php` 批量重命名旧 core/tenant/archive 表） |
| `RATE_LIMIT_API_PER_MINUTE` | `120` | `throttle:api` 每主体（认证用户按 `user:<id>`，匿名按 IP）+ 每路由每分钟请求数 |
| `RATE_LIMIT_LOGIN_PER_MINUTE` | `10` | 登录端点按 IP + 用户名 + `tenant_code` 限流 |
| `RATE_LIMIT_LOGIN_IP_PER_MINUTE` | `30` | 登录端点按来源 IP 限流 |
| `API_SIGNATURE_ENABLED` | `false` | 是否开启 `/api/v1` HMAC-SHA256 签名校验 |
| `API_SIGNATURE_SECRET` | 空 | 签名密钥，**至少 16 字符**；不足时请求 fail-closed 返回 500 `SIGNATURE_MISCONFIGURED` |
| `API_SIGNATURE_TIMESTAMP_HEADER` / `NONCE_HEADER` / `SIGNATURE_HEADER` | `X-Timestamp` / `X-Nonce` / `X-Signature` | 签名请求头名称 |
| `API_SIGNATURE_TOLERANCE_SECONDS` | `300` | 时间戳容忍窗口（秒） |
| `API_SIGNATURE_NONCE_TTL_SECONDS` | `600` | nonce 防重放记录 TTL（秒）；多节点部署需共享缓存存储 |
| `API_PAYLOAD_ENCRYPTION_ENABLED` | `false` | 是否开启报文加解密 |
| `API_PAYLOAD_ENCRYPTION_FORCE` | `false` | 强制所有 `/api/v1` 请求按加密处理（客户端无需带标记头） |
| `API_PAYLOAD_KEY` | 空 | 32 字节主密钥（支持 `base64:` 前缀、64 位 hex、原始 32 字节或明文 base64）；**必须解析为 32 字节**，否则 500 `PAYLOAD_ENCRYPTION_MISCONFIGURED` |
| `API_PAYLOAD_CIPHER` | `aes-256-gcm` | 支持 `aes-256-gcm`、`aes-256-cbc-hmac`、`sm4-cbc`、`zuc-128`，启用 sodium 扩展时可用 `sodium-xchacha20` |
| `API_PAYLOAD_ENCRYPTION_HEADER` | `X-Payload-Encrypted` | 请求/响应加密标记头（请求值 `1`/`true` 触发；响应写 `1` 且 `Content-Type: text/plain; charset=UTF-8`） |
| `CACHE_SAFE_STORE` / `CACHE_SAFE_PREFIX` | 默认 store / `safe_cache:` | SafeCache 使用的缓存存储与前缀 |
| `CACHE_SAFE_DEFAULT_TTL` / `CACHE_SAFE_JITTER` | `300` / `60` | 默认 TTL 与 TTL 抖动（秒） |
| `CACHE_SAFE_NEGATIVE_TTL` / `CACHE_SAFE_STALE_TTL` | `30` / `300` | 空值负缓存 TTL 与过期副本 TTL（秒） |
| `CACHE_SAFE_LOCK_SECONDS` / `CACHE_SAFE_LOCK_WAIT_SECONDS` | `10` / `3` | 互斥锁持有时间与等待时间（秒） |
| `CACHE_SAFE_LOCK_PREFIX` | `safe_cache:lock:` | 互斥锁键前缀 |
| `H5_API_BASE_URL` | `/api/v1` | H5/PWA 客户端 API 基础地址（注入 `window.__H5_CONFIG__.apiBaseUrl`）；跨域名可设为 `https://api.example.com/api/v1` |
| `LLM_TIMEOUT_SECONDS` | `30` | LLM 请求默认超时（秒），限制 1-120 |
| `LLM_ALLOW_PRIVATE_NETWORKS` | `false` | 显式允许 LLM `base_url` 使用回环/私网/内网端点（默认拒绝，本地目录 Provider 如 Ollama 默认允许回环） |
| `LLM_MAX_TOKENS` | `1024` | LLM 默认最大输出 token，限制 1-32768 |
| `LLM_PROVIDER` | 空 | 环境回退 Provider ID；留空关闭回退（租户未配置默认 Provider 时生效） |
| `LLM_PROTOCOL` | `openai` | 回退协议：`openai` / `anthropic` / `gemini` |
| `LLM_BASE_URL` / `LLM_MODEL` / `LLM_API_KEY` | 空 | 回退 Provider 的地址、模型与 Key（`LLM_BASE_URL` 与 `LLM_MODEL` 必填；Key 明文放 `.env`，勿提交） |
| `BACKUP_PASSPHRASE` | 必填（脚本校验） | 备份加密口令（GPG 对称加密）；同时配置 `BACKUP_DIR` / `BACKUP_OFFSITE_DIR` 等脚本变量，详见 `.env.example` 与 `docs/ops/backup-restore.md` |
| `BACKUP_RETENTION_DAYS` / `BACKUP_MIN_KEEP` / `BACKUP_INTERVAL_SECONDS` | `30` / `3` / `86400` | 备份保留天数、最小保留份数与备份循环周期（秒）；`BACKUP_BASEBACKUP` 控制是否使用 pg_basebackup |
| `BACKUP_ON_START` / `BACKUP_BASEBACKUP` / `BACKUP_VERIFY_AFTER` / `BACKUP_OFFSITE_COMMAND` | `1` / `0` / `1` / 空 | 容器启动是否立即备份、是否启用 pg_basebackup、备份后是否校验、异地副本命令；`BACKUP_OFFSITE_DIR` 为异地目录；`BACKUP_ALLOW_PLAINTEXT`、`BACKUP_DIR`、`PG_BIN` 见 `.env.example` 注释 |
| `WAL_RETENTION_DAYS` / `DRILL_INTERVAL_SECONDS` / `BACKUP_EXTRA_DIRS` | `30` / `604800` / 空（Compose 默认 `attachments=/attachments`） | WAL 归档保留天数、自动恢复演练周期（秒）、随批次归档的额外目录（`name=path,...`，压缩为 `<name>.tar.gz`） |
| `NOTIFICATION_LEASE_MINUTES` / `NOTIFICATION_MAX_RETRIES` / `NOTIFICATION_FAILURE_THRESHOLD` / `NOTIFICATION_ESCALATION_WINDOW_DAYS` | `5` / `5` / `5` / `7`（`config/notification.php` 默认） | 通知发送租约时长、最大重试次数（1-5）、通道连续失败告警阈值与升级窗口天数；退避 `1/5/15/60/240` 分钟、批大小 100、每日 08:30 汇总（该组变量仅由 `config/notification.php` 读取，`.env.example` 未列出） |
| `WECOM_WEBHOOK_URL` / `WECOM_WEBHOOK_SECRET` / `WECOM_TIMEOUT_SECONDS`；`WECHAT_APP_ID` / `WECHAT_APP_SECRET` / `WECHAT_TEMPLATE_ID` / `WECHAT_API_BASE` / `WECHAT_TOKEN_TTL` / `WECHAT_TIMEOUT_SECONDS`；`NOTIFICATION_SMS_DRIVER` / `NOTIFICATION_SMS_ENDPOINT` / `NOTIFICATION_SMS_API_KEY` / `NOTIFICATION_SMS_SIGN` / `NOTIFICATION_SMS_TIMEOUT_SECONDS` | 空 / 默认（超时 5 秒、`WECHAT_TOKEN_TTL=7000`、`NOTIFICATION_SMS_DRIVER=http`，`config/notification.php`） | 企业微信 webhook、微信服务号模板消息、短信通道配置；未配置时通道降级并按失败阈值告警 |
| `IMPORT_MAX_BYTES` / `IMPORT_MAX_ROWS` / `IMPORT_TOKEN_TTL_MINUTES` / `IMPORT_PREVIEW_ROWS` | `5242880`（5MB） / `5000` / `15` / `5`（`config/import.php`） | CSV 导入大小/行数上限、预览批次令牌有效期与预览返回行数；XLSX 不支持（仅由 `config/import.php` 读取，`.env.example` 未列出） |
| `DATA_REQUEST_REQUIRE_APPROVAL` | `false`（`config/data_request.php`） | 数据请求处理是否要求审批证据；为 true 时未附审批证据的完成操作被拒绝（`config/data_request.php` 读取） |
| `MAINTENANCE_PARTITION_MONTHS_AHEAD` / `MAINTENANCE_STORAGE_WARN_TABLE_MB` / `MAINTENANCE_STORAGE_TOP_TABLES` | `2` / `1024` / `15`（`config/maintenance.php`） | `maintenance:partitions` 预建未来月份分区数、`maintenance:storage-report` 单表体积告警阈值与 Top 表数量（`config/maintenance.php` 读取，`.env.example` 未列出） |

**生产开启签名 / 加解密注意事项**

- 必须全程 HTTPS：签名与报文加密不替代 TLS，只做接口级完整性与机密性加固；客户端与服务端需同步密钥、请求头与加密开关约定。
- `API_SIGNATURE_SECRET` 至少 16 字符（建议 32 字节以上随机值）；`API_PAYLOAD_KEY` 必须解析为 32 字节；配置错误一律 fail-closed（500），不会降级放行。`API_PAYLOAD_KEY` 与 `ENCRYPTION_KEY` 相互独立，均不可随意更换。
- nonce 防重放依赖缓存 `Cache::add`：多节点/多实例必须共享同一缓存存储（当前默认 `CACHE_STORE=database`，或统一改用共享存储）并保持节点时钟同步；建议 nonce TTL 不小于时间戳容忍窗口（默认 600 ≥ 300）。
- SafeCache 的互斥锁依赖实现了 `LockProvider` 的缓存存储（array / file / database / redis）；多节点部署需共享 store 与锁前缀，并统一配置 `CACHE_SAFE_*`。锁等待超时默认回退过期副本，无副本且 `fail_open=true` 时直算，接受短时击穿风险。
- `/apidoc` 生产保护：默认 `APIDOC_AUTH_ENABLE=true`，安装脚本会生成强 `APIDOC_PASSWORD` 与 `APIDOC_SECRET_KEY`（或在网关拦截 `/apidoc`）；禁止使用空凭据匿名暴露在生产公网。
- 敏感字段加密依赖 `ENCRYPTION_KEY`（32 字节，`base64:` 前缀）；限流、签名、加解密、LLM 与缓存防护的 `.env` 变量请参考 `.env.example`，不要提交真实密钥。
- LLM 租户级 `api_key` 依赖 `APP_KEY` 派生密钥加密（`enc:v1:`）：更换 `APP_KEY` 会使已存 Key 无法解密并报 500 `LLM_CONFIG_INVALID`，需在轮换前通过管理端/CLI 重新录入 Key；生产建议使用管理端或 CLI 保存 Key 而非 `.env` 回退，环境变量回退仅用于本地/演示。

### 常用命令

| 命令 | 说明 |
|------|------|
| `php artisan automation:scan` | 扫描并执行行业包自动化规则（每 10 分钟调度；事件触发经 `AutomationEngine`） |
| `php artisan notifications:dispatch` / `notifications:recover-leases` / `notifications:digest` / `notifications:scan-escalations` | 投递通知（每分钟）、回收过期租约、每日 08:30 汇总、升级扫描 |
| `php artisan retention:scan` | 按 B14 `retention.*` 规则生成 `retention_cleanup` 待办（不物理删除） |
| `php artisan pack:validate MOLD` | 校验行业包清单与引用文件 |
| `php artisan pack:list [--status=published] [--json]` | 列出行业包目录（固定排序，MOLD 置于最后） |
| `php artisan pack:health --tenant=<id\|code> [--json]` | 检查租户已安装行业包的 schema/表/索引/定义健康状态 |
| `php scripts/ops/backup.sh` / `backup-verify.sh` / `restore.sh` / `restore-drill.sh` | 加密基线备份与 WAL 归档（PITR）、校验、时间点恢复与恢复演练（`docker/backup` 服务自动调度；见 `.env.example` 与 `docs/ops/backup-restore.md`） |
| `php artisan maintenance:partitions [--report] [--ensure --months=2] [--archive-before=YYYY-MM --confirm]` | `core.erik_operation_log` 分区报告、幂等建未来分区、安全摘除归档（不 DROP）；每日调度 |
| `php artisan maintenance:storage-report [--json] [--top=15] [--warn-mb=1024]` | 输出 Top 大表、索引体积与阈值告警；每日调度 |
| `php artisan maintenance:lifecycle-report [--json] [--fail-on=warn]` | 高增长表估算行数/体积与留存建议（只读报告）；每日调度 |
| `php artisan ops:heartbeat [--json]` | 写入调度心跳（每分钟调度），供健康报告与 `/metrics` 检查 |
| `php artisan ops:health-report [--json] [--fail-on=warn\|critical\|never]` | 输出数据库/队列/发件箱/心跳/备份/分区/磁盘/扫描器健康报告与退出码 |
| `php artisan audit:export --tenant=<id\|code> [--from=] [--to=] [--result=] [--output=]` | 导出 B12 审计日志 NDJSON（也可用管理 API `/api/v1/admin/audit/export`，权限 `admin:audit:read`） |
| `php artisan audit:archive --tenant=<id\|code> [--output-dir=] [--upload-command=] [--json]` | 生成审计 NDJSON + SHA-256 manifest（可接 WORM/对象锁上传钩子，写 `audit.archive` 审计） |
| `php artisan maintenance:prune [--table=notification_outbox\|agent_run\|job_run_state] [--confirm] [--json]` | 高增长表终态行清理（默认 dry-run；仅保留期外终态行，写 `maintenance.prune` 审计） |
| `php artisan feature:list [--tenant=] [--json]` / `feature:set <key> <on\|off> --tenant=` | 查看/设置租户业务关停开关（18 项） |
| `php artisan system:bootstrap [--tenant-code=platform] [--admin-username=admin] [--json]` | 首次安装初始化：创建平台租户与平台管理员（BASE_PLATFORM_ADMIN）、发布 7 个内置行业包；幂等，可重跑 |
| `php artisan user:reset-password --tenant=<id\|code> --username=<name> [--password=] [--json]` | 重置租户用户密码、解除锁定并强制下次登录改密（省略密码时生成一次性密码并只打印一次） |
| `php artisan agents:run --tenant=<id\|code> [--agent=]` / `agent:eval` | 手动运行 Agent / 提示词与红队评测门禁 |
| `bash scripts/security/security-check.sh` | 本地安全门禁：密钥扫描 + `composer audit --no-dev` + CycloneDX SBOM（`build/sbom.cdx.json`） |
| `php artisan migrate --force` | 执行迁移（含旧库 `erik_` 表前缀升级预检与表重命名） |
| `php artisan pack:publish MOLD --pack-version=1.0.0` | 校验通过后发布行业包到 `core.erik_pack_registry` |
| `php artisan llm:providers [--json]` | 列出内置 LLM Provider 目录、协议与示例模型 |
| `php artisan llm:configure --tenant=<id\|code> --provider=<id> [--base-url=] [--api-key=] [--model=] [--protocol=] [--default] [--disable] [--json]` | 配置租户 LLM Provider（Key 加密存储、不打印；省略 `--api-key` 保留旧 Key） |
| `php artisan llm:test --tenant=<id\|code> [--provider=<id>]` | 对已配置 Provider 发送最小探测并输出结果 |
| `php artisan test` | 运行测试套件（与 `composer test` 等价） |
| `php artisan route:list` | 查看已注册路由（含 `/api/v1` 全部业务接口与 `/apidoc`） |
| `composer analyse` / `composer lint` | PHPStan 静态分析与 Pint 代码风格检查 |
| `composer validate` | 校验 `composer.json` 元数据与依赖声明（`composer.lock` 已入库，构建可复现） |
| `php scripts/obfuscate-release.php [output-dir]` | 生成发布构建目录（默认 `build/obfuscated`）与 `build-manifest.json` |
| `curl http://127.0.0.1:8000/healthz` | 存活探针（database / queue / storage）；详细健康用 `ops:health-report` 或 `/metrics` |
| `curl -H "Authorization: Bearer <token>" http://127.0.0.1:8000/metrics` | Prometheus 运行指标（需 `OPS_METRICS_TOKEN`；`?format=json` 返回 JSON） |

> 当前版本 v1.15.1：多语言限制项修复（行业包业务元数据 `packs/<pack>/i18n/en.json` 与提示词 `prompts/en/*.md` 英文输出、配置注释英文、Laravel 校验/认证/分页规则完整 zh_CN、H5 切换即时生效且中文词典按需加载，主包 193KB→162KB）；上一版 v1.15.0：多语言（英文基础 + zh_CN 翻译、X-Locale/用户语言偏好、H5 与管理端切换）、删除治理与二次确认（业务记录默认软删、admin:data:destroy 硬删，往来/字典/工作日历非超管停用或软删，附件与草稿删除确认）、订单锁单与冻结动作执行（冻结记录 423 写保护）；上一版 v1.14.0：新增 7 个行业包（共 14 包 / 241 表）与全量缺陷修复批次（状态机写保护与审批迁移闭环、附件/审批/LLM/MFA 安全修复、H5 修复与重建、Nginx `/h5` 与 `/apidoc` HTTP 登录、恢复默认权限与 WAL 归档监控、备份/演练可靠性、全新环境测试修复）；上一版 v1.13.0：安全与运维修复批次（安装默认生产配置与数据库运行角色分离、附件记录级授权、LLM SSRF 加固、/apidoc 默认鉴权、租户级通知/行业包幂等、审批并发锁、MFA/登录会话加固、WAL 保留与日志轮转、备份健康检查与自动演练、Prometheus 目标修复、CORS 配置、H5 审批中心与预签名上传修复、构建可复现）；上一版 v1.12.0：强制改密与 `user:reset-password` 运维命令、LLM `base_url` 私网/元数据地址防护与禁用重定向、B17 往来主数据联系方式落库加密、H5 客户端 API 域名可配置（`H5_API_BASE_URL`）与 H5/管理端多项修复、CI 增加 H5 类型检查/测试/构建任务；`install.sh` + `php artisan system:bootstrap` 一键安装与平台初始化保持可用，README 与静态站点同步更新；静态站点仅保留公开产品介绍、功能特性、安装与使用说明。

## 代码注释与质量约定

- **类型与静态检查**：PHP 代码使用严格类型与完整类型声明、PHPDoc 注释；`composer analyse` 运行 PHPStan level 6（larastan，0 错误目标）。
- **风格**：`composer lint` 运行 Laravel Pint 检查；命名、数组短语法与导入顺序与现有代码保持一致。
- **测试**：PHPUnit 12，`tests/Unit` 与 `tests/Feature` 分层；改代码需补对应测试，不修改既有测试来规避失败。
- **注释原则**：只写「为什么」——约束、边界、非显然决策与 `shortcut:` 限制说明；不复述代码。注释里不写密钥、口令、明文版权 URL 或其他敏感信息。
- **发布构建测试**：`tests/Feature/ReleaseObfuscationTest.php` 调用 `scripts/obfuscate-release.php` 输出到临时目录，校验 `build-manifest.json` 字段与混淆后 PHP 无注释残留。

## 代码混淆与发布构建

```bash
php scripts/obfuscate-release.php [output-dir]   # 默认输出 build/obfuscated；--help 查看用法
```

- **只读源码**：脚本只读取源码树，仅写入输出目录；输出目录为源码根目录或非空目录时直接拒绝执行。运行前需安装 Composer 依赖（脚本通过 `vendor/autoload.php` 加载依赖）。
- **复制范围**：`app`、`bootstrap`、`config`、`database`、`packs`、`public`、`resources`、`routes`、`artisan`、`composer.json`（若存在则含 `composer.lock`）、`README.md`、`README.en.md`、`LICENSE`、`NOTICE`；不包含 `tests`、`docs`、`site`、`vendor`、`.env`、`docker` 与构建产物。输出目录不含 `vendor`，部署时另行 `composer install --no-dev`。
- **混淆方式**：对 `app`、`bootstrap`、`config`、`database`、`routes` 下的 PHP 文件用 tokenizer 剥离 `T_COMMENT` / `T_DOC_COMMENT` 并折叠空白，逐个执行 `php -l` 语法校验；其余文件原样复制。
- **构建清单 `build-manifest.json`**：记录 `generated_at`、`php_version`、每个文件的 `source_sha256` / `output_sha256` / `obfuscated`、`obfuscated_php_files` 计数。
- **强度边界**：这是轻量混淆（去注释、去空白），不是强加密或 DRM。需要更强保护时，可在发布流程接入 ionCube Loader、Swoole Compiler 或 YakPro-PO，或直接部署编译产物；本项目开源代码仍适用 Apache-2.0，混淆不改变许可证义务。

## 版权与许可

**Copyright © 2026 erik · <https://erik.xyz> · Apache-2.0**

- **商业授权**：如需商业授权、闭源部署或定制支持，请联系 erik@erik.xyz。

- 本项目代码与文档以 [Apache-2.0](LICENSE) 许可开源。
- 仓库内容（`app/`、`packs/`、`docs/`、`site/`、`tests/` 等）遵循 Apache-2.0（除非文件另有说明）。
- 根目录 [`NOTICE`](NOTICE) 声明项目名称、`Copyright (c) 2026 erik`、<https://erik.xyz> 与 Apache-2.0 许可声明，随发布构建一并复制。
- `composer.json` 的 `homepage` 与 `authors`（erik <erik@erik.xyz>）同步项目归属信息。
- 第三方依赖遵循各自许可证；three.js 许可证见 `site/assets/js/THREE-LICENSE.txt`。

## 文档

- 架构 / 功能 / 请求周期 / 生命周期图：`docs/diagrams/zh/` 与 `docs/diagrams/en/`（上述嵌入式 SVG）
- 运维手册：`docs/ops/backup-restore.md`（备份/PITR/恢复演练）、`docs/ops/partitioning.md`（日志分区与存储巡检）、`docs/ops/feature-switches.md`（业务关停开关）、`docs/ops/observability.md`（健康/指标/告警）、`docs/ops/security.md`（MFA/扫描/审计导出/安全门禁）与 `docs/ops/data-lifecycle.md`（高增长表生命周期）；`docs/ops/runbooks.md`（值班/发布回滚/故障/安全事件）、`docs/ops/performance.md`（k6 压测与容量基线）、`docs/ops/uat.md`（UAT 与上线验收）；监控/告警/仪表盘模板位于 `deploy/monitoring/`
- `docs/industry-packs/02-纺织行业包.md` ~ `docs/industry-packs/07-设计行业包.md`、`docs/industry-packs/08-五金加工制造行业包.md` ~ `docs/industry-packs/14-服装行业包.md`、`docs/industry-packs/01-模具行业包.md`（展示置后）：14 个行业包完整配置
- 开发规划、详细功能设计与开发任务规划（`docs/通用底座-项目规划与功能拆分.md`、`docs/design/`、`docs/开发任务规划.md`）仅保存在仓库中，不发布到静态站点；中英双语静态站点（`site/`）仅展示公开产品介绍、功能特性、一键安装与使用说明，统一在 `main` 分支维护：<https://github.com/erikwang2013/ai-industry>
- 接口文档：应用运行后访问 `/apidoc`（生产环境需开启鉴权或网关拦截）
- 关联仓库：[`../ai-industry-saas`](../ai-industry-saas)（多平台版：钉钉 / 企业微信 / 飞书）
