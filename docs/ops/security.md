# 安全加固与合规运维手册

本手册覆盖双因子认证（MFA）、附件恶意文件扫描、审计日志导出和本地安全门禁脚本；与 `docs/ops/backup-restore.md`、`docs/ops/feature-switches.md` 配合使用。

## 1. 双因子认证（MFA / TOTP）

实现：`App\Domain\Auth\V1\TotpService`、`MfaService`、`sys_user` 的 `mfa_*` 字段（`2026_12_27_010000_add_mfa_to_sys_user.php`）。标准：RFC 6238，HMAC-SHA1，6 位，30 秒周期，允许 ±1 个时间步；`mfa_secret` 经 Laravel `encrypted` cast 落库；恢复码 8 个、仅存 SHA-256 哈希、一次性使用；同一用户的 TOTP 时间步不可重放；连续 5 次错误验证码进入 5 分钟临时限流（`MFA_LOCKED`）。

### API

| 方法与路径 | 说明 |
|------------|------|
| `GET /api/v1/me/mfa` | 返回 `enabled`、`confirmed_at`、`recovery_codes_remaining` |
| `POST /api/v1/me/mfa/setup` | 生成待确认的 base32 密钥、`otpauth://` URI 与 8 个恢复码（恢复码仅本次返回） |
| `POST /api/v1/me/mfa/enable` | 提交 `code` 完成绑定；成功后 `me` 返回 `mfa_enabled=true` |
| `POST /api/v1/me/mfa/disable` | 提交当前密码 `password` 与动态码/恢复码 `code` 关闭 MFA |

登录：`POST /api/v1/auth/login` 在密码正确后，如用户已开启 MFA，需额外提交 `mfa_code`；缺失返回 401 `MFA_REQUIRED`，错误返回 401 `MFA_INVALID_CODE`，限流返回 423 `MFA_LOCKED`。管理端登录页与 H5 登录页均支持 `mfa_code`；管理端「账号安全（MFA）」页（`/admin/account-security`）与 H5 个人中心均提供开启/关闭与恢复码展示。所有 MFA 操作写 B12 审计，不记录密钥与验证码。

### API 会话管理与管理员重置

- 用户自助：`GET /api/v1/me/sessions` 列出未过期的 Sanctum API 会话（名称、创建/最近使用/过期时间与 `is_current`）；`DELETE /api/v1/me/sessions/{id}` 撤销指定会话（当前会话返回 422 `SESSION_CURRENT`，请使用 logout）；`POST /api/v1/me/sessions/revoke-others` 撤销除当前外的全部会话。写 `session.revoke` / `session.revoke_others` 审计，不返回令牌明文或哈希。
- 管理员（`admin:user:write`）：`GET /api/v1/admin/users/{id}/sessions`、`DELETE /api/v1/admin/users/{id}/sessions/{tokenId}` 查看/撤销本租户用户 API 会话；`POST /api/v1/admin/users/{id}/mfa/reset` 清除目标用户 MFA 绑定（用于丢失认证器/恢复码场景，写 `mfa.admin_reset` 审计）；跨租户目标返回 404 `USER_NOT_FOUND`。
- 管理端 `/admin/account-security` 同时列出并撤销当前管理员的 API 会话；浏览器会话仍需退出登录。

### 强制 MFA 策略（按租户/角色）

实现：`App\Domain\Auth\V1\MfaPolicyService`（配置校验见 `ConfigValidator` 的 `security.` 前缀）。

- 租户级 B14 配置：`security.mfa.require_all`（bool）与 `security.mfa.required_roles`（角色编码或原型列表，如 `["system_admin"]`）；未配置时回退到 `config/auth.php` 的 `AUTH_MFA_REQUIRE_ALL` / `AUTH_MFA_REQUIRED_ROLES`（默认关闭）。
- 生效方式：策略命中且用户未开启 MFA 时，登录响应与 `GET /api/v1/me` 返回 `mfa_setup_required=true`；管理端访问其他页面会重定向到 `/admin/account-security`（页面显示策略提示）；`/api/v1/admin/*` 返回 403 `MFA_SETUP_REQUIRED`。`/api/v1/me/mfa*` 绑定/启用接口保持可用，完成绑定后自动解除限制。
- 默认关闭；建议生产通过管理端「系统参数」或 API 设置 `security.mfa.require_all=true` 或按角色配置 `security.mfa.required_roles`。可信设备管理仍为 P1-SEC-06 后续任务。

