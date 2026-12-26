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
- **文档与站点**：文档（规划、详细设计、开发任务规划、7 个行业包配置）、代码与中英双语静态站点（`site/`）统一在 `main` 分支维护。
- **状态（v1.3.0，2026-12-26）**：P1 基础平台已收口，P2 核心引擎已落地（后端服务层）；v1.3.0 新增多厂商大模型网关（LLM Gateway）与管理端配置（21 个 Provider、OpenAI 兼容 / Anthropic / Gemini 三协议、管理 API 与 CLI、API Key 加密存储与脱敏审计）。已完成：认证与账号安全（Sanctum 令牌、密码策略与历史、失败锁定、统一错误包络、`/api/v1` 版本化目录）、RBAC/数据范围/字段裁剪/Gate、行业包 DDL 生成与声明式迁移、PackInstaller 预览/安装/激活（advisory lock、B18 幂等、事务与补偿回滚）、B14 配置与 B19 字典、动态表单、状态机 Guard DSL、RecordService 统一写入口、通用审批框架、工作日历、附件服务、多厂商 LLM 网关与管理端配置、API 安全加固（限流、HMAC 签名防重放、报文加解密、租户冻结/终止闸门）、SafeCache 缓存防护；接入 erikwang2013/security-php、encryptable（敏感字段加密）、encryption、apidoc-php（`/apidoc` 接口文档）；代码层 AES-256-GCM 加密版权水印（`App\Support\Copyright`）与发布混淆构建脚本（`scripts/obfuscate-release.php`）。自动化引擎、通知引擎、HTTP API 控制器层（认证之外）、Filament 管理端与 Vue 3 H5、其余行业包、升级/切换/覆盖层按开发任务规划推进。
- **不做**：微服务拆分、消息中间件、原生 App、一期不做小程序与 SSO。

## 架构设计

<img src="docs/diagrams/zh/architecture.svg" alt="AI Industry 总体架构图：客户端、HTTPS/Nginx、Laravel 13 中间件链、领域服务层、LLM 网关与外部模型 API、PostgreSQL 16 与安全平台组件" width="980">