### 建议

- 生产强制管理员（`system_admin`）开启 MFA；可通过上述强制策略或管理端「账号安全（MFA）」页自助绑定/关闭；管理员重置 API 见上节，可信设备管理见开发任务 P1-SEC-06。
- 恢复码离线保管；密钥泄露时立即 `mfa/disable` 后重新绑定，并 `logout-all` 撤销全部会话。
- TOTP 依赖服务器时钟，确保 NTP 同步；跨时区不影响 TOTP 时间步。

## 2. 附件恶意文件扫描

配置：`config/attachment.php`。

| 环境变量 | 默认 | 说明 |
|----------|------|------|
| `ATTACHMENT_SCANNER_DRIVER` | `signature` | `signature`（内置特征扫描）、`clamav`（clamd TCP INSTREAM）或 `noop`（仅开发/测试） |
| `CLAMAV_HOST` / `CLAMAV_PORT` | `127.0.0.1` / `3310` | clamd 地址与端口 |
| `CLAMAV_TIMEOUT_SECONDS` | `5` | 连接与读取超时（秒） |

- `signature`：拒绝 EICAR 测试特征、可执行文件头（MZ/ELF/Mach-O）与嵌入式 PHP 标签；不替代深度病毒扫描。
- `clamav`：`zINSTREAM` 协议流式提交内容；返回 `FOUND` 拒绝，非 `OK` 或连接/超时错误按 `scanner_unavailable` 失败关闭（不落库、删除已上传对象、写 `attachment.upload` denied 审计 `scan_rejected`）。
- 生产建议部署 clamd 并设置 `ATTACHMENT_SCANNER_DRIVER=clamav`；`ops:health-report` 会在 `noop` 模式给出 warn，`signature`/`clamav` 为 ok。
- 附件 MIME、扩展名白名单、大小/张数、预签名校验由 `AttachmentPolicy` 继续强制执行。

## 3. 审计日志导出

- API：`GET /api/v1/admin/audit/export?from=&to=&action=&object_type=&object_id=&result=&limit=`（权限 `admin:audit:read`），返回 `application/x-ndjson` 流式下载；单次最多 50000 行；导出动作本身写 B12 `audit.export` 审计。
- 管理端只读查看：`/admin/audit-logs`（权限 `admin:audit:read`）按动作前缀/对象类型/结果筛选当前租户日志并查看详情（敏感字段按审计脱敏显示；导出仍走 API/CLI）。
- CLI：`php artisan audit:export --tenant=<id|code> [--from=] [--to=] [--action=] [--result=] [--limit=50000] [--output=path] [--json]`。
- 归档命令：`php artisan audit:archive --tenant=<id|code> [--from=] [--to=] [--output-dir=storage/app/audit-archives] [--upload-command="..."] [--json]` 生成 NDJSON + SHA-256 manifest，并写 `audit.archive` 审计；`--upload-command` 会在命令末尾追加 NDJSON 路径（例如 `aws s3api put-object --bucket audit-worm --key audit/ --object-lock-mode COMPLIANCE --object-lock-retain-until-date 2030-01-01T00:00:00Z --body`，按实际工具调整参数）用于 WORM/对象锁上传；上传失败返回 `UPLOAD_FAILED` 并记录 error 审计。
- 生产建议将导出/归档文件写入 WORM/对象锁或异地日志归档；审计表仅追加，归档分区由 `maintenance:partitions --archive-before ... --confirm` 执行，绝不 DROP。

## 4. 本地安全门禁

```bash
# 密钥扫描 + composer audit + CycloneDX SBOM（输出 build/sbom.cdx.json）
bash scripts/security/security-check.sh

# 单独执行
php scripts/security/scan-secrets.php
php scripts/security/generate-sbom.php --output=build/sbom.cdx.json

# 对运行中的环境执行未认证 DAST 冒烟（健康/安全头/未认证 401/metrics 令牌/敏感路径/H5/管理端）
BASE_URL=http://127.0.0.1:8000 METRICS_TOKEN=... bash scripts/security/dast-smoke.sh
```

扫描范围排除 `vendor/node_modules/storage/public/docs/site/tests` 与 `.env*`；如命中真实密钥请立即轮换并清理历史记录。SBOM 使用 `composer.lock`（缺失时回退 `vendor/composer/installed.json`），不访问网络。

## 5. 上线前安全验收清单

- [ ] 管理员账号开启 MFA，恢复码离线保存；默认密码全部修改。
- [ ] 附件扫描驱动为 `clamav` 或已验证的等效方案；`ops:health-report` 无 scanner warn。
- [ ] 执行 `scripts/security/security-check.sh`，`composer audit --no-dev` 无高危告警，SBOM 已归档。
- [ ] 独立 SAST/DAST 与渗透测试（P6-SEC-04 任务），高危问题清零；本地 DAST 冒烟已提供 `scripts/security/dast-smoke.sh`。
- [ ] 审计导出/WORM 归档、备份/PITR 恢复演练与密钥轮换（KMS/Vault）流程演练通过。
- [ ] 生产管理员账号 MFA 强制策略、SSO/OIDC（如需要）按 P1 任务完成。

## 6. 强制改密、LLM 端点安全与联系方式加密

- **强制改密**：用户 `must_change_password=true` 时，API 由 `EnsurePasswordChanged` 拦截并返回 403 `PASSWORD_CHANGE_REQUIRED`（仅放行 `GET /api/v1/me`、`PUT /api/v1/me/password` 与登出接口）；管理端由 `AdminPanelContext` 重定向到 `/admin/account-security`，该页现支持修改密码与 MFA 绑定。`php artisan user:reset-password --tenant=<id|code> --username=<name> [--password=] [--json]` 可重置租户用户密码、解除锁定并重新开启强制改密（省略密码时生成一次性密码并仅打印一次）；租户初始化向导一次性展示生成的初始管理员密码。
- **LLM 端点安全**：`LlmConfigValidator::isSafeBaseUrl` 默认拒绝回环、私网、链路本地与云元数据主机名/地址（`localhost`、`*.internal`、`169.254.*` 等）；本地目录 Provider（如 Ollama）允许回环地址；设置 `LLM_ALLOW_PRIVATE_NETWORKS=true` 可显式放开私网/内网端点。LLM HTTP 客户端禁用自动重定向。
- **往来主数据联系方式加密**：B17 `PartnerMaster.contact_phone` / `contact_email` 通过 Encryptable 落库加密（迁移 `2026_12_27_000000_widen_partner_master_encrypted_columns.php` 将列加宽为 `varchar(255)` / `varchar(512)`），接口输出继续掩码并经 Redactor 清理审阅快照。
- **H5 客户端 API 域名**：`H5_API_BASE_URL`（默认 `/api/v1`）注入 `window.__H5_CONFIG__.apiBaseUrl`；跨域名部署时需同时配置反向代理、CORS 与 HTTPS。

## 7. 数据删除、二次确认与冻结锁单

- **业务记录删除**：`DELETE /api/v1/entities/{entity}/{id}` 必须携带 `confirm=true`（缺失返回 422 `VALIDATION_FAILED`）。仅持有 `admin:data:destroy` 超级权限的账号默认物理删除（`mode=hard`，审计 `record.force_delete` 保留删除前快照，可显式 `hard=false` 走软删）；其他账号只能软删除（`mode=soft`，`record_status=cancelled|voided`，审计 `record.delete`），尝试 `hard=true` 返回 403 `FORBIDDEN`。
- **后台配置删除**：往来主数据、字典项、工作日历的删除接口同样要求 `confirm=true`；非超级权限只能停用/软删除（往来单位 `status=disabled`、字典项 `status=disabled`、工作日历 `deleted_at` 软删，部分唯一索引允许同槽位重建），超级权限才执行物理删除。管理端各删除按钮保留二次确认弹窗；附件删除 API 同样要求 `confirm=true`，H5 附件移除与草稿/队列删除改为行内二次确认。
- **冻结/锁单**：状态机执行 transition 声明的 `freeze:<entity>` / `unfreeze:<entity>` / `record:<field>` 动作（完成冻结、重开解冻并写解冻记录/返工前状态等）；`is_frozen=true` 的记录拒绝普通更新（423 `RECORD_FROZEN`），仅持有 `admin:data:destroy` 的显式解冻更新或状态机解冻迁移可解除；冻结态下状态迁移仍由 `not_frozen` guard 拦截。


## 8. 多语言与区域设置