- **客户端与入口**：PC 管理端 Filament（Livewire/Blade + Widgets + ECharts）与移动端 H5/PWA（Vue 3 + TypeScript + Vite）为规划态（图中虚线），统一经 HTTPS / Nginx（TLS 终止、反向代理）进入 Laravel 13（php-fpm）；API 客户端（H5、第三方服务、系统集成）走 `/api/v1`。
- **API v1 中间件链**：RequestId → security-php → AuditContext / DenialAudit → `throttle:api` → `api-signature`（可选）→ `api-encrypt`（可选）→ `auth:sanctum` → `tenant` → RBAC / FieldMasker → Controller V1 → Service 层，详见[请求周期](#请求周期)。
- **模块化单体**：一个代码仓库，按 通用底座 / 行业包定义 / 业务 API / Filament 管理端 / 移动 H5 / 自动化 / Agent / 通知 分层，不拆服务。
- **领域服务层**：单一写入口、单一事务边界、B12 仅追加审计；已落地 Auth V1/RBAC、Pack 引擎（DDL/迁移/安装激活）、Config B14/字典 B19、Form、Flow/Guard DSL、RecordService（B18 幂等/乐观锁/事件）、Approval、Calendar、Attachment、Audit B12、SafeCache、LLM 网关（`App\Domain\Llm`：ProviderCatalog / LlmManager / LlmConfigService）。
- **LLM 网关**：`ProviderCatalog` 内置 21 个 Provider（国际 6 / 国内 13 / 本地与自定义 2），三套协议适配器（OpenAI 兼容 / Anthropic / Gemini），统一 `LlmManager::chat()` / `test()`；租户配置 `llm.default_provider` / `llm.providers` 写入 B14，`api_key` 以 `enc:v1:` AES-256-GCM 密文落库；管理端 `/api/v1/admin/llm/*` 与业务对话 `/api/v1/llm/chat`，外部模型 API 均在数据库事务外经 Laravel HTTP 客户端调用。详见[大模型支持与管理配置](#大模型支持与管理配置llm-gateway)。
- **多租户与行业隔离**：`core` schema 放通用表 B1-B20 与行业包元数据；每租户 `tenant_<id>` schema 放当前行业包业务表；切换/升级归档为只读 `archive_<tenant_id>_<时间戳>` schema。所有物理表统一使用 `erik_` 前缀（`DB_PREFIX=erik_`，如 `core.erik_sys_user`、`core.erik_operation_log`、`tenant_<id>.erik_mold_project`）；manifest 中的 `table_name` 仍写逻辑名，连接前缀与 DDL 自动映射到物理名。
- **存储与异步**：PostgreSQL 16（业务 + B12 + B18 + 领域事件同一事务提交）；附件表单文件（≤20MB）存本地挂载卷，设计/大文件走 [oss](https://github.com/erikwang2013/oss) 或 [MinIO](https://github.com/minio/minio)（S3 兼容，预签名下载、版本可追溯）；Queue Worker / Laravel Schedule 为规划态（虚线），落地后承担定时扫描、通知、Agent 与行业包安装迁移。
- **部署**：Docker Compose（nginx + php-fpm + queue worker + postgres + oss/MinIO），单机 4C8G / 100GB 起步，HTTPS 必须开启（H5 相机扫码依赖安全上下文）。
- **运行态与一致性**：任务锁用数据库锁，不引入 Redis；每个写命令只有一个 PostgreSQL 事务边界（业务表 + B12 审计 + B9 发件箱 + B18 幂等记录 + 队列任务同事务提交），事务内禁止外部网络调用；写接口支持 `Idempotency-Key` 幂等重放，队列与发件箱用租约抢占和过期回收，外部副作用按 at-least-once 处理，长流程失败按补偿清单回滚。
- **安全与平台组件**：erikwang2013/security-php（WAF 与安全响应头）、encryptable（敏感字段加密）、encryption（`App\Support\Copyright` 与 LLM API Key 加密使用）、apidoc-php（`/apidoc`）；`App\Support\Copyright` 以 AES-256-GCM 保存加密版权水印（非注释代码），LLM `api_key` 以 `enc:v1:` 密文存储并只回显掩码，`scripts/obfuscate-release.php` 负责发布构建混淆。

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

<img src="docs/diagrams/zh/features.svg" alt="AI Industry 功能设计图：按域分组的已落地后端能力（含 LLM 网关与管理端配置）与推进中/规划能力" width="980">

**已落地（后端服务层，15 项）**：认证与账号安全；RBAC / 数据范围 / 字段裁剪 / Gate；行业包引擎；B14 配置 / B19 字典；动态表单；状态机 / Guard DSL；RecordService 统一写入口；通用审批；工作日历；附件服务；LLM 网关与多厂商接入；管理端配置（URL / Key / 模型 / 测试 / 对话）；API 安全加固；SafeCache 缓存防护；平台安全组件与版权保护（security-php、encryptable、encryption、apidoc-php、`App\Support\Copyright`、`scripts/obfuscate-release.php`）。

**推进中 / 规划（7 项）**：自动化引擎；通知引擎 / 消息中心；业务 HTTP API 控制器层（认证之外的 `/api/v1` 资源接口）；Filament + Vue 3 H5；升级 / 切换 / 覆盖层（P4）；其余 6 个行业包（P5）；Agent / 看板 / 问答（P3，LLM Provider 网关已先行落地）。

## 请求周期

<img src="docs/diagrams/zh/request-lifecycle.svg" alt="AI Industry 请求周期图：从客户端到统一响应包络的中间件顺序、LLM 业务/管理分支、错误路径与单一事务边界" width="980">

### 中间件顺序

1. **全局前置**：`RequestId`（校验或生成 `X-Request-Id` 并在响应头回写，含异常响应）→ `security-php` 的 `SecurityMiddleware`（WAF 与安全响应头，先于路由与认证，阻断请求不触达数据库）。
2. **全局后置**：`AuditContextMiddleware`（审计上下文：IP / 终端 / 来源）→ `DenialAuditMiddleware`（401/403/423 拒绝写入 B12 审计）。
3. **`/api/v1` 路由组**（`routes/api.php`）：`throttle:api` → `api-signature` → `api-encrypt`，再按优先级插入 `auth:sanctum` → `AuditIdentityMiddleware` → 绑定与授权（`SubstituteBindings` → `Authorize`）。优先级在 `bootstrap/app.php` 定义：限流早于签名，签名早于报文加解密，认证排在加解密之后，`AuditIdentityMiddleware` 紧随认证。
4. **登录路由**：`POST /api/v1/auth/login` 额外叠加 `throttle:login` 与 `throttle:login-ip`，不挂 `auth:sanctum` 与 `tenant`（登录请求内按 `tenant_code` 解析租户）。
5. **认证路由**：`POST /api/v1/auth/logout`、`POST /api/v1/auth/logout-all`、`GET /api/v1/me`、`PUT /api/v1/me/password` 挂 `auth:sanctum` + `tenant`；LLM 路由同挂 `auth:sanctum` + `tenant`：`GET /api/v1/admin/llm/providers`、`GET/PUT /api/v1/admin/llm/config`、`POST /api/v1/admin/llm/test`（`admin:config:read` / `admin:config:llm`）与 `POST /api/v1/llm/chat`（`ai.ask`），外部 LLM API 调用在事务外发起；`tenant` 解析 active 绑定（`tenant_<id>` / `pack_id` / `pack_version`），终止租户返回 403 `TENANT_TERMINATED`，缺失返回 403 `TENANT_NOT_FOUND`，冻结租户的写方法（POST/PUT/PATCH/DELETE，`/api/v1/auth/*` 豁免）返回 423 `TENANT_FROZEN`。
6. **业务处理**：RBAC / FieldMasker 判定权限与数据范围 → Controller V1 校验（422）→ Service 层在单一 PostgreSQL 事务内落库（业务表 + B12 审计 + B18 幂等 + 领域事件）。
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
| 403 | `TENANT_TERMINATED` / `TENANT_NOT_FOUND` | 租户已终止 / 租户不存在 |
| 423 | `TENANT_FROZEN` | 冻结租户发起写操作（`/api/v1/auth/*` 豁免） |
| 403 | `FORBIDDEN` | RBAC / 数据范围越权（同时写入拒绝审计） |
| 422 | `VALIDATION_FAILED` | 请求校验失败，`errors` 给出字段明细 |
| 401 / 422 / 423 | `INVALID_CREDENTIALS` / `PASSWORD_POLICY_VIOLATION` / `PASSWORD_REUSED` / `INVALID_OLD_PASSWORD` / `ACCOUNT_LOCKED` / `TENANT_INACTIVE` 等 | 认证与账号安全业务错误（`AuthException` 统一渲染） |

### 统一响应 envelope

- 成功：`{"code": 0, "message": "ok", "data": ..., "request_id": "..."}`
- 失败：`{"code": "ERROR_CODE", "message": "...", "errors": {...}, "request_id": "..."}`（`errors` 仅校验类错误出现）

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
- **审计与校验**：保存经 `ConfigService` 写 B12 `config.set`（前后值 JSON 不含明文 Key 与 `enc:v1:` 密文）；`llm.chat` / `llm.test` 记录 Provider、协议、模型、耗时与用量（用量以 `prompt` / `completion` / `total` 中性键记录，避免脱敏规则误伤 `token`）；`ConfigValidator` 将 `llm.*` 路由至 `LlmConfigValidator`（Provider ID、URL 仅 http(s) 且 ≤255、model ≤128、api_key ≤4096）。
- **CLI**：`php artisan llm:providers [--json]`；`php artisan llm:configure --tenant=<id|code> --provider=<id> [--base-url=] [--api-key=] [--model=] [--protocol=] [--default] [--disable] [--json]`；`php artisan llm:test --tenant=<id|code> [--provider=<id>]`。

### 环境变量回退

`config/llm.php`：`LLM_TIMEOUT_SECONDS`（默认 `30`，限制 1-120）、`LLM_MAX_TOKENS`（默认 `1024`，限制 1-32768），以及 `LLM_PROVIDER`、`LLM_PROTOCOL`（默认 `openai`）、`LLM_BASE_URL`、`LLM_API_KEY`、`LLM_MODEL`。解析优先级：请求/CLI 显式 `provider` > 租户 B14 `llm.default_provider` > 环境变量回退（仅在租户未设置默认 Provider 且显式 Provider 与回退 ID 一致时生效，需 `LLM_PROVIDER` + `LLM_BASE_URL` + `LLM_MODEL`）。指定 Provider 未配置 / 已禁用 / 缺 Key 返回 422 `LLM_PROVIDER_NOT_CONFIGURED` / `LLM_PROVIDER_DISABLED` / `LLM_API_KEY_MISSING`；无可用配置返回 422 `LLM_NOT_CONFIGURED`。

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

<img src="docs/diagrams/zh/lifecycle.svg" alt="AI Industry 生命周期图：行业包/租户绑定生命周期、业务记录生命周期、LLM 配置生命周期与 P0-P6 交付阶段带" width="980">

### 行业包 / 租户绑定生命周期

`provisioning`（租户创建、待选行业包；后台选行业向导 P4 规划）→ `preview`（安装预览：DDL / 资源 / 冲突；`PackInstaller::preview` 已实现）→ `installing`（单一事务安装、advisory lock、B18 幂等、补偿回滚；`install` 已实现）→ `active`（激活绑定、业务可读写、`tenant_<id>` 生效；`activate` 已实现）→ `frozen`（只读、写操作返回 423，作为升级/受控切换前置状态；P4 规划，冻结写闸门已实现）→ `archived`（`archive_<tenant>_<ts>` 只读、`archive_reader` 只读查询；SchemaManager 归档只读已实现）→ `retention cleanup`（留存期满、审批清理与删除证明 B16；P4 规划）。

### 业务记录生命周期

`create`（校验 + RBAC/FieldMasker，`version = 1`，B12 审计、领域事件，B18 `Idempotency-Key`）→ `update / transition`（update 校验乐观锁 `version`；transition 由状态机 Guard DSL 求值，可带审批闸门与领域事件；冲突或非法转移回滚事务）→ `softDelete`（`record_status` 标记逻辑删除，B12 审计与 B18 幂等键，记录仍可审计查询）→ 归档 / 只读（冻结或归档后只读，`archive_reader` 只读查询；留存期满清理 P4 规划）。以上写路径均由 `RecordService` 落地，SchemaManager 已支持归档只读。

**贯穿约束**：B12 审计仅追加（写操作 + 拒绝）；B18 幂等键重放首次结果；领域事件随事务提交；乐观锁防并发覆盖。

### LLM 配置生命周期

`configure`（管理端 PUT 或 CLI 写入 `base_url` / `api_key` / `model` / `protocol`）→ `encrypt & store`（`api_key` 经 AES-256-GCM 加密为 `enc:v1:` 密文写入 B14 `llm.providers`，B12 记录不含密钥的配置审计）→ `test`（`POST /api/v1/admin/llm/test` 或 `llm:test` 发送最小探测）→ `chat`（`POST /api/v1/llm/chat` 按显式 Provider > 租户默认 > 环境回退解析配置并调用外部 LLM API）→ `audit`（`llm.chat` / `llm.test` 记录 Provider、协议、模型、耗时与用量，不落密钥与对话正文）。

### 交付阶段 P0 → P6

| 阶段 | 状态 |
|------|------|
| P0 口径 / 安全基线 | 已收口 |
| P1 基础平台 | 已收口 |
| P2 核心引擎 | 已落地（后端服务层） |
| P3 Agent / 看板 / 问答 | 推进中 / 规划（LLM Provider 网关与管理端配置已落地） |
| P4 选行业初始化 / 切换 / 覆盖层 | 推进中 / 规划（preview/install/activate 与归档只读已实现） |
| P5 其余 6 个行业包 | 规划（P1-PACK-01 MOLD 草案已校验） |
| P6 联调 / 试运行 / 验收 | 规划 |

## 首批行业包

| 编号 | 行业包 | 包标识 | 主对象（主线键） | 文档 |
|------|--------|--------|------------------|------|
| 01 | 模具 | MOLD | 模号（mold_no） | [`docs/industry-packs/01-模具行业包.md`](docs/industry-packs/01-模具行业包.md) |
| 02 | 纺织 | TEXT | 布号/订单号（fabric_no/order_no） | [`docs/industry-packs/02-纺织行业包.md`](docs/industry-packs/02-纺织行业包.md) |
| 03 | 3C | CONS | 工单号（work_order_no） | [`docs/industry-packs/03-3C行业包.md`](docs/industry-packs/03-3C行业包.md) |
| 04 | 充电器 | CHGR | 批次号（batch_no）/订单号 | [`docs/industry-packs/04-充电器行业包.md`](docs/industry-packs/04-充电器行业包.md) |
| 05 | 照明灯具 | LIGHT | 订单号（order_no）/产品型号 | [`docs/industry-packs/05-照明灯具行业包.md`](docs/industry-packs/05-照明灯具行业包.md) |
| 06 | 家具 | FURN | 订单号（order_no） | [`docs/industry-packs/06-家具行业包.md`](docs/industry-packs/06-家具行业包.md) |
| 07 | 设计 | DSGN | 项目号（project_no） | [`docs/industry-packs/07-设计行业包.md`](docs/industry-packs/07-设计行业包.md) |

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
| 看板 | Filament Widgets + ECharts 动态看板查询 |
| 数据治理与安全 | 附件与设计文件保护（鉴权下载/水印/审计）、数据分级与脱敏、留存与销毁、备份恢复、主机与数据库加固、LLM 数据最小化、提示词注入防护 |
| 接口安全与缓存防护 | 命名限流（`api` / `login` / `login-ip`，429 + `Retry-After`）、HMAC-SHA256 签名与 nonce 防重放、请求/响应报文加解密、租户冻结/终止闸门；SafeCache 防击穿（互斥锁 + 双重检查 + 过期回退）、防穿透（负缓存）、防雪崩（TTL 抖动 + 过期副本） |
| 移动端 H5/PWA | 元数据驱动动态表单/任务卡、我的待办、站内消息中心、扫码、拍照上传、补录、个人中心与账号安全 |

### 开发加固与安全

- **限流**：`RateLimitServiceProvider` 注册 `api`（按主体 + 路由：已认证按 `user:<id>`，匿名按 `ip:<ip>`，默认 120 次/分）、`login`（按 IP + 用户名 + `tenant_code`，默认 10 次/分）、`login_ip`（按来源 IP，默认 30 次/分）；越限统一返回 429 `RATE_LIMITED` 并透传 `Retry-After`。
- **接口签名与防重放**：`ApiSignatureMiddleware` / `config/api_security.php`，默认关闭；开启后 HMAC-SHA256 覆盖方法、URI、时间戳、nonce 与请求体哈希；secret 少于 16 字符时 fail-closed（500 `SIGNATURE_MISCONFIGURED`）；nonce 在 HMAC 校验通过后写入缓存，重放返回 409 `REPLAY_DETECTED`。
- **报文加解密**：`ApiPayloadCipher` + `ApiPayloadEncryptionMiddleware`，默认关闭；请求体密文 base64 解密后替换 request 输入，响应密文 base64 输出并带 `X-Payload-Encrypted: 1`；异常响应（含签名错误）同样走 `maybeEncryptResponse`，配置错误 fail-closed。
- **租户闸门与拒绝审计**：终止/缺失租户 403，冻结租户写操作 423（`/api/v1/auth/*` 豁免）；401/403/423 拒绝由 `DenialAuditMiddleware` 写入 B12。
- **缓存防护 SafeCache**：`SafeCache::remember($key, $loader, $options)` 封装 Cache Aside；每键互斥锁（`lock_prefix + key`）+ 双重检查；锁等待超时先复查主缓存，再回退过期副本，否则 `fail_open=true` 直算或抛出 `CacheLockTimeoutException`；空值负缓存（默认 30 秒）；TTL 抖动（默认 60 秒）与过期副本（默认 300 秒）；锁 10 秒、等待 3 秒；支持 `ttl/jitter/negative_ttl/stale_ttl/lock_seconds/lock_wait_seconds/store/fail_open` 选项，配置见 `config/cache_safe.php`。
- **敏感数据与接口文档**：encryptable 加密 `SysUser.mobile/email`、`SysTenant.contact_phone/contact_email`（列加宽迁移 + `ENCRYPTION_KEY`）；security-php 安全响应头；apidoc-php 挂在 `/apidoc`，生产必须开启鉴权或网关拦截。
- **LLM 密钥保护**：`llm.providers` 中的 `api_key` 以 AES-256-GCM（`enc:v1:`，密钥由 `APP_KEY` 派生）加密落库；API 仅回显 `api_key_masked`（`****` + 末 4 位）；错误信息中的 Key 脱敏为 `[REDACTED]`；B12 配置审计与 `llm.chat` / `llm.test` 运行日志均不含明文 Key、密文或对话正文；权限收口为 `admin:config:*`（配置/测试）与 `ai.ask`（对话）。
- **版权保护**：`App\Support\Copyright` 代码层 AES-256-GCM 加密水印（非注释）与 `scripts/obfuscate-release.php` 发布构建混淆，详见[版权与许可](#版权与许可)与[代码混淆与发布构建](#代码混淆与发布构建)。
- **供应链**：`composer audit --no-dev` 纳入 CI 与本地检查。

### 当前实现进度（v1.3.0）

**已落地的后端服务**
- 认证与账号安全：登录/改密/登出/登出全部、Sanctum 8 小时令牌、密码策略（≥10 位且 3/4 类字符）与最近 3 次历史、连续失败 5 次锁定 30 分钟、B12 审计、统一错误 envelope。
- 权限：RBAC（角色原型默认权限 + 显式配置并集）、DataScope（all/self/owner_or_org/org_tree/dynamic）、FieldMasker 字段掩码、Laravel Gate 集成与越权审计。
- 行业包引擎：`pack:validate` / `pack:publish`、字段类型映射、确定性 DDL 生成、声明式迁移执行、`PackInstaller::preview/install/activate`（advisory lock、B18 幂等键、事务与补偿回滚、资产/定义/角色/字典/编码规则写入）。
- 通用底座：B14 `ConfigService`（tenant/pack 作用域、版本与生效时间、审计）与 B19 `DictionaryService`（引用与来源保护）。
- 流程引擎：动态表单 schema/校验/条件可见/动作注册、状态机与 Guard DSL（乐观锁、审批闸门、领域事件）、`RecordService` 统一写入口（单事务边界、B18 幂等重放、审计）、通用审批框架（路由、审批/驳回/转交/撤回、超时提醒）、工作日历与阈值服务、附件服务（白名单/大小/张数、预签名、短时下载、逻辑删除）。
- 大模型网关：`ProviderCatalog`（21 个 Provider：国际 6 / 国内 13 / 本地与自定义 2）、`OpenAiCompatibleClient` / `AnthropicClient` / `GeminiClient` 三协议适配、`LlmManager::chat()` / `test()` 统一调用与错误归一化；`LlmConfigService`（B14 `llm.default_provider` / `llm.providers`、AES-256-GCM `enc:v1:` Key 加密与掩码、`LlmConfigValidator`）；管理端 API（providers / config / test）与 `POST /api/v1/llm/chat`（`admin:config:*` / `ai.ask`，越权 403 审计）；CLI `llm:providers` / `llm:configure` / `llm:test`；环境变量回退（`config/llm.php`）。
- API 安全加固：命名限流（`api` / `login` / `login-ip`）、HMAC-SHA256 接口签名与 nonce 防重放（默认关闭）、报文加解密（默认关闭，支持 AES-256-GCM / AES-256-CBC-HMAC / SM4-CBC / ZUC-128 / sodium-xchacha20）、租户终止/冻结/缺失闸门（403/423）与拒绝审计、异常响应统一补 `request_id` 并按加密请求加密。
- 缓存防护：`SafeCache`（互斥锁 + 双重检查 + 过期回退、负缓存、TTL 抖动、过期副本、可配置选项）。
- 平台增强：security-php 安全中间件与安全响应头、encryptable 敏感字段加密（`SysUser.mobile/email`、`SysTenant.contact_phone/contact_email` 及列加宽迁移）、apidoc-php 接口文档（`/apidoc`）；API 版本化目录（`routes/api/v1.php`、`app/Http/Controllers/Api/V1`、`app/Domain/Auth/V1`）；`App\Support\Copyright` 加密版权水印与 `scripts/obfuscate-release.php` 发布混淆构建；根目录 `NOTICE` 与 `composer.json` homepage/authors 元数据。

**推进中**：自动化引擎、通知引擎与消息中心、业务 HTTP API 控制器层（认证之外）、Filament 管理端与 Vue 3 H5、升级/受控切换/覆盖层（P4）、其余 6 个行业包（P5）。

**质量门禁**：493 项自动化测试（10451 断言）、PHPStan level 6（0 错误）、Pint、CI 依赖审计。

## 项目目录

```
ai-industry/
├── app/
│   ├── Console/Commands/        # pack:validate / pack:publish / llm:providers / llm:configure / llm:test
│   ├── Domain/                  # 领域服务层（模块化单体核心）
│   │   ├── Api/                 # ApiPayloadCipher 报文加解密
│   │   ├── Approval/            # 通用审批框架（路由/审批/转交/撤回/超时）
│   │   ├── Attachment/          # 附件服务（白名单/预签名/短时下载/逻辑删除）
│   │   ├── Audit/               # 审计上下文、OperationLogger、脱敏
│   │   ├── Auth/                # V1 认证（登录/改密/登出）与 RBAC/DataScope/FieldMasker/Gate
│   │   ├── Cache/               # SafeCache 缓存防护（防击穿/穿透/雪崩）
│   │   ├── Calendar/            # 工作日历与超时阈值服务
│   │   ├── Config/              # B14 ConfigService、B19 DictionaryService 与 LlmConfigValidator
│   │   ├── Flow/                # 状态机、Guard DSL、领域事件
│   │   ├── Form/                # 动态表单 schema/校验/条件可见/动作
│   │   ├── Llm/                 # 多厂商 LLM 网关（ProviderCatalog / LlmManager / LlmConfigService / 协议客户端）
│   │   ├── Meta/                # 元模型（字段类型映射、表单 schema）
│   │   ├── Pack/                # 行业包校验/DDL 生成/迁移/PackInstaller
│   │   ├── Record/              # RecordService 统一写入口（B18 幂等/乐观锁）
│   │   ├── Storage/             # 对象存储适配（oss / MinIO）
│   │   └── Tenancy/             # 租户上下文、TenantContextMiddleware、SchemaManager、EntityRegistry
│   ├── Http/
│   │   ├── Controllers/Api/V1/  # /api/v1 认证（AuthController）与 LLM 管理/对话控制器（Llm/）
│   │   ├── Middleware/          # RequestId、签名、报文加解密、审计、租户等中间件
│   │   ├── Requests/Api/V1/     # 表单请求校验（含 Llm/*）
│   │   └── Responses/           # ApiResponse 统一响应 envelope
│   ├── Models/                  # B1-B20 通用表与平台 Eloquent 模型
│   ├── Providers/               # App / Authorization / RateLimit 服务提供者
│   └── Support/Copyright.php    # AES-256-GCM 加密版权水印（非注释代码）
├── bootstrap/                   # 应用引导：中间件优先级/别名、异常渲染、服务提供者
├── config/                      # api_security、rate_limit、cache_safe、security、apidoc、audit、pack、rbac、database、encryptable、llm 等
├── database/migrations/         # core schema B1-B20（erik_ 前缀）、Sanctum、密码历史、加密列加宽、operation_log 分区
├── docs/
│   ├── design/                  # 00-04 详细功能设计
│   ├── industry-packs/          # 01-07 行业包完整配置
│   ├── pet/                     # 小业（Xiaoye）中英文图集
│   ├── diagrams/                # README 架构/功能/请求周期/生命周期 SVG（zh / en）
│   ├── 开发任务规划.md
│   └── 通用底座-项目规划与功能拆分.md
├── packs/mold/                  # 模具行业包声明式定义（manifest/entities/states/...）
├── public/                      # Web 入口（index.php 等）
├── resources/                   # 视图与前端资源占位
├── routes/
│   ├── api.php                  # /api 分组：throttle:api + api-signature + api-encrypt + v1 前缀
│   ├── api/v1.php               # /api/v1 登录、认证与 LLM 管理/对话路由（auth:sanctum + tenant）
│   ├── console.php              # 定时任务 / 控制台路由
│   └── web.php                  # Web 路由
├── scripts/obfuscate-release.php # 发布构建：复制运行时文件、去注释/空白、php -l、build-manifest.json
├── site/                        # 中英双语静态站点（features/releases/install/usage 等）
├── tests/                       # Unit + Feature（PHPUnit 12）
├── docker/                      # Dockerfile、nginx、php、worker、scheduler、oss 配置
├── docker-compose.yml           # nginx + app + worker + scheduler + postgres + oss
├── composer.json / composer.lock
├── phpstan.neon / phpunit.xml
├── NOTICE / LICENSE / README.md / README.en.md
└── .env.example
```

## 项目宠物 · 小业（Xiaoye）

<img src="docs/pet/zh/xiaoye-onduty.svg" width="150" alt="小业（Xiaoye）值守形态">

**小业（Xiaoye）** 是 AI Industry 的项目宠物，一只在蜂巢里值班的小蜜蜂：通用底座是巢，行业包是蜂房，七个行业流程围着同一个中心转。五种状态跟着平台场景切换，十二种表情跟着你点；在[项目站点](https://package.erik.xyz/ai-industry/)里它还担任首屏主角、404 页的巡检员，以及「只有宠物图片、没有文字」的返回顶部按钮。中英文各有一套独立图集（`docs/pet/zh/` 与 `docs/pet/en/`）。

| 值守 `(⌐■_■)` | 选型 `(・_・)?` | 巡检 `(⊙_⊙)` | 迁移 `(￣▽￣)ノ` | 警觉 `(>_<)!` |
|---|---|---|---|---|
| <img src="docs/pet/zh/xiaoye-onduty.svg" width="80" alt="值守"> | <img src="docs/pet/zh/xiaoye-selecting.svg" width="80" alt="选型"> | <img src="docs/pet/zh/xiaoye-inspecting.svg" width="80" alt="巡检"> | <img src="docs/pet/zh/xiaoye-migrating.svg" width="80" alt="迁移"> | <img src="docs/pet/zh/xiaoye-alarmed.svg" width="80" alt="警觉"> |
| 平台待命，底座与包绑定一致 | 后台选行业，预览后套用 | 核对租户 schema、权限与审计 | 受控切换，旧 schema 归档只读 | 拦截非法迁移与越权写回 |

十二种表情：笑、欢乐、哭、沮丧、惊恐、愤怒、撒娇、卖萌、讨好、敲打、捂脸、吐舌头（`docs/pet/zh/expressions/`）。

## 适用行业

首批覆盖 7 个行业包，每个行业包可独立启用：

1. **模具**：注塑/压铸/冲压/吹塑等模具制造，模号主线，设计-采购-加工-外发-交付全流程
2. **纺织**：织造/印染/后整理，布号/订单主线，打样-采购-织造-印染-验布-出货
3. **3C**：消费电子/配件/智能硬件制造，工单主线，NPI-BOM-采购-IQC-SMT/组装-测试-出货-ECN/追溯
4. **充电器**：电源适配器/充电器/快充/无线充，批次主线，规格评审-采购-IQC-组装-老化安规-出货-认证追溯
5. **照明灯具**：LED 灯具/商业/户外/家居照明，订单主线，设计选型-采购-组装-老化光电测试-出货-工程安装
6. **家具**：定制/板式/实木/软体家具，订单主线，量尺-拆单-开料封边打孔-涂装组装-包装-配送安装
7. **设计**：品牌/平面/工业/空间/UI 设计服务，项目主线，商机提案-合同-立项-设计评审-交付验收-回款

后续可按行业包规范扩展更多行业（如五金、包装、医疗器械、服装等）。

## 安装与使用

### 环境要求

- PHP 8.5（启用 `pdo_pgsql`）与 Composer
- PostgreSQL 16
- Docker Engine + Compose v2（推荐）
- 对象存储：[oss](https://github.com/erikwang2013/oss) 或 [MinIO](https://github.com/minio/minio)（S3 兼容）

### Docker Compose 启动（推荐）

1. 准备环境变量（`.env` 不要提交）：

```bash
cp .env.example .env
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
sed -i "s|^ENCRYPTION_KEY=.*|ENCRYPTION_KEY=base64:$(openssl rand -base64 32)|" .env
# 在 .env 中填写 OSS_ACCESS_KEY_ID、OSS_SECRET_ACCESS_KEY
```

2. 构建并启动 nginx、app、worker、scheduler、postgres 与 oss：

```bash
docker compose up -d --build
curl -fsS http://127.0.0.1:8000/healthz
```

首次构建会编译 oss（约 10 分钟）。启动后按 [docker/README.md](docker/README.md) 初始化 oss 管理员密码、S3 密钥与 bucket；改用 MinIO 时设置 `OBJECT_STORAGE_DISK=minio` 与 `MINIO_*` 即可，无需改动代码。容器内命令通过 `docker compose exec app php artisan ...` 执行。

### 本地运行

```bash
composer install
cp .env.example .env
php artisan key:generate
# 生成敏感字段加密密钥（32 字节，AES-256-GCM）
sed -i "s|^ENCRYPTION_KEY=.*|ENCRYPTION_KEY=base64:$(openssl rand -base64 32)|" .env
# 按 .env 准备 PostgreSQL 数据库（默认 ai_industry / ai_industry）
php artisan migrate --force
php artisan serve --host=127.0.0.1 --port=8000
curl -fsS http://127.0.0.1:8000/healthz
```

本地可另开终端运行 `php artisan queue:work` 与 `php artisan schedule:work`。接口文档默认挂在 `/apidoc`；认证接口位于 `/api/v1/auth/*` 与 `/api/v1/me`。

### 环境变量与安全配置（API 加固 / 缓存防护 / LLM）

以下变量在 `.env.example` 中均有模板，限流与缓存防护默认启用，接口签名与报文加密默认关闭；LLM 配置优先读写租户 B14，环境变量仅作回退。

| 变量 | 默认值 | 说明 |
|------|--------|------|
| `DB_PREFIX` | `erik_` | 数据库物理表前缀（`core.erik_*`、`tenant_<id>.erik_*`）；manifest `table_name` 保持逻辑名，Laravel 连接/DDL 自动加前缀；已有旧库升级执行 `php artisan migrate --force`（预检重命名 `core.erik_migrations`，迁移批量重命名旧表） |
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
| `LLM_TIMEOUT_SECONDS` | `30` | LLM 请求默认超时（秒），限制 1-120 |
| `LLM_MAX_TOKENS` | `1024` | LLM 默认最大输出 token，限制 1-32768 |
| `LLM_PROVIDER` | 空 | 环境回退 Provider ID；留空关闭回退（租户未配置默认 Provider 时生效） |
| `LLM_PROTOCOL` | `openai` | 回退协议：`openai` / `anthropic` / `gemini` |
| `LLM_BASE_URL` / `LLM_MODEL` / `LLM_API_KEY` | 空 | 回退 Provider 的地址、模型与 Key（`LLM_BASE_URL` 与 `LLM_MODEL` 必填；Key 明文放 `.env`，勿提交） |

**生产开启签名 / 加解密注意事项**

- 必须全程 HTTPS：签名与报文加密不替代 TLS，只做接口级完整性与机密性加固；客户端与服务端需同步密钥、请求头与加密开关约定。
- `API_SIGNATURE_SECRET` 至少 16 字符（建议 32 字节以上随机值）；`API_PAYLOAD_KEY` 必须解析为 32 字节；配置错误一律 fail-closed（500），不会降级放行。`API_PAYLOAD_KEY` 与 `ENCRYPTION_KEY` 相互独立，均不可随意更换。
- nonce 防重放依赖缓存 `Cache::add`：多节点/多实例必须共享同一缓存存储（当前默认 `CACHE_STORE=database`，或统一改用共享存储）并保持节点时钟同步；建议 nonce TTL 不小于时间戳容忍窗口（默认 600 ≥ 300）。
- SafeCache 的互斥锁依赖实现了 `LockProvider` 的缓存存储（array / file / database / redis）；多节点部署需共享 store 与锁前缀，并统一配置 `CACHE_SAFE_*`。锁等待超时默认回退过期副本，无副本且 `fail_open=true` 时直算，接受短时击穿风险。
- `/apidoc` 生产保护：设置 `APIDOC_AUTH_ENABLE=true` 并使用强 `APIDOC_PASSWORD` 与 `APIDOC_SECRET_KEY`（或在网关拦截 `/apidoc`），禁止匿名暴露在生产公网。
- 敏感字段加密依赖 `ENCRYPTION_KEY`（32 字节，`base64:` 前缀）；限流、签名、加解密、LLM 与缓存防护的 `.env` 变量请参考 `.env.example`，不要提交真实密钥。
- LLM 租户级 `api_key` 依赖 `APP_KEY` 派生密钥加密（`enc:v1:`）：更换 `APP_KEY` 会使已存 Key 无法解密并报 500 `LLM_CONFIG_INVALID`，需在轮换前通过管理端/CLI 重新录入 Key；生产建议使用管理端或 CLI 保存 Key 而非 `.env` 回退，环境变量回退仅用于本地/演示。

### 常用命令

| 命令 | 说明 |
|------|------|
| `php artisan pack:validate MOLD` | 校验行业包清单与引用文件 |
| `php artisan pack:list [--status=published] [--json]` | 列出行业包目录（排序将 MOLD 置于最后） |
| `php artisan pack:health --tenant=<id\|code> [--json]` | 检查租户已安装行业包的 schema/表/索引/定义健康状态 |
| `php scripts/ops/backup.sh` / `php scripts/ops/backup-verify.sh` / `php scripts/ops/restore-drill.sh` | 加密备份、校验与恢复演练（配置见 `.env.example` 与 `docs/ops/backup-restore.md`） |
| `php artisan maintenance:partitions --ensure --months=2` | 幂等创建 `core.erik_operation_log` 未来月份分区 |
| `php artisan maintenance:storage-report --json` | 输出 Top 大表、索引体积与阈值告警 |
| `php artisan pack:publish MOLD --pack-version=1.0.0` | 校验通过后发布行业包到 `core.erik_pack_registry` |
| `php artisan llm:providers [--json]` | 列出内置 LLM Provider 目录、协议与示例模型 |
| `php artisan llm:configure --tenant=<id\|code> --provider=<id> [--base-url=] [--api-key=] [--model=] [--protocol=] [--default] [--disable] [--json]` | 配置租户 LLM Provider（Key 加密存储、不打印；省略 `--api-key` 保留旧 Key） |
| `php artisan llm:test --tenant=<id\|code> [--provider=<id>]` | 对已配置 Provider 发送最小探测并输出结果 |
| `php artisan test` | 运行测试套件（与 `composer test` 等价） |
| `php artisan route:list` | 查看已注册路由（含 `/api/v1` 认证与 `/apidoc`） |
| `composer analyse` / `composer lint` | PHPStan 静态分析与 Pint 代码风格检查 |
| `composer validate` | 校验 `composer.json` 与 `composer.lock` 一致性 |
| `php scripts/obfuscate-release.php [output-dir]` | 生成发布构建目录（默认 `build/obfuscated`）与 `build-manifest.json` |
| `curl http://127.0.0.1:8000/healthz` | 健康检查（database / queue / storage） |

> 当前版本 v1.3.0：P1 基础平台收口、P2 核心引擎落地（后端服务层），新增多厂商 LLM 网关与管理端配置；自动化/通知引擎、HTTP API 控制器层、Filament 管理端与 Vue 3 H5 前端按开发任务规划继续推进。

## 代码注释与质量约定

- **类型与静态检查**：PHP 代码使用严格类型与完整类型声明、PHPDoc 注释；`composer analyse` 运行 PHPStan level 6（larastan，0 错误目标）。
- **风格**：`composer lint` 运行 Laravel Pint 检查；命名、数组短语法与导入顺序与现有代码保持一致。
- **测试**：PHPUnit 12，`tests/Unit` 与 `tests/Feature` 分层；改代码需补对应测试，不修改既有测试来规避失败。
- **注释原则**：只写「为什么」——约束、边界、非显然决策与 `shortcut:` 限制说明；不复述代码。注释里不写密钥、口令、明文版权 URL 或其他敏感信息。
- **不写版权注释头**：任何 PHP 文件都不添加版权注释头；版权水印放在代码层（`App\Support\Copyright`），不放在注释里，避免被简单注释剥离或通过 grep 明文获取。
- **`App\Support\Copyright` 设计**：使用 erikwang2013/encryption 的 AES-256-GCM（密钥由固定上下文经 SHA-256 派生）解密常量密文 `SEALED_URL`；`url()` 返回明文版权地址，`watermark()` 返回 `ai-industry-copyright:` + URL 的 SHA-256 前 16 位十六进制，`sealed()` 返回密文，`verify($candidate)` 以 `hash_equals` 常量时间比对。源码与注释中不出现明文 URL 与 `Copyright (c)` 标记；`tests/Unit/CopyrightTest.php` 验证解码结果、水印格式、常量时间校验与源码无明文 URL。
- **发布构建测试**：`tests/Feature/ReleaseObfuscationTest.php` 调用 `scripts/obfuscate-release.php` 输出到临时目录，校验 `build-manifest.json` 字段与混淆后 PHP 无注释残留。

## 代码混淆与发布构建

```bash
php scripts/obfuscate-release.php [output-dir]   # 默认输出 build/obfuscated；--help 查看用法
```

- **只读源码**：脚本只读取源码树，仅写入输出目录；输出目录为源码根目录或非空目录时直接拒绝执行。运行前需安装 Composer 依赖（脚本通过 `vendor/autoload.php` 加载 `App\Support\Copyright`）。
- **复制范围**：`app`、`bootstrap`、`config`、`database`、`public`、`resources`、`routes`、`artisan`、`composer.json`、`composer.lock`、`README.md`、`README.en.md`、`LICENSE`、`NOTICE`；不包含 `tests`、`docs`、`site`、`vendor`、`.env`、`docker` 与构建产物。输出目录不含 `vendor`，部署时另行 `composer install --no-dev`。
- **混淆方式**：对 `app`、`bootstrap`、`config`、`database`、`routes` 下的 PHP 文件用 tokenizer 剥离 `T_COMMENT` / `T_DOC_COMMENT` 并折叠空白，逐个执行 `php -l` 语法校验；其余文件原样复制。
- **构建清单 `build-manifest.json`**：记录 `generated_at`、`php_version`、每个文件的 `source_sha256` / `output_sha256` / `obfuscated`、`obfuscated_php_files` 计数，以及 `watermark`、`sealed_copyright`、`copyright_sha256`（`App\Support\Copyright` 生成，不含明文 URL）。
- **强度边界**：这是轻量混淆（去注释、去空白），不是强加密或 DRM。需要更强保护时，可在发布流程接入 ionCube Loader、Swoole Compiler 或 YakPro-PO，或直接部署编译产物；本项目开源代码仍适用 Apache-2.0，混淆不改变许可证义务。
- **版权不在注释里**：混淆会剥离注释，因此版权信息只由 `App\Support\Copyright` 代码层密文与 `build-manifest.json` 携带，并由 `CopyrightTest` / `ReleaseObfuscationTest` 保障。

## 版权与许可

**Copyright © 2026 erik · <https://erik.xyz> · Apache-2.0**

- 本项目代码与文档以 [Apache-2.0](LICENSE) 许可开源。
- 仓库内容（`app/`、`packs/`、`docs/`、`site/`、`tests/` 等）遵循 Apache-2.0（除非文件另有说明）。
- 根目录 [`NOTICE`](NOTICE) 声明项目名称、`Copyright (c) 2026 erik`、<https://erik.xyz> 与 Apache-2.0 许可声明，随发布构建一并复制。
- `composer.json` 的 `homepage` 与 `authors`（erik <erik@erik.xyz>）同步项目归属信息。
- 代码层加密版权水印（`App\Support\Copyright`）与发布混淆脚本（`scripts/obfuscate-release.php`）用于标识项目归属，不改变 Apache-2.0 许可条款；详见上文两节。
- 第三方依赖遵循各自许可证；three.js 许可证见 `site/assets/js/THREE-LICENSE.txt`。

## 文档

- 架构 / 功能 / 请求周期 / 生命周期图：`docs/diagrams/zh/` 与 `docs/diagrams/en/`（上述嵌入式 SVG）
- `docs/industry-packs/01-模具行业包.md` ~ `docs/industry-packs/07-设计行业包.md`：首批 7 个行业包完整配置
- 开发规划、详细功能设计与开发任务规划（`docs/通用底座-项目规划与功能拆分.md`、`docs/design/`、`docs/开发任务规划.md`）及中英双语静态站点（`site/`）统一在 `main` 分支维护：<https://github.com/erikwang2013/ai-industry>
- 接口文档：应用运行后访问 `/apidoc`（生产环境需开启鉴权或网关拦截）
- 关联仓库：[`../ai-industry-saas`](../ai-industry-saas)（多平台版：钉钉 / 企业微信 / 飞书）