- **英文基础 + zh_CN**：应用源码与管理端/H5 文案以英文为 key（`__()` / 前端 `t()`），简体中文翻译在 `lang/zh_CN.json`、`lang/zh_CN/validation.php`（覆盖 Laravel 全部内置校验规则）与 `lang/zh_CN/{auth,passwords,pagination}.php`、`resources/js/h5/lib/i18n-zh-CN.ts`；缺失翻译回退英文。配置注释（`config/security.php`、`config/plugin/erikwang2013/encryptable/app.php`、`config/app.php` 等）统一为英文。
- **解析顺序**：`SetLocale` 按 `X-Locale` 请求头 / `?locale=`（管理端写入 session）→ 用户 `sys_user.locale` → 租户 `sys_tenant.locale` → API 请求的 `Accept-Language` → `config('app.locale')`（`.env` 默认 `en`）解析；`PATCH /api/v1/me/locale` 校验 `en` / `zh_CN` 并写审计上下文用户偏好，`/me` 与登录响应包含 `user_locale`。
- **界面切换**：H5 登录页与个人中心切换即时生效（响应式重算文案/页面标题/状态标签，不再整页刷新；本地存储 + `PATCH /api/v1/me/locale` 保存服务端偏好，服务端偏好仅在浏览器无本地选择时应用）；中文词典拆为独立异步 chunk（`i18n-zh-CN`）按需加载，英文用户不下载。Filament 管理端上下文栏与登录页提供切换链接（session 持久化）。
- **行业包元数据与提示词**：`PackI18n` 在输出层按 UI locale 翻译行业包业务元数据（字段标签/帮助/占位符、表单/分组/动作、字典项、状态/角色/看板/Agent 名称、主对象、行业包名称与描述等），英文词典位于 `packs/<pack>/i18n/en.json`（14 包齐全），YAML 源码与已安装定义保持中文源，未命中词条回退中文；英文 locale 下 `PromptRegistry` 优先读取 `packs/<pack>/prompts/en/<file>` 英文提示词（103 个提示词齐全），缺失时回退中文提示词。

## v1.13.0 安全加固补充

- **附件下载记录级授权**：`AttachmentService::assertCanDownload` 在敏感级别权限之外，对属于 manifest 实体的 `business_type/business_id` 调用 `QueryService::findOne(..., authorize=true)` 校验实体读权限与 DataScope；管理端附件列表使用 `AttachmentPolicy::canReadAttachment` 过滤。
- **LLM SSRF 复检**：`LlmConfigValidator::isSafeBaseUrl` 拒绝短写/八进制/十六进制 IP（如 `127.1`、`2130706433`）与解析到回环/私网/链路本地/元数据地址的主机名；`LlmConfigService::resolveStored` 读取已存配置时复检；上游错误响应正文不再回显给调用方。
- **登录与 MFA**：未知租户/未知用户/重名未给租户编码/密码错误统一 401 `INVALID_CREDENTIALS`；账号锁定只在密码正确后返回 423 `ACCOUNT_LOCKED`；强制 MFA 策略查询异常 fail-closed（管理 API 503 `MFA_POLICY_UNAVAILABLE`，管理端按需重定向）；`/me/mfa/*` 独立限流（`RATE_LIMIT_MFA_PER_MINUTE`，默认 10），MFA 失败计数原子化并按用户+IP 计；修改密码后撤销除当前令牌外的其他 Sanctum 令牌。
- **接口文档与跨域**：`.env.example` 默认 `APIDOC_AUTH_ENABLE=true`，`install.sh` 生成 `APIDOC_PASSWORD`/`APIDOC_SECRET_KEY`；新增 `config/cors.php`，仅在 `CORS_ALLOWED_ORIGINS` 显式配置源时放行 `api/*` 跨域请求。
- **安装与数据库权限**：全新 Compose 安装由 `docker/postgres/init-runtime-role.sh` 创建非超级用户运行角色并授予 core/public DML；应用连接使用运行角色，迁移/DDL 使用 schema owner；安装脚本强制生产环境/关闭调试并生成 `OPS_METRICS_TOKEN`。
- **并发与租户隔离**：通知 outbox 去重键、行业包操作幂等键的唯一约束改为 `(tenant_id, key)` 且查询带租户过滤；审批 decide/transfer/withdraw/submit 与超时处理在事务内 `FOR UPDATE` 锁定 subject 后重新校验状态。
