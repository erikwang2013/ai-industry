English | [简体中文](README.md)

# AI Industry — Multi-Industry Collaboration Management Platform (Self-Hosted: Common Core + Industry Packs)

> Self-built full-process collaboration management system for multiple industries: a common core plus pluggable industry packs. Choose an industry in the admin panel and the system automatically applies its tables, workflows, roles, forms, automations, Agents and dashboards.
>
> Live site: [中文](https://package.erik.xyz/ai-industry/) · [English](https://package.erik.xyz/ai-industry/en/)

## Overview

This repository contains the code, documentation and static site for **Plan B (self-hosted edition)**, corresponding to the multi-platform edition in `../ai-industry-saas` (DingTalk / WeCom / Feishu). The self-hosted edition removes third-party platform dependencies and builds its own tables, card forms, automation, approvals, directory permissions and Agent tool gateway into an independent, controllable business system.

It adopts a **common core + industry packs** architecture:

- **Common core**: tenants/users/roles and permissions, generic data tables B1-B20, audit, notifications, approvals, Agent tool gateway and runtime, industry pack engine, dynamic forms and dashboard query framework, plus **industry onboarding in the admin panel** and **controlled industry switching/upgrade**.
- **Industry packs**: declaratively define the industry's main objects, data tables, state-machine workflows, roles, forms, automations, Agents, dashboards, dictionaries/coding rules and poka-yoke rules. A tenant selects an industry once during onboarding; the system creates tables in the tenant schema and applies all configuration automatically. Later industry switching or pack upgrades go through a controlled process.
- **Documentation and site**: documentation (plan, detailed design, development task plan and fourteen pack configurations), code and the bilingual static site (`site/`) are maintained together on `main`.
- **Status (v1.15.1, 2027-01-02)**: P1-P5 backend and UI foundations are in place. v1.5.0 adds the Agent runtime (AgentRunner/tool loop/JSON Schema validation-repair/token cost/B13), AI Q&A (permissions/citations/refusal/feedback), prompt/schema versioning and eval gate (`agents:run`/`agent:eval`); same-pack upgrade/snapshot/rollback, B20 tenant overrides and drift inspection/repair/reconcile; controlled switch SW1-SW10, read-only archive query and approval + dual-review cleanup; business HTTP APIs (metadata/entity CRUD/actions/export, form submit, attachments, approvals); Filament 5 admin (`/admin`); Vue 3 H5/PWA (`/h5`); complete declarative configs for fourteen packs (TEXT/CONS/CHGR/LIGHT/FURN/DSGN/HW/COMP/CRAFT/TOY/PKG/MED/GARM/MOLD, MOLD last); and 18 business kill switches (`feature.<key>.enabled` + `FEATURE_<KEY>_ENABLED`, API `503 FEATURE_DISABLED`/CLI/queue aware, `BACKUP_ENABLED` for backup). Previous capabilities remain. v1.15.0 delivers deletion governance with secondary confirmation, order freeze/unfreeze locking actions, English-base i18n with zh_CN translations, and full docs/site sync. v1.15.1 fixes the remaining i18n limitations: English dictionaries for industry-pack business metadata and prompts, English config comments, complete zh_CN translations for Laravel validation/framework messages, reactive H5 language switching and on-demand loading of the Chinese dictionary. In progress: P6 integration/security acceptance, pack cross-entity service-layer actions and phase-two extensions.
- **v1.6.0 production-readiness hardening (released)**: observability and ops health (`/metrics` token-protected, `ops:heartbeat`, `ops:health-report`, `/api/v1/admin/ops/health`, Filament ops-health page); MFA/TOTP (API, admin login and account-security page, H5 login and profile enrollment/recovery/throttling); attachment malware scanning (`signature` built-in / `clamav` stream scan, fail closed with audit); NDJSON audit export (API/CLI); high-growth table lifecycle report (`maintenance:lifecycle-report`); security gate scripts (secret scan, SBOM, `scripts/security/security-check.sh`); remaining production/operations/ecosystem items are listed in `docs/开发任务规划.md`.
- **v1.7.0 P0 follow-up batch**: `deploy/monitoring/` (Prometheus scrape, 8 alert rules, Grafana dashboard and runbook); restore-drill evidence (`restore-drill.sh` auto report dir + `ops:health-report` `restore_drill` freshness/success check); `audit:archive` (NDJSON + SHA-256 manifest + WORM upload hook); `maintenance:prune` (dry-run/confirm terminal-row pruning with audit); admin Account Security (MFA) page `/admin/account-security`; `docs/ops/{runbooks,performance,uat}.md` and `scripts/perf/k6-smoke.js`.
- **v1.8.0 security session increment (released)**: API session management (`/me/sessions*` list/revoke/revoke-others, admin session management, `session.revoke*` audit); admin MFA reset API (`POST /api/v1/admin/users/{id}/mfa/reset`, `mfa.admin_reset` audit) and API-session section on admin Account Security; tenant-level feature rollout `feature.<key>.rollout_percent` (API/CLI/Validator, deterministic bucketing); `scripts/security/dast-smoke.sh` unauthenticated DAST smoke; commercial licensing contact `erik@erik.xyz`.
- **v1.9.0 ops console and fault-injection batch (released)**: read-only admin audit log page `/admin/audit-logs` (`admin:audit:read`, filters/detail/tenant isolation/masking); fault-injection tests (outbox backlog, `failed_jobs`, missing/stale backup, failed restore drill); `scripts/ops/scheduled-drill.sh` periodic restore-drill wrapper; `docs/ops/runbooks.md`/`backup-restore.md`/`security.md` updated.
- **v1.10.0 admin operations center and security-policy batch (released)**: queue/task monitor page `/admin/queue-monitor` (backlog/oldest/failure stats, queue filter, single failed-job retry with `queue.retry` audit); tenant usage and soft quotas (`TenantUsageService`, `/admin/tenant-usage`, `tenant:usage` CLI, `config/tenancy.php` and B14 `quota.<metric>` validation/80% warning); forced MFA policy (`MfaPolicyService`, B14 `security.mfa.require_all`/`required_roles`, admin panel redirects unenrolled users to account security, `/api/v1/admin/*` returns 403 `MFA_SETUP_REQUIRED`, login/`me` expose `mfa_setup_required`); `docs/ops/{observability,security}.md` and task plan updated.
- **v1.11.0 one-click install and public static-site boundary (released)**: root `install.sh` one-click installer (checks Docker Compose, clones the repo, generates `.env` secrets and configuration, builds and starts the stack, waits for `/healthz`, bootstraps the OSS access key and bucket) and `php artisan system:bootstrap` (creates the platform tenant and `BASE_PLATFORM_ADMIN` admin, idempotently publishes the seven built-in industry packs); README and static site document one-click installation; the static site drops release logs, development task lists, development feature plans and internal design docs, keeping only public product, installation and usage information; GitHub Actions CI stays manual via `workflow_dispatch` and does not run on push/PR.
- **v1.11.1 one-click install and Docker build fixes (released)**: fixes blockers found in a fresh Docker install — `docker/Dockerfile` no longer depends on the uncommitted `composer.lock` and no longer reinstalls OPcache already bundled in PHP 8.5; added `docker/oss/Dockerfile` to build from the pinned oss release archive with Cargo `vendor/` patches, updating `docker-compose.yml`/`docker/oss/oss.toml`/`docker/README.md`; fixed `/healthz` failing to find `public.erik_jobs` under the `core,public` search path by adding a PostgreSQL `to_regclass()` fallback in `HealthController`; `install.sh` adds `--oss-port`, aligns `APP_VERSION` with `config/app.php` and recognizes localized OSS duplicate-key responses; verified end-to-end in an isolated environment (install, health, OSS bucket, platform admin, seven packs, API login and idempotent rerun).
- **v1.12.0 security hardening, H5 fixes and configurable client API base URL (released)**: forced password change (API `EnsurePasswordChanged` returns 403 `PASSWORD_CHANGE_REQUIRED`; admin panel redirects to `/admin/account-security`, which now supports password change; new `php artisan user:reset-password` resets a tenant user password, clears lockout and forces a change at next login; the tenant onboarding wizard shows the generated initial password once); LLM endpoint safety (`base_url` rejects loopback/private/link-local/cloud metadata hosts by default, local catalog providers may use loopback, `LLM_ALLOW_PRIVATE_NETWORKS=true` explicitly enables private endpoints, LLM HTTP clients disable redirects); B17 partner contact fields encrypted at rest via Encryptable with widened columns (`contact_phone` 255 / `contact_email` 512); configurable H5 client API base URL (`H5_API_BASE_URL` → `window.__H5_CONFIG__.apiBaseUrl`, default `/api/v1`, supports cross-domain absolute URLs); H5 fixes (record-scoped form loading via `record_id`, direct allowed-action execution, attachment upload/direct fallback and failure retention, concurrent notification read, external link opening, focus restore, offline queue version preservation); admin fixes (tenant wizard session restore and step guards, partner pagination/filters, current tenant context); root `/` redirects to `/admin`; CI adds an H5 typecheck/test/build job; Docker Nginx/PHP upload limits widened to 100MB (memory 512M), `OSS_ENDPOINT` can be overridden via `.env`, and `install.sh` aligns existing `APP_URL`/`APP_VERSION`; static-site English internal links and search retry fixed.
- **v1.15.1 i18n limitation fixes**: industry-pack business metadata (field labels/help/placeholders, forms/sections/actions, dictionary items, state/role/dashboard/Agent names, main object, pack name and description) is rendered in English per UI locale through `PackI18n` and fourteen `packs/<pack>/i18n/en.json` dictionaries (YAML sources and installed definitions stay Chinese-sourced, unknown strings fall back to Chinese); `PromptRegistry` selects `packs/<pack>/prompts/en/*.md` (103 prompts) for English locales and falls back to Chinese when missing; comments in `config/security.php`, `config/plugin/erikwang2013/encryptable/app.php` and `config/app.php` are now English; `lang/zh_CN/validation.php` covers every built-in Laravel validation rule plus new `lang/zh_CN/{auth,passwords,pagination}.php` files; H5 language switching applies reactively without reloading the page (server preference applies only when the browser has no local choice) and the Chinese dictionary is split into an on-demand async chunk (main bundle ~193KB→162KB, gzip 71KB→59KB); added `PackI18nTest` plus H5 reactive-switch and validation-rule tests; full PHPUnit 1102 tests (1097 passed / 5 skipped / 155215 assertions) and H5 Vitest 99 tests pass.
- **v1.15.0 i18n, deletion governance and order locking (released)**: application, admin, H5 and non-pack copy rewritten to English as the base language with `lang/zh_CN.json` / H5 Chinese dictionary, resolving locale from `X-Locale`, user `locale` preference (`PATCH /api/v1/me/locale` + `sys_user.locale`), tenant `locale` and `Accept-Language`, with Chinese/English switching on H5 login/profile and the admin panel; deletion governance (`DELETE /api/v1/entities/{entity}/{id}` requires `confirm=true`; only the `admin:data:destroy` super permission hard-deletes by default and may pass `hard=false` for soft delete, other accounts soft-delete only and get 403 on hard delete; partners/dictionary items/work calendar are disabled or soft-deleted for non-super users and hard-deleted only for super users, with work-calendar `deleted_at` soft delete and a partial unique index; attachment/draft/queue deletes require confirmation); order locking (state-machine `freeze/unfreeze/record` actions executed, frozen records reject writes with 423 `RECORD_FROZEN`, unfreeze only via super-permission explicit update or state transition); soft-delete defaults fixed to `cancelled`/`voided` to match pack dictionaries; docs and static site synced to v1.15.0 (1097 tests / 119953 assertions).
- **v1.14.0 seven new industry packs and full defect-fix batch (released)**: added HW/COMP/CRAFT/TOY/PKG/MED/GARM packs (14 built-in packs / 241 tables / 199 roles / 368 forms / 317 automations / 103 Agents / 119 dashboards) with MOLD still ordered last; state-machine write protection and approval loop (updates cannot write `status`, approve/reject forms go through transitions, action/form endpoints accept `approval_id` bound to the transition and consumed once, approval auto-applies the bound transition, new `POST /api/v1/approvals/{businessType}/{businessId}/request`, `approval.route.default` fallback); TEXT scheduled scans fixed (inline scans + `trigger.scan` validation), automation failure alerts resolve `system_admin` roles, override version advisory lock, migration runner skips blocks newer than the manifest version, index-name collision pre-check, guard nesting depth limit and `not in`/null semantics, lowercase `pack:validate` ids, `create_approval` actor_type; security fixes (MFA row-lock replay guard, LLM DNS-rebinding connection pin, approval-detail sensitive attachment metadata filtering and fail-closed masking without schema, unified attachment delete writable check, `/metrics` excluded from denial audit and rate limited); H5 fixes and rebuilt `public/h5` (bigint/decimal precision, multi-field scan matching, offline auto-flush state, dictionary cache clear on logout, per-field attachment `multiple`, todo pagination/notification counts, 44px touch targets, upload/download URL checks, lookup label refresh, datetime seconds preserved, dialog focus trapping); operations hardening (Nginx `/h5` directory 403 fix, apidoc HTTP-mode login, runtime default privileges re-applied after restore, WAL `.history` retention anchored to basebackup and archive monitoring/alerts, disabled backup no longer recorded as success, multi-volume disk check, worker grace period 960s, release build copies `packs/` and bootstrap fails when packs are missing, `install.sh` secrets via stdin, restore/drill error detection and retry); tests and docs (core schema auto-created on fresh databases, password-auth role test, OSS signature assertion range, 14-pack site/README/llms/search-index/sitemap sync); deletion governance and order locking (business records soft-delete by default and hard-delete only with `admin:data:destroy`, every delete endpoint/UI requires secondary confirmation; partners/dictionary items/work calendar are disabled or soft-deleted for non-super users and hard-deleted only for super users; attachment, draft and queued-item deletes require confirmation; state-machine `freeze/unfreeze/record` actions executed and frozen records reject writes with 423 `RECORD_FROZEN`); i18n (English base language plus `lang/zh_CN.json` translations; `SetLocale` resolves `X-Locale`/user `locale`/tenant locale/`Accept-Language`; API `PATCH /api/v1/me/locale` persists the user locale; H5 and Filament admin copy rewritten as English source + Chinese dictionary with Chinese/English switching; new `sys_user.locale` and work-calendar `deleted_at` migrations).
- **v1.13.0 security, operations and H5 fixes (released)**: one-click installs default to `APP_ENV=production` / `APP_DEBUG=false` / `LOG_LEVEL=info` and provision a non-superuser database runtime role on first Docker init (`DB_RUNTIME_*` / `DB_SCHEMA_RUNTIME_ROLE`, migrations/DDL run as schema owner); `APIDOC_AUTH_ENABLE=true` by default and the installer generates `APIDOC_PASSWORD` / `APIDOC_SECRET_KEY` / `OPS_METRICS_TOKEN`; attachment downloads authorize against the linked business record (permission + DataScope); LLM `base_url` rejects shorthand/octal/hex IPs and hostnames resolving to private ranges, re-validates stored config and no longer echoes upstream error bodies; notification outbox dedupe keys and pack operation idempotency keys are unique per tenant; approval actions lock the subject row inside the transaction and update status conditionally; forced MFA fails closed, MFA failure counters are atomic with a dedicated limiter, password changes revoke other sessions and login errors are uniform; WAL archives are pruned by `WAL_RETENTION_DAYS` and container logs rotate; backups run on start by default, record failure state and expose a healthcheck, schedule restore drills, fully verify before publish/prune, archive the attachments volume and prune offsite copies; Prometheus scrapes `nginx:80`; worker/job timeouts align with `retry_after` and `RunAgentJob` dispatches after commit; added `config/cors.php` with `CORS_ALLOWED_ORIGINS`; committed `composer.lock` and extended `.dockerignore`; H5 approval-center mapping/empty states/pagination, presigned upload payload, draft flush, load-more retention and iOS scanner hints fixed; third-party counter removed from the static site; cross-tenant uniqueness regression tests added.
- **Out of scope**: microservice decomposition, message middleware, native apps, and mini programs/SSO in phase one.

## Architecture

<img src="docs/diagrams/en/architecture.svg" alt="AI Industry architecture diagram: clients, HTTPS/Nginx, Laravel 13 middleware chain, delivered domain services (automation, notifications, tool gateway, dashboards, import/data governance, onboarding APIs), LLM gateway, PostgreSQL 16 and object storage, queue/scheduler and ops governance (backup/PITR, partitioning, erik_ prefix)" width="980">

- **Clients and entry**: PC admin Filament (Livewire/Blade + Widgets + ECharts) and mobile H5/PWA (Vue 3 + TypeScript + Vite) are delivered and enter Laravel 13 (php-fpm) through HTTPS / Nginx (TLS termination, reverse proxy); API clients (H5, third-party services, integrations) use `/api/v1`.
- **API v1 middleware chain**: RequestId → security-php → AuditContext / DenialAudit → `throttle:api` → `api-signature` (optional) → `api-encrypt` (optional) → `auth:sanctum` → `tenant` → RBAC / FieldMasker → Controller V1 → Service layer; see [Request lifecycle](#request-lifecycle).
- **Modular monolith**: one repository, layered into common core / industry pack definitions / business API / Filament admin / mobile H5 / automation / Agent / notifications; no service decomposition.
- **Domain services**: single write entry, single transaction boundary, append-only B12 audit; delivered: Auth V1/RBAC, Pack engine (DDL/migration/install-activate/health/catalog), Automation (engine/scanner/action executor/idempotency/audit), Notification (service/templates/preferences/recipients/channel adapters/SendNotificationJob/escalation/health), Config B14/B19/B17/B15 APIs, Form/Import/DataRequest/Retention/ArchiveExport, Query safe DSL, Dashboard query service, Agent tool gateway (9 tools), Calendar, Attachment, SafeCache and LLM gateway (`App\Domain\Llm`).
- **LLM gateway**: `ProviderCatalog` ships 21 providers (6 international / 13 domestic / 2 local and custom) behind three protocol adapters (OpenAI-compatible / Anthropic / Gemini) with unified `LlmManager::chat()` / `test()`; tenant config `llm.default_provider` / `llm.providers` lives in B14, `api_key` is stored as `enc:v1:` AES-256-GCM ciphertext; admin endpoints `/api/v1/admin/llm/*` and chat `/api/v1/llm/chat` call external model APIs through the Laravel HTTP client outside database transactions. See [LLM Providers and Administration](#llm-providers-and-administration).
- **Multi-tenancy and industry isolation**: the `core` schema holds generic tables B1-B20 and industry pack metadata; each tenant's `tenant_<id>` schema holds business tables for the current industry pack; switched/upgraded schemas are archived as read-only `archive_<tenant_id>_<timestamp>` schemas.
- **Storage and async**: PostgreSQL 16 (business + B12 + B18 + domain events committed in one transaction; core and tenant tables uniformly use the `erik_` prefix; `core.erik_operation_log` is monthly RANGE-partitioned by `created_at`); form attachments (≤20MB by default, configurable per tenant up to 100MB) go to a local mounted volume, design files and large files go to [oss](https://github.com/erikwang2013/oss) or [MinIO](https://github.com/minio/minio) (S3-compatible, signed download URLs, traceable versions); Queue Worker / Laravel Schedule run scheduled scans, notification delivery and retries, retention scans, partition maintenance and storage reports; the `docker/backup` service handles continuous WAL archiving, encrypted base backups, verification and restore drills (PITR).
- **Deployment**: Docker Compose (nginx + php-fpm + queue worker + scheduler + backup + postgres + oss/MinIO), starting from a single 4C8G / 100GB host; HTTPS is mandatory (H5 camera scanning requires a secure context); see `docs/ops/backup-restore.md` and `docs/ops/partitioning.md` for backup/PITR, partitioning and storage inspection.
- **Runtime and consistency**: database locks for task locks, no Redis; every write command has a single PostgreSQL transaction boundary (business tables + B12 audit + B9 outbox + B18 idempotency record + queue jobs committed together), with no external network calls inside transactions; write APIs support `Idempotency-Key` replay, queues and outbox use lease claims and expired-lease reclaim, external side effects are at-least-once, and long-running flows roll back per a compensation list.
- **Security and platform components**: erikwang2013/security-php (WAF and security headers), encryptable (sensitive-field encryption), encryption (used for LLM API key encryption), apidoc-php (`/apidoc`); LLM `api_key` is stored as `enc:v1:` ciphertext with masked read-back only, and `scripts/obfuscate-release.php` performs the release build obfuscation.

### Technology Stack

| Layer | Choice |
|-------|--------|
| Backend | PHP 8.5 + Laravel 13 + Laravel Sanctum; Filament + Filament Shield are wired in the UI stage |
| PC Admin | Filament (Livewire/Blade) + Widgets + ECharts |
| Mobile | Vue 3 + TypeScript + Vite + PWA (responsive H5, installable to home screen) |
| Database | PostgreSQL 16 (`core` schema with generic tables B1-B20 + tenant schema business tables) |
| Object storage | [oss](https://github.com/erikwang2013/oss) or [MinIO](https://github.com/minio/minio) (S3-compatible) |
| Auth & permissions | Session login (admin) / Sanctum tokens (H5) + RBAC + service-layer row-level data scope + dynamic authorization |
| Security & API docs | erikwang2013/security-php (middleware and headers) + encryptable (sensitive-field encryption) + encryption + apidoc-php (`/apidoc` API docs); app-level rate limits, HMAC signature replay guard and payload encryption (`config/api_security.php`, `config/rate_limit.php`) |
| Cache protection | Built-in `SafeCache` (Cache Aside + mutex + negative cache + TTL jitter + stale fallback, `config/cache_safe.php`) |
| Scheduling & queues | Laravel Schedule + database queue + Supervisor-managed worker |
| Notifications | Channel adapters: WeCom webhook / WeChat Service Account template message / SMTP email / SMS (fallback) |
| AI | Multi-provider LLM gateway `App\Domain\Llm`: ProviderCatalog with 21 providers, OpenAI-compatible / Anthropic / Gemini protocol adapters over the Laravel HTTP client; encrypted tenant B14 config (`base_url` / `api_key` / `model`), admin API and CLI for configuration, connection tests and chat; industry packs define Agents/prompts/schemas and JSON Schema-validated structured output |
| Deployment & ops | Docker Compose + Nginx + Let's Encrypt + structured logs + `/healthz` + daily backups; release builds in [Release obfuscation and build](#release-obfuscation-and-build) |

## Feature Design

<img src="docs/diagrams/en/features.svg" alt="AI Industry feature design diagram: foundational backend capabilities, newly delivered v1.4.0/1.5.0 capabilities (automation, notifications, admin config APIs, import and data governance, tool gateway and dashboards, onboarding, Agent runtime/Q&A, upgrade and controlled switch, business APIs, admin/H5, kill switches, backup/PITR, partitioning and erik_ prefix) and remaining P2-P6 roadmap" width="980">

**Delivered (backend services)**: auth and account security; RBAC / data scope / field masking / Gate; industry pack engine (including `pack:list` / `pack:health` with MOLD ordered last); admin industry onboarding APIs (INIT1-6/8/9: tenant creation, preview, install, parameters, activation, operation progress and bootstrap report); admin configuration APIs (B14 config, B19 dictionary items, B17 partners, B15 work calendar); dynamic forms; state machine / Guard DSL; RecordService unified write entry; approvals; attachment service; LLM gateway and multi-provider access; automation engine (event triggers + `automation:scan` schedule + action allowlist + B18 idempotency/recursion guard/failure alerts); notification engine and message center (templates/preferences/recipients, channel adapters and fallback, lease/retry, `notifications:*` commands, escalation scan); CSV import (dry-run preview + HMAC batch token + single-transaction commit/idempotency/rollback); B16 data requests and retention scan (`retention:scan` creates cleanup todos without physical deletion); archive export package (zip/JSON, NDJSON, masking, checksum, audit); Agent tool gateway (9 controlled tools, field masking and DataScope, structured errors) and safe query DSL/dashboard APIs (`/api/v1/dashboards`, 60s SafeCache, B20 override merge); API hardening; SafeCache; backup/PITR/restore drill scripts and `docker/backup`; monthly partitioning of `core.erik_operation_log` and `maintenance:*` commands; `erik_` table prefix and legacy upgrade migration; platform components (security-php, encryptable, encryption, apidoc-php, `scripts/obfuscate-release.php`).

**In progress / planned (3 items)**: P6 integration trial and security acceptance; pack cross-entity service-layer actions and edge cases (per-pack shortcut notes); phase-two extensions X1-X25 (INIT7 initial import uses the provided CSV import API).

## Request Lifecycle

<img src="docs/diagrams/en/request-lifecycle.svg" alt="AI Industry request lifecycle diagram: middleware order, LLM branch, v1.4.0/1.5.0 domain/async branches (automation, notifications, import, data requests, tool gateway/dashboard, Agent, upgrade/switch, kill switches, admin config/onboarding, archive, ops governance), error paths and single transaction boundary from client to unified response envelope" width="980">

### Middleware order

1. **Global prepend**: `RequestId` (validate or generate `X-Request-Id` and echo it on responses, including exceptions) → `security-php` `SecurityMiddleware` (WAF and security headers before routing and auth, so blocked requests never touch the database).
2. **Global append**: `AuditContextMiddleware` (audit context: IP / terminal / source) → `DenialAuditMiddleware` (records 401/403/423 denials into B12 audit).
3. **`/api/v1` route group** (`routes/api.php`): `throttle:api` → `api-signature` → `api-encrypt`, with `auth:sanctum` → `AuditIdentityMiddleware` → binding and authorization (`SubstituteBindings` → `Authorize`) sorted by priority. Priority is defined in `bootstrap/app.php`: throttling before signature, signature before payload crypto, authentication after crypto, and `AuditIdentityMiddleware` right after authentication.
4. **Login route**: `POST /api/v1/auth/login` adds `throttle:login` and `throttle:login-ip`; it has neither `auth:sanctum` nor `tenant` (the login request resolves the tenant by `tenant_code`).
5. **Authenticated and business routes**: `POST /api/v1/auth/logout`, `POST /api/v1/auth/logout-all`, `GET /api/v1/me` and `PUT /api/v1/me/password` carry `auth:sanctum` + `tenant`; LLM routes (`admin/llm/*`, `llm/chat`), admin configuration (`admin/configs*`, `admin/dictionaries/*`, `admin/partners*`, `admin/work-calendar*`, `admin/tenant*`, `admin/packs*`, `admin/pack-operations/*`, `admin/retention/summary`, `admin/archives/export`, `admin/archives*`, `admin/notification-templates*`, `admin/features*`, `admin/pack-switch*`, `admin/tenants/{id}/overrides*`, `admin/tenants/{id}/pack-upgrade*`), message center (`notifications*`, `me/notification-preferences`), import (`import/preview|commit|template`), data requests (`data-requests*`), dashboards (`dashboards*`), business APIs (`meta/*`, `lookup`, `entities/*`, `forms/{code}/submit`, `attachments/*`, `approvals/*`), Agent/Q&A (`agents*`, `agent-runs*`, `qa/*`) and kill switches carry `auth:sanctum` + `tenant` (or `feature:<key>`) with `admin:*` / business permissions; see [What's new in v1.5.0](#whats-new-in-v150-full-stack-foundation-upgradeswitch-business-apis-and-kill-switches) and [v1.4.0 capabilities](#whats-new-in-v140-backend-apis-and-domain-capabilities) for routes and permissions; `tenant` resolves the active binding (`tenant_<id>` / `pack_id` / `pack_version`), returning 403 `TENANT_TERMINATED` for terminated tenants, 403 `TENANT_NOT_FOUND` when missing, and 423 `TENANT_FROZEN` for write methods (POST/PUT/PATCH/DELETE, with `/api/v1/auth/*` exempted) on frozen tenants.
6. **Business handling**: RBAC / FieldMasker permission and data-scope checks → Controller V1 validation (422) → Service layer writes inside a single PostgreSQL transaction (business tables + B12 audit + B18 idempotency + domain events); notifications are delivered via outbox/queue jobs (`SendNotificationJob` lease, retries, fallback channels); automations fire from events or the `automation:scan` schedule with an action allowlist that denies `call_webhook` by default; the tool gateway, dashboards and Agent runtime enforce DataScope/FieldMasker and safe query DSL limits in the service layer; business kill switches apply in both middleware and services.
7. **Response**: `ApiResponse` emits the unified envelope; `X-Request-Id` is always echoed; the `exceptions->respond` hook attaches `request_id` to exception responses and encrypts them when the request was encrypted.

### Security switches (off by default)

- **Request signing** (`api-signature`, off by default via `API_SIGNATURE_ENABLED=false`): when enabled, requires `X-Timestamp`, `X-Nonce` and `X-Signature` headers. The timestamp must be digits within the tolerance window (default 300 seconds); the nonce must match `[A-Za-z0-9._-]{8,64}`; the canonical string is `METHOD\nREQUEST_URI\nTIMESTAMP\nNONCE\nsha256(raw body)`, signed with HMAC-SHA256 (64 lowercase hex, constant-time comparison); the nonce is recorded with `Cache::add` only after the HMAC passes (default TTL 600 seconds).
- **Payload encryption** (`api-encrypt`, off by default via `API_PAYLOAD_ENCRYPTION_ENABLED=false`; `API_PAYLOAD_ENCRYPTION_FORCE=true` forces encryption on every `/api/v1` request): request bodies are base64 ciphertext of a JSON object/array; responses are base64 ciphertext with `X-Payload-Encrypted: 1` and `Content-Type: text/plain; charset=UTF-8`; supported ciphers are `aes-256-gcm` (default), `aes-256-cbc-hmac`, `sm4-cbc`, `zuc-128`, plus `sodium-xchacha20` when the sodium extension is loaded.

### Error codes

| HTTP | code | Trigger |
|------|------|---------|
| 429 | `RATE_LIMITED` | `throttle:api` / `throttle:login` / `throttle:login-ip` exceeded; response carries `Retry-After` |
| 401 | `SIGNATURE_MISSING` | Signature enabled but signature headers missing |
| 401 | `SIGNATURE_EXPIRED` | Timestamp outside the tolerance window |
| 401 | `SIGNATURE_INVALID` | Timestamp/nonce/signature format invalid or HMAC check failed |
| 409 | `REPLAY_DETECTED` | Nonce replay (cache entry already exists) |
| 500 | `SIGNATURE_MISCONFIGURED` | Signature enabled but secret empty or shorter than 16 chars (fail-closed) |
| 400 | `PAYLOAD_DECRYPT_FAILED` | Request body decryption failed |
| 400 | `PAYLOAD_INVALID` | Decrypted plaintext is not a JSON object/array |
| 500 | `PAYLOAD_ENCRYPTION_MISCONFIGURED` | Payload encryption enabled but key invalid or cipher unsupported (fail-closed) |
| 401 | `UNAUTHENTICATED` | `auth:sanctum` missing or invalid token |
| 403 | `TENANT_TERMINATED` / `TENANT_INACTIVE` | Tenant terminated / inactive (returned only after credentials verify) |
| 423 | `TENANT_FROZEN` | Write request on a frozen tenant (`/api/v1/auth/*` exempted) |
| 403 | `FORBIDDEN` | RBAC / data-scope denial (also recorded as denied-access audit) |
| 422 | `VALIDATION_FAILED` | Request validation failed; `errors` lists field details |
| 401 / 422 / 423 / 503 | `INVALID_CREDENTIALS` / `PASSWORD_POLICY_VIOLATION` / `PASSWORD_REUSED` / `INVALID_OLD_PASSWORD` / `ACCOUNT_LOCKED` / `MFA_LOCKED` / `MFA_POLICY_UNAVAILABLE` etc. | Auth and account-security business errors (`AuthException`); unknown tenant, unknown user, ambiguous username without tenant code and wrong password all return 401 `INVALID_CREDENTIALS`; account lockout is only revealed after a correct password (423 `ACCOUNT_LOCKED`); forced-MFA policy lookup failures fail closed with 503; MFA-enabled logins require `mfa_code` |
| 403 | `PASSWORD_CHANGE_REQUIRED` | Business API called while `must_change_password=true` (only `/api/v1/me`, `/api/v1/me/password` and logout are allowed) |

### Unified response envelope

- Success: `{"code": 0, "message": "ok", "data": ..., "request_id": "..."}`
- Failure: `{"code": "ERROR_CODE", "message": "...", "errors": {...}, "request_id": "..."}` (`errors` appears for validation-type errors only)

## What's new in v1.5.0 (Full-stack foundation, upgrade/switch, business APIs and kill switches)

v1.5.0 adds the admin panel, H5, Agent runtime, upgrade/switch/archive and business kill switches on top of the v1.4.0 backend loop. All capabilities follow `auth:sanctum` + `tenant` + RBAC/DataScope/FieldMasker and B12 audit rules.

### Agent runtime, AI Q&A and evaluation (`App\Domain\Agent`)

- **Agent runtime**: `AgentRunner` loops via a constrained JSON tool-call protocol (`{"tool_call":...}` / `{"final":...}`); `AgentRegistry` / `AgentDefinition` / `PromptRegistry` / `AgentModelClient` / `AgentPromptBuilder` / `AgentRunStore` load definitions, call models, record runs and write B13 `agent_run`; `JsonSchemaValidator` validates tool arguments and final output and retries repairs (max 2); token cost and latency are tracked; `RunAgentJob` runs asynchronously and `php artisan agents:run` triggers manually.
- **AI Q&A**: `QaService` enforces roles/data scope/field masking, requires main-object and record citations, and refuses when evidence is absent; `POST /api/v1/qa/ask` and `POST /api/v1/qa/feedback` record questions/feedback.
- **Prompt versions and evaluation**: prompt and JSON Schema version activation/rollback; `AgentEvalService` and `php artisan agent:eval` (alias `prompt:eval`) run definition validation and red-team evaluation gates.
- **Admin API**: `/api/v1/agents`, `/api/v1/agents/{code}/run|versions`, `/api/v1/agent-runs*`, gated by the `agent` admin resource and role prototypes.

### Pack upgrade, override layer and drift governance

- **Same-pack upgrade**: `PackSnapshotService` / `PackUpgradePreviewer` / `PackUpgradeService` / `PackUpgradeFailureHandler` / `PackManifestDiff` support diff preview, pre-upgrade snapshot, execution and failure rollback; commands `pack:preview`, `pack:upgrade`, `pack:rollback` (`--tenant` / `--to` / `--operation`); admin API `/api/v1/admin/tenants/{id}/pack-upgrade*` and `/api/v1/admin/pack-operations/{opId}/rollback`.
- **B20 tenant overrides**: `TenantOverrideService` / `TenantOverrideValidator` / `TenantOverrideMergeService` / `TenantOverrideEffects` / `TenantOverrideDashboardValidator`, admin API `/api/v1/admin/tenants/{id}/overrides*`; dashboard queries merge B20 overrides.
- **Drift governance**: `PackDriftService` / `PackRepairService` / `PackReconcileService`, commands `pack:drift`, `pack:reconcile`, `pack:repair` (read-only report / safe repairs / daily reconcile schedule).

### Controlled switch, archive query and cleanup

- **SW1-SW10 controlled switch**: `PackSwitchService` / `PackSwitchApprovalService` / `PackSwitchExecutionService` / `PackSwitchCompensator` / `PackSwitchImpactService` / `PackSwitchMappingService`; command `pack:switch` and admin API `/api/v1/admin/pack-switch*`; covers request, impact report, approval, freeze, snapshot/read-only archive, install, mapping, validation/activation and failure compensation.
- **Archives**: `ArchiveQueryService` provides read-only archive schema queries/exports; `ArchiveCleanupService` finds retention candidates and cleans them only after approval (B16 `retention_cleanup`) + dual review (`pack:archive-status`, `pack:cleanup-archives`), keeping deletion proof and B12 audit.

### Business HTTP APIs (V1 directories)

- `app/Http/Controllers/Api/V1/{Meta,Entity,Form,Attachment,Approval}`: metadata/forms/dictionaries/work calendar/lookup (`/api/v1/meta/*`, `/api/v1/lookup`), entity CRUD/actions/export (`/api/v1/entities/*`), form submit (`/api/v1/forms/{code}/submit`), attachment presign/complete/store/download/preview/delete (`/api/v1/attachments/*`), approvals inbox/outbox/show/approve/reject/transfer/withdraw (`/api/v1/approvals/*`); `RecordApiQuery`, `RelationSummaryResolver` and `RecordApprovalSubjectStore` reuse data scope, field masking, idempotency and audit.

### Filament admin and Vue 3 H5/PWA

- **Admin `/admin`**: Filament 5 with a separate `admin` guard/provider (`SysUser implements FilamentUser`), with dynamic entity list/detail/forms, pack catalogue, tenant list and onboarding wizard, system config (including LLM provider/key), dictionaries/partners/work calendar/notification templates and Agent runs; protected by `feature:admin_panel`.
- **H5/PWA `/h5`**: Vue 3 + TypeScript + Vite (`resources/js/h5`, built assets in `public/h5`, manifest/service worker/icons) with login/password change, todos and approvals, dynamic forms/drafts/weak-network retry, scan/photo upload, message center and preferences; protected by `feature:h5` (Chinese product name: 行业智脑). The client API base URL is configured by `H5_API_BASE_URL` (`config/app.php` `h5_api_base_url`) and injected as `window.__H5_CONFIG__.apiBaseUrl` (default `/api/v1`; may be an absolute cross-domain URL such as `https://api.example.com/api/v1`).

### Complete declarative configs for fourteen industry packs

- `packs/{text,cons,chgr,light,furn,dsgn,hw,comp,craft,toy,pkg,med,garm,mold}/` all include manifest, entities, states, roles, forms, automations, agents/prompts/schemas, dashboards, dictionaries, coding_rules and poka_yoke (CONS/LIGHT include poka_yoke) plus dedicated contract/complete tests; `pack:list` fixes the order `TEXT → CONS → CHGR → LIGHT → FURN → DSGN → HW → COMP → CRAFT → TOY → PKG → MED → GARM → other → MOLD` (MOLD last).

### Business kill switches (Feature / Kill Switch)

- `config/features.php` defines 18 switches: `llm`, `automation`, `notifications`, `agents`, `qa`, `tools`, `dashboards`, `import`, `data_requests`, `retention`, `archive_export`, `archive`, `pack_upgrade`, `pack_switch`, `tenant_init`, `admin_panel`, `h5`, `backup`.
- Effective state = environment hard stop `FEATURE_<KEY>_ENABLED` (default `true`; `0/false/off/no/disabled` force-disables globally and cannot be overridden by a tenant) AND tenant B14 `feature.<key>.enabled` (default `true`).
- APIs/Web return 503 `FEATURE_DISABLED` (`errors.feature` names the key); `feature:<key>` middleware guards routes and service layers (`LlmManager`, `AutomationEngine`, `NotificationService`/`NotificationSender`, `AgentRunner`, `QaService`, `ToolGateway`, `DashboardQueryService`, `ImportService`, `DataRequestService`, `RetentionService`, `ArchiveExportService`, `ArchiveQueryService`, `PackUpgradeService`, `PackSwitchService`, etc.); `scripts/ops/backup.sh` honours `BACKUP_ENABLED`.
- Admin API `GET /api/v1/admin/features`, `PUT /api/v1/admin/features/{key}` (`admin:config:read/write`, B12 audited); CLI `feature:list` / `feature:set <key> <on|off> --tenant=...`; `FeatureFlagValidator` integrates into `ConfigValidator`; runbook `docs/ops/feature-switches.md`.

## What's new in v1.4.0 (Backend APIs and Domain Capabilities)

v1.4.0 closes the backend loop for P2/P3/P4. Every capability follows the same `auth:sanctum` + `tenant` + RBAC/DataScope/FieldMasker and B12 audit rules.

### Automation engine (`App\Domain\Automation`)

- `AutomationEngine` consumes domain events; `AutomationScanner` loads pack A-series rules through `AutomationDefinitionLoader` and exposes scan entry points via `ScanRegistry`; `php artisan automation:scan` runs every 10 minutes.
- `AutomationActionExecutor` only allows allowlisted actions: `create_record`, `update_record`, `transition`, `create_task`, `update_ai_field`, `notify`, `create_approval`, `invoke_agent`; `call_webhook` is denied by default (`allow_webhook_automation=false` in `config/pack.php`). `notify` is wired into the notification engine through `NotificationServiceSender`.
- Write actions go through `RecordService` with B18 idempotency (`core.erik_job_run_state`), recursion guard and consecutive-failure alerts; each execution writes B12 audit.

### Notification engine and message center (`App\Domain\Notification`)

- Services: `NotificationService`, `TemplateService` (render/validation and per-channel length limits), `PreferenceService`, `RecipientResolver`, `NotificationRuleCatalog`, `EscalationScanner`, `ChannelHealthMonitor` / `NotificationAlertService`; channel adapters `inapp` / `wecom` / `wechat` / `smtp` / `sms`.
- Delivery: `SendNotificationJob` claims leases, retries (`1/5/15/60/240` minute backoff, max 5), falls back across channels and alerts on failure thresholds; scheduled commands `notifications:dispatch` (every minute), `notifications:recover-leases`, `notifications:digest` (daily 08:30) and `notifications:scan-escalations`.
- API: `GET /api/v1/notifications`, `POST /api/v1/notifications/{id}/read`, `POST /api/v1/notifications/read-all`; `GET/PUT /api/v1/me/notification-preferences`; admin `GET/POST/PUT/DELETE /api/v1/admin/notification-templates` and `POST /api/v1/admin/notification-templates/{id}/test`.

### Admin configuration and master-data APIs (B14/B19/B17/B15)

| Method and path | Description |
|------|------|
| `GET/PUT /api/v1/admin/configs`, `GET /api/v1/admin/configs/{key}` | B14 config read/write; `llm.*` is forced through `/api/v1/admin/llm/*`; sensitive values are masked (`admin:config:read` / `admin:config:write`) |
| `GET/POST/PUT/DELETE /api/v1/admin/dictionaries/{dict_code}/items` | B19 dictionary item CRUD with reference and source protection |
| `GET/POST/PUT/DELETE /api/v1/admin/partners` | B17 partners: immutable code, reference protection, deactivation, contact masking and audit masking (`admin:partner:*`) |
| `GET/PUT/DELETE /api/v1/admin/work-calendar` | B15 work calendar query, single/batch atomic upsert and delete (`admin:calendar:*`) |

### Import, data requests, retention and archive export

- **CSV import (`App\Domain\Import`)**: `GET /api/v1/import/template` returns a UTF-8/BOM CSV template; `POST /api/v1/import/preview` runs a dry-run and returns an HMAC batch token (valid 15 minutes); `POST /api/v1/import/commit` validates the token and commits in a single transaction (idempotent, full rollback on failure); limits 5MB / 5000 rows, XLSX unsupported; permission `admin:import:*`.
- **B16 data requests (`App\Domain\DataRequest`)**: `GET/POST /api/v1/data-requests`, `GET /api/v1/data-requests/{id}`, `POST /api/v1/data-requests/{id}/process`; state `pending → processing → completed / rejected` with step timeline, deletion-proof attachment validation on completion and optional approval evidence; permission `admin:data:*`.
- **Retention scan**: `RetentionService` + `php artisan retention:scan` create `retention_cleanup` todos from B14 `retention.*` rules (no physical deletion); `GET /api/v1/admin/retention/summary` returns the summary.
- **Archive export (`App\Domain\Archive`)**: `ArchiveExportService` builds zip/JSON archive packages (NDJSON data, field masking, checksum, audit); `POST /api/v1/admin/archives/export` triggers export.

### Tool gateway, safe query DSL and dashboard API

- `App\Domain\Agent\ToolGateway` / `ToolRegistry` / `ToolReadHandler` / `ToolWriteHandler` expose 9 controlled tools: `read_entity`, `query_aggregate`, `search_records`, `get_record_detail`, `update_ai_summary`, `update_ai_impact_summary`, `create_outbox_notification`, `list_dictionaries`, `get_work_calendar`; unified allowlist, field masking, DataScope, B12 audit and structured errors; AI field writes go through `RecordService` with `WriteContext::aiAgent`; outbound notifications go through `NotificationServiceGateway`.
- `App\Domain\Query` safe query DSL: allowlisted entities/fields/operators/aggregates, limit ≤1000, parameterized queries, DataScope and FieldMasker enforced; `App\Domain\Dashboard\DashboardQueryService` loads `def_type=dashboard` definitions from `core.erik_pack_installed_definition`, merges B20 overrides, caches results for 60s via SafeCache, and supports widgets and drilldown with audit.
- API: `GET /api/v1/dashboards`, `GET /api/v1/dashboards/{code}/data`.

### Admin industry onboarding API and pack operations

- API: `POST /api/v1/admin/tenants` (create tenant); `GET /api/v1/admin/packs`, `GET /api/v1/admin/packs/{packId}`; `POST /api/v1/admin/tenants/{id}/pack-preview|pack-install|activate`; `PUT /api/v1/admin/tenants/{id}/pack-params`; `GET /api/v1/admin/pack-operations/{opId}` (including `/health`); `GET /api/v1/admin/tenants/{id}/bootstrap-report`. This covers INIT1-6/8/9 (create tenant, choose pack, preview, parameters, install, self-check, activate). Permissions: `admin:tenant:create`, `admin:pack:read`, `admin:pack:install`.
- Services: `TenantProvisioningService`, `PackCatalogService`, `PackInstallJob` / `TenantPackInstallService`, `PackOperationService`, `PackHealthChecker` / `PackHealthInspector`, `TenantActivationService`, `TenantPackParamsService`; CLI `pack:list` (fixed catalog order `TEXT → CONS → CHGR → LIGHT → FURN → DSGN → 其他 → MOLD`, MOLD last) and `pack:health --tenant=`.
- Boundary: INIT7 initial import uses the provided CSV import API; `pack:upgrade` / `pack:switch` / `pack:rollback`, override writes and the Filament onboarding wizard are delivered in v1.5.0.

### Operations governance (backup/PITR, partitioning, table prefix)

- **Backup and PITR**: `docker/backup` service + `scripts/ops/{backup,backup-verify,restore,restore-drill}.sh`; continuous WAL archiving pruned by `WAL_RETENTION_DAYS`, encrypted base backup (`BACKUP_PASSPHRASE`), retention/minimum-keep cleanup (including offsite copies), full decrypt verification before publish/prune, backup on start by default (`BACKUP_ON_START=1`) with failure-state healthcheck, and scheduled restore drills inside the backup loop (`DRILL_INTERVAL_SECONDS`); `BACKUP_EXTRA_DIRS` archives the attachments volume as `attachments.tar.gz` by default; `restore.sh` restores logical backups, while base backup + WAL replay follows the manual procedure in `docs/ops/backup-restore.md`. See `docs/ops/backup-restore.md`.
- **Operation-log partitioning and storage report**: migration `2026_12_27_000000_partition_operation_log.php` converts `core.erik_operation_log` to monthly RANGE partitions (`core.erik_operation_log_YYYY_MM` + default, preserving PK/indexes and append-only triggers); `PartitionManager` backs `maintenance:partitions` (report by default, idempotent `--ensure`, safe detach/archive `--archive-before ... --confirm` without DROP) and `maintenance:storage-report` (top tables/index sizes and threshold warnings), both scheduled daily. See `docs/ops/partitioning.md`.
- **`erik_` table prefix and legacy upgrade**: default `DB_PREFIX=erik_`; physical tables are `core.erik_*`, `tenant_<id>.erik_*` and Laravel system tables `erik_*`; manifest `table_name` stays logical; for existing databases run `php artisan migrate --force`, whose precheck renames `core.erik_migrations` and whose compatibility migration `2026_12_26_235000_rename_legacy_tables_to_erik_prefix.php` renames legacy core/tenant/archive tables.

## LLM Providers and Administration

v1.3.0 adds a multi-provider LLM gateway and admin configuration: `ProviderCatalog` ships 21 providers and wraps three protocols (OpenAI-compatible, Anthropic, Gemini); administrators configure `base_url`, `api_key` and `model` and test connectivity through the API or CLI, and business callers use `POST /api/v1/llm/chat`.

### Provider catalogue and protocols

The catalogue is driven by `App\Domain\Llm\ProviderCatalog` (21 entries: 6 international, 13 domestic, 2 local/custom); list it live with `php artisan llm:providers` or `GET /api/v1/admin/llm/providers`.

| Category | Provider IDs | Protocol | Default base URL / sample models |
|----------|-------------|----------|----------------------------------|
| International (6) | `openai`, `anthropic`, `gemini`, `openrouter`, `xai`, `mistral` | `openai`, `anthropic`, `gemini` | OpenAI `https://api.openai.com/v1` (`gpt-4o`); Anthropic `https://api.anthropic.com` (`claude-sonnet-5`); Gemini `https://generativelanguage.googleapis.com` (`gemini-2.5-flash`); OpenRouter `https://openrouter.ai/api/v1` (`openai/gpt-4o`); xAI `https://api.x.ai/v1` (`grok-4`); Mistral `https://api.mistral.ai/v1` (`mistral-large-latest`) |
| Domestic (13) | `deepseek`, `qwen`, `zhipu`, `moonshot`, `doubao`, `hunyuan`, `baidu_qianfan`, `minimax`, `siliconflow`, `spark`, `baichuan`, `stepfun`, `lingyiwanwu` | all `openai` | DeepSeek `https://api.deepseek.com/v1` (`deepseek-chat`); Qwen `https://dashscope.aliyuncs.com/compatible-mode/v1` (`qwen-plus`); Zhipu `https://open.bigmodel.cn/api/paas/v4` (`glm-4-plus`); plus Kimi, Doubao, Hunyuan, ERNIE/Qianfan, MiniMax, SiliconFlow, iFlytek Spark, Baichuan, StepFun and 01.AI |
| Local / custom (2) | `ollama`, `custom` | `ollama` uses `openai` (no key required); `custom` supports `openai` / `anthropic` / `gemini` | Ollama `http://localhost:11434/v1` (`llama3.1`); `custom` requires `base_url` and `model` (valid custom IDs matching `^[a-z][a-z0-9_]{0,31}$` are also accepted) |

- **OpenAI-compatible**: `POST {base_url}/chat/completions` with `Authorization: Bearer <key>`; `messages` pass through; supports `temperature` / `max_tokens`.
- **Anthropic**: `POST {base_url}/v1/messages` with `x-api-key` and `anthropic-version: 2023-06-01`; `system` messages are lifted to the top level, `max_tokens` is mandatory, usage maps to `input_tokens` / `output_tokens`.
- **Gemini**: `POST {base_url}/v1beta/models/{model}:generateContent` with `x-goog-api-key` (never in the query string); `system` maps to `systemInstruction`, `assistant` maps to the `model` role, usage comes from `usageMetadata`.
- Responses unify to `{provider, protocol, model, content, usage}`; connection failures, non-2xx responses and malformed bodies normalize to 502 `LLM_PROVIDER_UNREACHABLE` / `LLM_PROVIDER_ERROR` / `LLM_INVALID_RESPONSE`, and keys in error messages are redacted to `[REDACTED]`.

### Admin configuration API

Log in through `POST /api/v1/auth/login` (`tenant_code`, `username`, `password`) to obtain `data.token`; admin and chat endpoints all require `auth:sanctum` + `tenant` + RBAC.

| Method and path | Permission | Description |
|------|------|------|
| `GET /api/v1/admin/llm/providers` | `admin:config:read` | Provider catalogue and `protocols` |
| `GET /api/v1/admin/llm/config` | `admin:config:read` | Default provider, configured providers (`api_key_masked` / `has_api_key`) and `defaults` |
| `PUT /api/v1/admin/llm/config` | `admin:config:llm` | Merge-update: unsubmitted providers are retained; an omitted or empty `api_key` keeps the stored key |
| `POST /api/v1/admin/llm/test` | `admin:config:llm` | Minimal ping; returns `ok`, `provider`, `model`, `content`, `usage`, `latency_ms` |
| `POST /api/v1/llm/chat` | `ai.ask` | Chat: `messages` (`system`/`user`/`assistant`), optional `provider`, `model`, `temperature` (0-2), `max_tokens` (1-32768) |

```bash
TOKEN=$(curl -sS -X POST http://127.0.0.1:8000/api/v1/auth/login -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"tenant_code":"acme","username":"admin","password":"<password>"}' | jq -r '.data.token')
# Catalogue and current config
curl -sS http://127.0.0.1:8000/api/v1/admin/llm/providers -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
curl -sS http://127.0.0.1:8000/api/v1/admin/llm/config -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
# Save config (deepseek/qwen/openai/anthropic/gemini examples; base_url can be overridden)
curl -sS -X PUT http://127.0.0.1:8000/api/v1/admin/llm/config -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"default_provider":"deepseek","providers":{"deepseek":{"api_key":"sk-...","model":"deepseek-chat","base_url":"https://api.deepseek.com/v1"},"qwen":{"api_key":"sk-...","model":"qwen-plus","base_url":"https://dashscope.aliyuncs.com/compatible-mode/v1"},"openai":{"api_key":"sk-...","model":"gpt-4o","base_url":"https://api.openai.com/v1"},"anthropic":{"api_key":"sk-ant-...","model":"claude-sonnet-5","base_url":"https://api.anthropic.com"},"gemini":{"api_key":"AIza...","model":"gemini-2.5-flash"}}}'
# Test connection and chat
curl -sS -X POST http://127.0.0.1:8000/api/v1/admin/llm/test -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' -d '{"provider":"deepseek"}'
curl -sS -X POST http://127.0.0.1:8000/api/v1/llm/chat -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"messages":[{"role":"user","content":"Introduce yourself in one sentence"}],"provider":"deepseek"}'
```

- **Permissions**: `system_admin` holds `admin:config:*` (`admin:config:read` / `admin:config:llm`), `executive` holds `ai.ask`; other roles receive 403 `FORBIDDEN` and `DenialAuditMiddleware` records the denial in B12.
- **Storage and encryption**: configuration is stored in B14 `sys_config` as `llm.default_provider` / `llm.providers` (tenant scope); `api_key` is encrypted by `LlmSecretCipher` (erikwang2013/encryption AES-256-GCM, key derived from `APP_KEY` with a fixed context) and stored as `enc:v1:` + base64. The admin API only returns `api_key_masked` (`****` + last 4 chars) and `has_api_key`, never plaintext or ciphertext; only `protocol` / `base_url` / `model` / `enabled` / `api_key` are accepted (unknown fields return 422); enabling a provider that requires a key without one returns 422 `LLM_API_KEY_REQUIRED`; `default_provider` must be configured and enabled, otherwise 422 `LLM_CONFIG_INVALID`.
- **Audit and validation**: saves go through `ConfigService` and write B12 `config.set` (before/after JSON never contains plaintext keys or `enc:v1:` ciphertext); `llm.chat` / `llm.test` record provider, protocol, model, latency and usage (usage is logged under neutral `prompt` / `completion` / `total` keys so the redaction rule does not mask `token`); `ConfigValidator` routes `llm.*` to `LlmConfigValidator` (provider ID, http(s)-only URL ≤255 validated against loopback/private/link-local/cloud metadata hosts, model ≤128, api_key ≤4096); LLM HTTP clients disable automatic redirects.
- **CLI**: `php artisan llm:providers [--json]`; `php artisan llm:configure --tenant=<id|code> --provider=<id> [--base-url=] [--api-key=] [--model=] [--protocol=] [--default] [--disable] [--json]`; `php artisan llm:test --tenant=<id|code> [--provider=<id>]`.

### Environment fallback

`config/llm.php`: `LLM_TIMEOUT_SECONDS` (default `30`, clamped 1-120), `LLM_MAX_TOKENS` (default `1024`, clamped 1-32768), `LLM_ALLOW_PRIVATE_NETWORKS` (default `false`; explicitly allows private/loopback endpoints), plus `LLM_PROVIDER`, `LLM_PROTOCOL` (default `openai`), `LLM_BASE_URL`, `LLM_API_KEY` and `LLM_MODEL`. Resolution order: explicit `provider` in the request/CLI > tenant B14 `llm.default_provider` > environment fallback (effective only when the tenant has no default provider and the explicit provider matches the fallback ID; requires `LLM_PROVIDER` + `LLM_BASE_URL` + `LLM_MODEL`). A specified provider that is unconfigured / disabled / missing a key returns 422 `LLM_PROVIDER_NOT_CONFIGURED` / `LLM_PROVIDER_DISABLED` / `LLM_API_KEY_MISSING`; no usable configuration returns 422 `LLM_NOT_CONFIGURED`.

### LLM error codes

| HTTP | code | Trigger |
|------|------|---------|
| 422 | `LLM_NOT_CONFIGURED` | No default provider, no explicit provider and an incomplete env fallback |
| 422 | `LLM_PROVIDER_NOT_CONFIGURED` | The requested provider is not configured |
| 422 | `LLM_PROVIDER_DISABLED` | The requested provider is disabled |
| 422 | `LLM_API_KEY_MISSING` | A provider that requires a key has no usable key |
| 422 | `LLM_API_KEY_REQUIRED` | Saving enables a key-requiring provider without a key |
| 422 | `LLM_INVALID_REQUEST` | Empty `messages` / invalid role / out-of-range options |
| 422 / 500 | `LLM_CONFIG_INVALID` | Save validation failed (422); stored config has an unsupported protocol, missing base_url/model or undecryptable key (500) |
| 502 | `LLM_PROVIDER_UNREACHABLE` / `LLM_PROVIDER_ERROR` / `LLM_INVALID_RESPONSE` | Upstream connection failure / non-2xx / malformed response or JSON |

## Lifecycle

<img src="docs/diagrams/en/lifecycle.svg" alt="AI Industry lifecycle diagram: industry pack/tenant binding lifecycle (including INIT1-6/8/9 onboarding and health checks), business record lifecycle, LLM config lifecycle, ops governance lifecycle (backup/PITR, restore drill, partitions, erik_ prefix legacy upgrade) and P0-P6 delivery phases" width="980">

### Industry pack / tenant binding lifecycle

`provisioning` (create tenant, pack not yet selected; `POST /api/v1/admin/tenants` delivered) → `preview` (install preview: DDL / resources / conflicts; `PackInstaller::preview` and `pack-preview` API delivered) → `installing` (single transaction/job install, advisory lock, B18 idempotency, compensation rollback; `pack-install` and operation progress delivered) → `active` (parameters, bootstrap report, self-check and activation; `pack-params` / `activate` / `bootstrap-report` / `pack:health` delivered) → `frozen` (read-only, writes return 423, pre-state for upgrade / controlled switch; freeze gate delivered, switch flow P4 follow-up) → `archived` (`archive_<tenant>_<ts>` read-only, `archive_reader` queries; archive export API delivered) → `retention cleanup` (retention scan todos, data request steps and deletion proof; `retention:scan` and B16 API delivered, physical destruction remains manual).

### Business record lifecycle

`create` (validate + RBAC/FieldMasker, `version = 1`, B12 audit and domain events, B18 `Idempotency-Key`) → `update / transition` (update checks optimistic lock `version`; transition evaluates the state machine Guard DSL with optional approval gate and domain events; conflicts or illegal transitions roll back the transaction; Agent writes carry the `WriteContext::aiAgent` source marker) → `softDelete` (`record_status` marks logical deletion, B12 audit and B18 key, still queryable for audit) → archive / read-only (read-only when frozen or archived, `archive_reader` queries, archive export builds zip/JSON packages; retention scan creates cleanup todos). All write paths are delivered by `RecordService`, and SchemaManager supports archive read-only access.

**Cross-cutting**: append-only B12 audit (writes + denials); B18 idempotency replays the first result; domain events commit with the transaction; optimistic locking prevents concurrent overwrites.

### LLM configuration lifecycle

`configure` (admin PUT or CLI writes `base_url` / `api_key` / `model` / `protocol`) → `encrypt & store` (`api_key` is encrypted with AES-256-GCM into `enc:v1:` ciphertext in B14 `llm.providers`; B12 records config audit without keys) → `test` (`POST /api/v1/admin/llm/test` or `llm:test` sends a minimal ping) → `chat` (`POST /api/v1/llm/chat` resolves explicit provider > tenant default > env fallback and calls the external LLM API) → `audit` (`llm.chat` / `llm.test` record provider, protocol, model, latency and usage, never keys or message bodies).

### Delivery phases P0 → P6

| Phase | Status |
|------|------|
| P0 Scope / security baseline | Closed |
| P1 Foundation | Closed |
| P2 Core engines | Landed (automation/notifications/import/data requests/retention/archive export, fourteen packs and Filament/H5 UIs delivered) |
| P3 Agents / dashboards / Q&A | Landed (LLM gateway, 9-tool tool gateway, safe query DSL/dashboard API, Agent runtime, AI Q&A, prompt/schema versioning and eval) |
| P4 Onboarding / switch / overrides | Landed (INIT1-6/8/9 APIs and wizard, INIT7 uses the import API, upgrade/rollback, overrides, drift/reconcile, SW1-SW10 switch and archive cleanup) |
| P5 Industry packs | Complete declarative configs delivered for fourteen packs (TEXT/CONS/CHGR/LIGHT/FURN/DSGN/MOLD + HW/COMP/CRAFT/TOY/PKG/MED/GARM; service-layer end-to-end actions continue) |
| P6 Integration / trial run / acceptance | Planned |

## Launch Industry Packs

> The pack catalog/API order is fixed as `TEXT → CONS → CHGR → LIGHT → FURN → DSGN → HW → COMP → CRAFT → TOY → PKG → MED → GARM → 其他 (Other) → MOLD`: **MOLD is always ordered last**. The table below displays MOLD last while keeping the original document numbers.

| No. | Industry pack | Pack ID | Main object (key) | Document |
|------|--------|--------|------------------|------|
| 02 | Textile | TEXT | Fabric/order number (fabric_no/order_no) | [`docs/industry-packs/02-纺织行业包.md`](docs/industry-packs/02-纺织行业包.md) |
| 03 | 3C | CONS | Work order number (work_order_no) | [`docs/industry-packs/03-3C行业包.md`](docs/industry-packs/03-3C行业包.md) |
| 04 | Charger | CHGR | Batch number (batch_no) / order number | [`docs/industry-packs/04-充电器行业包.md`](docs/industry-packs/04-充电器行业包.md) |
| 05 | Lighting | LIGHT | Order number (order_no) / product model | [`docs/industry-packs/05-照明灯具行业包.md`](docs/industry-packs/05-照明灯具行业包.md) |
| 06 | Furniture | FURN | Order number (order_no) | [`docs/industry-packs/06-家具行业包.md`](docs/industry-packs/06-家具行业包.md) |
| 07 | Design | DSGN | Project number (project_no) | [`docs/industry-packs/07-设计行业包.md`](docs/industry-packs/07-设计行业包.md) |
| 08 | Hardware machining | HW | Job number (job_no) | [`docs/industry-packs/08-五金加工制造行业包.md`](docs/industry-packs/08-五金加工制造行业包.md) |
| 09 | Electronic components | COMP | Order number (order_no) | [`docs/industry-packs/09-元器件行业包.md`](docs/industry-packs/09-元器件行业包.md) |
| 10 | Handcrafts | CRAFT | Order number (order_no) | [`docs/industry-packs/10-手工品行业包.md`](docs/industry-packs/10-手工品行业包.md) |
| 11 | Toy manufacturing | TOY | Order number (order_no) | [`docs/industry-packs/11-玩具制造行业包.md`](docs/industry-packs/11-玩具制造行业包.md) |
| 12 | Packaging | PKG | Order number (order_no) | [`docs/industry-packs/12-包装行业包.md`](docs/industry-packs/12-包装行业包.md) |
| 13 | Medical devices | MED | Order number (order_no) | [`docs/industry-packs/13-医疗器械行业包.md`](docs/industry-packs/13-医疗器械行业包.md) |
| 14 | Apparel | GARM | Order number (order_no) | [`docs/industry-packs/14-服装行业包.md`](docs/industry-packs/14-服装行业包.md) |
| 01 | Mold | MOLD | Mold number (mold_no) | [`docs/industry-packs/01-模具行业包.md`](docs/industry-packs/01-模具行业包.md) |

Each pack follows the same template: industry positioning, end-to-end workflows and state machines, data table dictionary (D series, mapped to generic support tables B), roles and entry points (R series), forms and cards (F series), automation triggers (A series), AI Agents (G series), dashboards and AI Q&A (DB series), coding rules/dictionaries/sample data, poka-yoke rules (PY series), onboarding and acceptance checklist, industry default parameters and decisions, dedicated phase-two extensions, and repository landing gaps.

## Core Features

| Module | Main capabilities |
|------|----------|
| Industry pack engine | Pack registration/versioning/signing, compatibility checks, install preview (DDL/resource list), transactional install with compensating rollback, tenant override layer, upgrades, controlled switching, read-only archives, health checks |
| Admin industry onboarding | Filament wizard: create tenant → choose pack → preview → parameters → approval → create tenant schema tables and resources → initial import → self-check → activate |
| Controlled switching and upgrades | Request → impact report → approval → freeze → snapshot/export → archive old schema as read-only → install target pack → data mapping → verification → activate → audit → retention cleanup |
| Common core | Tenants/users/organizations, RBAC + row-level scope + dynamic authorization, generic tables B1-B20, append-only audit logs, notification center, approval center, work calendar, dictionaries/coding, data requests and destruction |
| Automation and workflows | State machines, event hooks + Laravel Schedule scans, reminders/escalation/digests/silence, idempotency keys and first-result replay for writes, single transaction boundary and interruption rollback, queue/outbox lease recovery, optimistic locking |
| AI Agents and Q&A | In-process controlled service tool layer, JSON Schema validation, write-back allowlist, human confirmation gate, run records and feedback, management AI Q&A with cited records; multi-provider LLM gateway (21 providers, OpenAI-compatible / Anthropic / Gemini protocols), admin configuration (URL/key/model/test/chat) and CLI |
| Dashboards | Safe query DSL + `DashboardQueryService` (`/api/v1/dashboards`, 60s SafeCache, B20 override merge, widgets/drilldown); Filament Widgets + ECharts UI planned |
| Data governance and security | Attachment and design file protection (authenticated downloads/watermarks/audit), data classification and masking, retention scan and B16 data requests, archive export, backup/PITR/restore drill, operation-log partitioning and storage report, host/database hardening, LLM data minimization, prompt injection protection |
| API security and cache protection | Named rate limits (`api` / `login` / `login-ip`, 429 + `Retry-After`), HMAC-SHA256 signature and nonce replay guard, request/response payload encryption, tenant freeze/terminate gates; SafeCache against stampede (mutex + double-check + stale fallback), penetration (negative cache) and avalanche (TTL jitter + stale copy) |
| Mobile H5/PWA | Metadata-driven dynamic forms/task cards, my todos, in-app message center, scanning, photo upload, retroactive entry, profile and account security |

### Hardening and security

- **Rate limits**: `RateLimitServiceProvider` registers `api` (per actor + route: `user:<id>` for authenticated users, `ip:<ip>` for anonymous, default 120/min), `login` (per IP + username + `tenant_code`, default 10/min) and `login_ip` (per source IP, default 30/min); over-limit requests return 429 `RATE_LIMITED` with the `Retry-After` header passed through.
- **Request signing and replay guard**: `ApiSignatureMiddleware` / `config/api_security.php`, off by default; when enabled, HMAC-SHA256 covers method, URI, timestamp, nonce and raw body hash; a secret shorter than 16 chars fails closed (500 `SIGNATURE_MISCONFIGURED`); nonces are cached only after the HMAC passes, and replays return 409 `REPLAY_DETECTED`.
- **Payload encryption**: `ApiPayloadCipher` + `ApiPayloadEncryptionMiddleware`, off by default; base64 ciphertext request bodies are decrypted and replace request input, responses are encrypted as base64 with `X-Payload-Encrypted: 1`; exception responses (including signature errors) also pass through `maybeEncryptResponse`; misconfiguration fails closed.
- **Tenant gates and denial audit**: terminated/missing tenants return 403, write requests on frozen tenants return 423 (`/api/v1/auth/*` exempted); 401/403/423 denials are written to B12 by `DenialAuditMiddleware`.
- **SafeCache**: `SafeCache::remember($key, $loader, $options)` wraps Cache Aside; per-key mutex (`lock_prefix + key`) with double-check inside the lock; on lock-wait timeout it re-checks the main entry, then falls back to the stale copy, then computes directly when `fail_open` is on (otherwise throws `CacheLockTimeoutException`); `null` results are cached as a negative entry (default 30s); TTL jitter (default 60s) and stale copy (default 300s); lock 10s, wait 3s; options `ttl/jitter/negative_ttl/stale_ttl/lock_seconds/lock_wait_seconds/store/fail_open`, configured in `config/cache_safe.php`.
- **Sensitive data and API docs**: encryptable encrypts `SysUser.mobile/email`, `SysTenant.contact_phone/contact_email` and B17 `PartnerMaster.contact_phone/contact_email` (column-widening migration + `ENCRYPTION_KEY`); security-php security headers; apidoc-php serves `/apidoc`, which production must protect with auth or a gateway block.
- **LLM key protection**: `api_key` in `llm.providers` is stored as AES-256-GCM ciphertext (`enc:v1:`, key derived from `APP_KEY`); the API only returns `api_key_masked` (`****` + last 4 chars); keys in error messages are redacted to `[REDACTED]`; B12 config audit and `llm.chat` / `llm.test` runtime logs never contain plaintext keys, ciphertext or message bodies; permissions are split into `admin:config:*` (configure/test) and `ai.ask` (chat).
- **Supply chain**: `composer audit --no-dev` is part of CI and local checks.

### Current implementation status (v1.5.0)

**Newly delivered in v1.5.0**
- Agent runtime and AI Q&A: `AgentRunner`/`AgentRegistry`/`AgentDefinition`/`PromptRegistry`/`AgentModelClient`/`AgentPromptBuilder`/`AgentRunStore`/`JsonSchemaValidator`/`AgentSleeper`, B13 `agent_run`, `RunAgentJob` and `agents:run`; `QaService` and `POST /api/v1/qa/ask|feedback`; `AgentAdminService`/`AgentEvalService` with `/api/v1/agents*`, `/api/v1/agent-runs*`, `agent:eval`/`prompt:eval`.
- Upgrade/override/drift: `PackSnapshotService`, `PackUpgradePreviewer`, `PackUpgradeService`, `PackUpgradeFailureHandler`, `PackManifestDiff`, `MigrationBlockParser`, `PackDriftService`, `PackRepairService`, `PackReconcileService`, `TenantOverride*` with admin APIs and commands (`pack:preview|upgrade|rollback|drift|reconcile|repair`).
- Controlled switch and archive: `PackSwitch*` (SW1-SW10, approval/execution/compensation/impact/mapping), `ArchiveQueryService`/`ArchiveCleanupService`/`ArchiveExportService`; commands `pack:switch`, `pack:archive-status`, `pack:cleanup-archives`; admin APIs `/api/v1/admin/pack-switch*` and archive query/cleanup.
- Business HTTP APIs: `Meta`/`Entity`/`Form`/`Attachment`/`Approval` V1 controllers with `RecordApiQuery`, `RelationSummaryResolver` and `RecordApprovalSubjectStore`.
- Admin and H5: Filament 5 admin `/admin` (dynamic entities/forms/pack catalogue/tenant wizard/system config/master data/notification templates/Agent runs) and Vue 3 H5/PWA `/h5` (login/password, todos/approvals, dynamic forms/drafts/weak-network retry, scan/photo upload, message center/preferences).
- Industry packs: complete declarative configs and dedicated contract/complete test suites for fourteen packs (TEXT/CONS/CHGR/LIGHT/FURN/DSGN/HW/COMP/CRAFT/TOY/PKG/MED/GARM/MOLD), with MOLD shown last.
- Business kill switches: 18 switches in `config/features.php`, `FeatureFlagService`/`FeatureDisabledException`/`EnsureFeatureEnabled`, admin API `GET/PUT /api/v1/admin/features[/{key}]`, CLI `feature:list|set`, `BACKUP_ENABLED` and guards across services.

**Newly delivered in v1.4.0**
- Automation: `AutomationEngine` / `AutomationScanner` / `AutomationActionExecutor` (8 allowlisted actions, `call_webhook` denied by default), `AutomationDefinitionLoader` / `ScanRegistry`, B18 idempotency and recursion guard, consecutive-failure alerts, `automation:scan` every 10 minutes, `notify` wired to the notification engine.
- Notifications: `NotificationService` / templates / preferences / recipients / rule catalog / escalation scan / channel health monitor; 5 channel adapters; `SendNotificationJob` lease/retry/fallback; message center and preference APIs; admin template CRUD + test; scheduled `notifications:dispatch|recover-leases|digest|scan-escalations`.
- Admin configuration APIs: B14 config read/write (sensitive values masked, `llm.*` routed to LLM endpoints), B19 dictionary item CRUD, B17 partners (immutable code/reference protection/deactivation/masked audit), B15 work calendar (query/batch atomic upsert/delete), permissions `admin:config:read|write` etc.
- Data and import: CSV template/preview (HMAC batch token)/commit (single transaction, idempotent, rollback; 5MB/5000 rows; XLSX unsupported); B16 data request transitions, step timeline and deletion-proof attachment validation; `retention:scan` cleanup todos and summary API; archive export zip/JSON/NDJSON, masking, checksum and audit.
- Agent and dashboards: 9-tool tool gateway (allowlist/masking/DataScope/B12/structured errors, AI field writes via `RecordService`, notifications via `NotificationServiceGateway`); safe query DSL (allowlist/parameterized/limit ≤1000); dashboard query service (B20 merge + 60s SafeCache + drilldown audit) and dashboard API.
- Admin onboarding and pack operations: INIT1-6/8/9 APIs (tenant creation, catalog, preview, install job, parameters, activation, operation progress/health, bootstrap report), `pack:list` (MOLD last) / `pack:health`, related services and permissions.
- Operations governance: `docker/backup` + `scripts/ops/{backup,backup-verify,restore,restore-drill}.sh` (encrypted base, WAL archive/PITR, verification, drills); monthly partitioning of `core.erik_operation_log` with scheduled `maintenance:partitions` and `maintenance:storage-report`; `DB_PREFIX=erik_` unified prefix and legacy upgrade migration.

**Previously delivered backend services**
- Auth & account security: login/password change/logout/logout-all, Sanctum 8h tokens, password policy (≥10 chars with 3 of 4 categories) and last-3 history, 5-attempt lockout for 30 minutes, B12 audit, unified error envelope.
- Permissions: RBAC (archetype defaults + explicit grants union), DataScope (all/self/owner_or_org/org_tree/dynamic), FieldMasker, Laravel Gate integration and denied-access audit.
- Pack engine: `pack:validate` / `pack:publish`, field type mapping, deterministic DDL generation, declarative migration runner, `PackInstaller::preview/install/activate` (advisory lock, B18 idempotency key, transactional compensation, asset/definition/role/dictionary/coding-rule writes).
- Common core: B14 `ConfigService` (tenant/pack scope, versioning, effective time, audit) and B19 `DictionaryService` (reference and source protection).
- Workflow engines: dynamic form schema/validation/conditional visibility/action registry, state machine and Guard DSL (optimistic locking, approval gates, domain events), `RecordService` unified write entry (single transaction boundary, B18 idempotent replay, audit), approval framework (routing, approve/reject/transfer/withdraw, timeout reminders), work calendar and threshold service, attachment service (allowlist/size/count, presign, short-lived download, soft delete).
- LLM gateway: `ProviderCatalog` (21 providers: 6 international / 13 domestic / 2 local and custom), `OpenAiCompatibleClient` / `AnthropicClient` / `GeminiClient` protocol adapters, `LlmManager::chat()` / `test()` with normalized errors; `LlmConfigService` (B14 `llm.default_provider` / `llm.providers`, AES-256-GCM `enc:v1:` key encryption and masking, `LlmConfigValidator`); admin API (providers / config / test) and `POST /api/v1/llm/chat` (`admin:config:*` / `ai.ask`, 403 denials audited); CLI `llm:providers` / `llm:configure` / `llm:test`; env fallback (`config/llm.php`).
- API hardening: named rate limits (`api` / `login` / `login-ip`), HMAC-SHA256 request signing and nonce replay guard (off by default), payload encryption (off by default; AES-256-GCM / AES-256-CBC-HMAC / SM4-CBC / ZUC-128 / sodium-xchacha20), tenant terminate/freeze/missing gates (403/423) with denial audit, exception responses that attach `request_id` and encrypt for encrypted requests.
- Cache protection: `SafeCache` (mutex + double-check + stale fallback, negative cache, TTL jitter, stale copy, configurable options).
- Platform enhancements: security-php middleware and security headers, encryptable sensitive-field encryption (`SysUser.mobile/email`, `SysTenant.contact_phone/contact_email` with column widening migration), apidoc-php API docs (`/apidoc`); versioned API directories (`routes/api/v1.php`, `app/Http/Controllers/Api/V1`, `app/Domain/Auth/V1`); release obfuscation build `scripts/obfuscate-release.php`; root `NOTICE` and `composer.json` homepage/authors metadata.

**Business kill-switch framework**: 18 business modules support tenant B14 switches (`feature.<key>.enabled`) and a global environment hard stop (`FEATURE_<KEY>_ENABLED=false`), admin API `GET/PUT /api/v1/admin/features[/{key}]` (`admin:config:read/write`), CLI `feature:list`/`feature:set`; disabled modules return API 503 `FEATURE_DISABLED` and skip CLI/queue/event paths for LLM, automation, notifications, agents, QA, tools, dashboards, import, data requests, retention, archive export/archive, upgrade/switch, tenant init, admin panel, H5 and backup (`BACKUP_ENABLED=0`); see `docs/ops/feature-switches.md`.

**In progress / planned**: P6 integration trial, security acceptance, capacity/recovery drills and phase-two extensions X1-X25; pack cross-entity service-layer actions and edge cases.

**Quality gates**: 1102 automated tests (155215 assertions, 5 skipped) pass (plus backup/restore script tests: 5 tests / 209 assertions passing on local PostgreSQL), PHPStan level 6 (0 errors), Pint, CI dependency audit, H5 Vitest 99 tests pass; GitHub Actions CI is manual-only via `workflow_dispatch`.

## Project Structure

```
ai-industry/
├── app/
│   ├── Console/Commands/        # automation:scan / notifications:* / retention:scan / maintenance:* / pack:* / feature:* / agents:run / agent:eval / llm:* etc.
│   ├── Domain/                  # domain service layer (modular monolith core)
│   │   ├── Agent/               # Agent runtime, tool gateway (9 tools), AI Q&A/eval, prompt/schema versioning
│   │   ├── Feature/             # FeatureFlagService / FeatureDisabledException kill switches
│   │   ├── Ops/                 # OpsHealthService / DataLifecycleService observability & lifecycle
│   │   ├── Archive/             # read-only archive query, export and approval + dual-review cleanup
│   │   ├── Pack/                # pack engine, snapshot/upgrade/rollback, overrides, drift, controlled switch
│   │   ├── Api/                 # ApiPayloadCipher payload encryption
│   │   ├── Approval/            # approval framework (routing/actions/transfer/withdraw/timeout)
│   │   ├── Archive/             # ArchiveExportService (zip/JSON/NDJSON/masking/checksum)
│   │   ├── Attachment/          # attachment service (allowlist/presign/short-lived URL/soft delete)
│   │   ├── Audit/               # audit context, OperationLogger, redaction
│   │   ├── Auth/                # V1 auth (login/password/logout) and RBAC/DataScope/FieldMasker/Gate
│   │   ├── Automation/          # automation engine/scanner/action executor/idempotency/recursion guard/failure alerts
│   │   ├── Cache/               # SafeCache (stampede/penetration/avalanche guards)
│   │   ├── Calendar/            # work calendar and timeout threshold service
│   │   ├── Config/              # B14 ConfigService, B19 DictionaryService, B17 partners, B15 calendar and validators
│   │   ├── Dashboard/           # DashboardQueryService (B20 merge/60s cache/widgets/drilldown)
│   │   ├── DataRequest/         # B16 data request transitions, timeline, deletion-proof validation
│   │   ├── Flow/                # state machine, Guard DSL, domain events
│   │   ├── Form/                # dynamic form schema/validation/visibility/actions
│   │   ├── Import/              # CSV template/preview (HMAC batch token)/commit (single transaction/idempotent/rollback)
│   │   ├── Llm/                 # multi-provider LLM gateway (ProviderCatalog / LlmManager / LlmConfigService / protocol clients)
│   │   ├── Meta/                # metamodel (field type mapping, form schema)
│   │   ├── Notification/        # notification service/templates/preferences/recipients/channel adapters/SendNotificationJob/escalation/health
│   │   ├── Pack/                # pack validation/DDL/migration/installer/catalog/health/tenant onboarding services
│   │   ├── Query/               # safe query DSL (allowlist/parameterized/limit/DataScope/FieldMasker)
│   │   ├── Record/              # RecordService write entry (B18 idempotency/optimistic lock)
│   │   ├── Retention/           # RetentionService scan (creates cleanup todos, no physical deletion)
│   │   ├── Storage/             # object storage adapters (oss / MinIO)
│   │   └── Tenancy/             # tenant context, TenantContextMiddleware, SchemaManager, EntityRegistry
│   ├── Http/
│   │   ├── Controllers/Api/V1/  # /api/v1 controllers (Auth, Llm, Admin, Notification, Import, DataRequest, Dashboard subdirs)
│   │   ├── Middleware/          # RequestId, signature, payload crypto, audit, tenant middleware
│   │   ├── Requests/Api/V1/     # form request validation (Admin/Llm/Notification/Import/DataRequest, etc.)
│   │   └── Responses/           # ApiResponse unified response envelope
│   ├── Jobs/                    # queue jobs (SendNotificationJob, PackInstallJob, etc.)
│   ├── Filament/                # Filament 5 admin pages (entities/packs/tenant wizard/config/notifications/Agent)
│   ├── Jobs/                    # RunAgentJob / SendNotificationJob / PackInstallJob etc.
│   ├── Models/                  # B1-B20 generic tables and platform Eloquent models
│   ├── Providers/               # App / Authorization / RateLimit / Automation / Notification / Attachment service providers
├── bootstrap/                   # app bootstrap: middleware priority/aliases, exception rendering, providers
├── config/                      # api_security, rate_limit, cache_safe, security, apidoc, audit, pack, rbac, database, encryptable, llm, notification, import, data_request, maintenance, ...
├── database/migrations/         # core B1-B20 (erik_ prefix), Sanctum, password history, encrypted column widening, legacy prefix upgrade, operation_log partitioning
├── docker/backup/               # backup/PITR service entry script
├── docs/
│   ├── design/                  # 00-04 detailed functional design (with batch implementation supplements)
│   ├── industry-packs/          # 01-14 complete industry pack configurations
│   ├── ops/                     # backup-restore.md, partitioning.md, feature-switches.md operations guides
│   ├── pet/                     # Xiaoye bilingual asset sets
│   ├── diagrams/                # README architecture/features/request-lifecycle/lifecycle SVGs (zh / en)
│   ├── 开发任务规划.md
│   └── 通用底座-项目规划与功能拆分.md
├── packs/                       # declarative definitions for fourteen packs (mold/text/cons/chgr/light/furn/dsgn/hw/comp/craft/toy/pkg/med/garm)
├── public/                      # web entry (index.php) and built H5 assets (public/h5)
├── resources/                   # Blade views and Vue 3 H5 source (resources/js/h5)
├── routes/
│   ├── api.php                  # /api group: throttle:api + api-signature + api-encrypt + v1 prefix
│   ├── api/v1.php               # /api/v1 routes (auth, llm, admin, meta/entities/forms/attachments/approvals, agents/qa, features, etc.)
│   ├── console.php              # scheduled tasks / console routes
│   └── web.php                  # web routes
├── scripts/ops/                 # backup.sh / backup-verify.sh / restore.sh / restore-drill.sh
├── scripts/security/            # scan-secrets.php / generate-sbom.php / security-check.sh
├── config/features.php          # 18 business kill switch definitions (FEATURE_<KEY>_ENABLED + tenant B14)
├── scripts/obfuscate-release.php # release build: copy runtime files, strip comments/whitespace, php -l, build-manifest.json
├── site/                        # bilingual static site (product overview/features/one-click install/usage; no release log or internal planning)
├── tests/                       # Unit + Feature (PHPUnit 12)
├── docker/                      # Dockerfile, nginx, php, worker, scheduler, backup, oss config
├── install.sh                   # One-click installer (Docker Compose env, startup, OSS bootstrap, platform admin and packs)
├── docker-compose.yml           # nginx + app + worker + scheduler + backup + postgres + oss (WAL archive volume)
├── composer.json                # Composer dependencies (composer.lock is generated locally; *.lock is ignored)
├── phpstan.neon / phpunit.xml
├── NOTICE / LICENSE / README.md / README.en.md
└── .env.example
```

## Project Pet · Xiaoye

<img src="docs/pet/en/xiaoye-onduty.svg" width="150" alt="Xiaoye on duty">

**Xiaoye (小业)** is the project pet of AI Industry, a little bee on duty in the hive: the common core is the hive, industry packs are the honeycomb cells, and fourteen industry workflows revolve around the same center. Its five states change with platform scenarios, and its twelve expressions react to your clicks. On the [project site](https://package.erik.xyz/ai-industry/) it is the hero on the landing page, the inspector on the 404 page, and the back-to-top button with only the pet image and no text. Chinese and English each have an independent asset set (`docs/pet/zh/` and `docs/pet/en/`).

| On duty `(⌐■_■)` | Selecting `(・_・)?` | Inspecting `(⊙_⊙)` | Migrating `(￣▽￣)ノ` | Alarmed `(>_<)!` |
|---|---|---|---|---|
| <img src="docs/pet/en/xiaoye-onduty.svg" width="80" alt="On duty"> | <img src="docs/pet/en/xiaoye-selecting.svg" width="80" alt="Selecting"> | <img src="docs/pet/en/xiaoye-inspecting.svg" width="80" alt="Inspecting"> | <img src="docs/pet/en/xiaoye-migrating.svg" width="80" alt="Migrating"> | <img src="docs/pet/en/xiaoye-alarmed.svg" width="80" alt="Alarmed"> |
| Platform standby, core and pack bindings consistent | Choose industry in admin, preview then apply | Verify tenant schema, permissions and audit | Controlled switch, old schema archived read-only | Block illegal migration and unauthorized write-back |

Twelve expressions: smile, joy, cry, depressed, terrified, angry, coquettish, cute, pleasing, knocking, facepalm, tongue (`docs/pet/en/expressions/`).

## Applicable Industries

Fourteen built-in packs, each independently enabled:

1. **Textile**: weaving/dyeing/finishing, fabric/order number key, sampling-procurement-weaving-dyeing-inspection-shipping
2. **3C**: consumer electronics/accessories/smart hardware manufacturing, work-order key, NPI-BOM-procurement-IQC-SMT/assembly-testing-shipping-ECN/traceability
3. **Charger**: power adapters/chargers/fast charging/wireless charging, batch key, spec review-procurement-IQC-assembly-burn-in/safety-shipping-certification traceability
4. **Lighting**: LED luminaires/commercial/outdoor/residential lighting, order key, design selection-procurement-assembly-burn-in/optoelectronic testing-shipping-engineering installation
5. **Furniture**: custom/panel/solid wood/upholstered furniture, order key, measurement-order splitting-cutting/edging/drilling-coating/assembly-packing-delivery/installation
6. **Design**: brand/graphic/industrial/spatial/UI design services, project key, proposal-contract-kickoff-design review-delivery acceptance-collection
7. **Hardware machining**: stamping/CNC/welding/surface-treatment outsourcing, job key, drawing review-procurement-production-QC-shipping
8. **Electronic components**: resistors/capacitors/inductors/connectors manufacturing, order key, spec confirmation-procurement-production-electrical testing-QC-shipping
9. **Handcrafts**: wood/ceramic/embroidery custom crafts, order key, requirements-sampling-material prep-crafting-QC-packing-shipping
10. **Toy manufacturing**: plush/plastic/electronic/educational toys, order key, design review-procurement-production-safety testing-QC-shipping-recall
11. **Packaging**: corrugated boxes/color boxes/bags/label printing, order key, design/proofing-procurement-printing/die-cutting/gluing-QC-shipping
12. **Medical devices**: medical device R&D and manufacturing, order key, technical review-procurement-production-sterilization-QC-release-shipping-adverse events
13. **Apparel**: apparel design, sampling and production, order key, sample confirmation-fabric/trim purchasing-cutting/sewing/finishing-QC-packing-shipping
14. **Mold**: injection/die-casting/stamping/blow-molding mold manufacturing, mold-number key, design-procurement-machining-outsourcing-delivery

More industries can be added following the industry pack specification.

## Installation and Usage

### Requirements

- PHP 8.5 (with `pdo_pgsql`) and Composer
- PostgreSQL 16
- Docker Engine + Compose v2 (recommended)
- Object storage: [oss](https://github.com/erikwang2013/oss) or [MinIO](https://github.com/minio/minio) (S3-compatible)

### One-click install (recommended)

On a Linux host with Docker Engine + Compose v2, one command fetches the repository, generates `.env`, builds and starts the stack, waits for health checks, bootstraps OSS and creates the platform administrator and built-in industry packs (the first build compiles oss, about 10 minutes):

```bash
curl -fsSL https://raw.githubusercontent.com/erikwang2013/ai-industry/main/install.sh | bash
```

Inside an existing checkout, run:

```bash
bash install.sh
```

What the script does:

1. Checks `docker compose`, `curl` and `openssl`; clones the repository into `./ai-industry` when run outside a checkout (customize with `--repo` / `--branch` / `--dir`).
2. Creates `.env` from `.env.example` (existing `.env` values are preserved): `APP_KEY`, `ENCRYPTION_KEY`, database owner/runtime credentials (`DB_SCHEMA_ADMIN_*` / `DB_RUNTIME_*` / `DB_SCHEMA_RUNTIME_ROLE`), `OPS_METRICS_TOKEN`, `APIDOC_PASSWORD` / `APIDOC_SECRET_KEY` (with `APIDOC_AUTH_ENABLE=true`), `OSS_ACCESS_KEY_ID` / `OSS_SECRET_ACCESS_KEY`, `OSS_BUCKET`, `BACKUP_PASSPHRASE` and `APP_PORT`; fresh installs force `APP_ENV=production` / `APP_DEBUG=false` / `LOG_LEVEL=info` and enable `SESSION_SECURE_COOKIE=true` for HTTPS `APP_URL`.
3. Runs `docker compose up -d --build` for nginx, app, worker, scheduler, backup, postgres and oss, then waits for `http://127.0.0.1:8000/healthz`.
4. Creates the S3 access key and bucket configured in `.env` through the oss admin API (`--skip-storage` skips this step).
5. Runs `php artisan system:bootstrap`: creates the platform tenant and platform administrator and publishes the fourteen built-in industry packs (MOLD last); the generated initial admin password is printed once.

Common options (`bash install.sh --help` lists all):

| Option | Default | Description |
|--------|---------|-------------|
| `--dir <dir>` | current checkout or `./ai-industry` | Install directory |
| `--port <port>` | `8000` | Host HTTP port (written to `APP_PORT`) |
| `--oss-port <port>` | `9000` | OSS/S3 host port (written to `OSS_PORT`; change on port conflict) |
| `--oss-endpoint <url>` | `http://127.0.0.1:<OSS_PORT>` | Browser-reachable OSS endpoint for presigned URLs (written to `OSS_ENDPOINT`) |
| `--repo <url>` / `--branch <branch>` | official repo / `main` | Repository and branch for remote installs |
| `--admin-username <name>` / `--admin-password <pass>` | `admin` / generated | Initial platform admin; password must satisfy the password policy (≥10 chars with at least 3 character classes); explicitly passing it resets the existing admin password |
| `--platform-tenant <code>` | `platform` | Platform tenant code |
| `--skip-storage` | off | Skip automatic OSS access-key and bucket bootstrap (MinIO or pre-provisioned OSS) |
| `--no-build` | off | Reuse existing images without rebuilding |
| `--dry-run` | off | Print the plan only; do not change files or start containers |

After installation:

- Open `http://127.0.0.1:8000/`, admin `http://127.0.0.1:8000/admin`, H5/PWA `http://127.0.0.1:8000/h5`, API docs `/apidoc` and health check `/healthz`.
- Sign in with the platform tenant code (default `platform`) and username (default `admin`) plus the initial password printed by the installer; change it on the Account Security page as prompted, then use the tenant initialization wizard to create business tenants and install industry packs.
- The script is safe to rerun: it preserves `.env`, Docker volumes and the existing admin password (only an explicit `--admin-password` resets it), and pack publishing is idempotent.
- Generated `APIDOC_PASSWORD`, `OPS_METRICS_TOKEN` and database runtime credentials live in `.env` (mode 600); `/apidoc` requires authentication by default — use the generated credentials or block it at the gateway.
- For production, still configure an HTTPS reverse proxy, strong database/backup secrets, MinIO or external object storage and monitoring; see the manual Docker Compose steps below, `docker/README.md` and `docs/ops/`.

### Manual Docker Compose start

1. Prepare environment variables (never commit `.env`):

```bash
cp .env.example .env
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
sed -i "s|^ENCRYPTION_KEY=.*|ENCRYPTION_KEY=base64:$(openssl rand -base64 32)|" .env
# generate API docs credentials and the /metrics token
sed -i "s|^APIDOC_PASSWORD=.*|APIDOC_PASSWORD=$(openssl rand -hex 12)|" .env
sed -i "s|^APIDOC_SECRET_KEY=.*|APIDOC_SECRET_KEY=$(openssl rand -hex 24)|" .env
sed -i "s|^OPS_METRICS_TOKEN=.*|OPS_METRICS_TOKEN=$(openssl rand -hex 24)|" .env
# database owner (postgres superuser) and runtime role credentials (use random secrets in production)
sed -i "s|^# DB_SCHEMA_ADMIN_PASSWORD=.*|DB_SCHEMA_ADMIN_PASSWORD=$(openssl rand -hex 16)|" .env
DB_RUNTIME_PASS="$(openssl rand -hex 16)"
cat >> .env <<EOF
DB_SCHEMA_ADMIN_USERNAME=ai_industry
DB_RUNTIME_PASSWORD=${DB_RUNTIME_PASS}
DB_SCHEMA_RUNTIME_ROLE=ai_industry_app
EOF
sed -i "s|^DB_USERNAME=.*|DB_USERNAME=ai_industry_app|" .env
sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=${DB_RUNTIME_PASS}|" .env
# fill in OSS_ACCESS_KEY_ID and OSS_SECRET_ACCESS_KEY in .env
```

2. Build and start nginx, app, worker, scheduler, postgres and oss:

```bash
docker compose up -d --build
curl -fsS http://127.0.0.1:8000/healthz
```

The first build compiles oss (about 10 minutes). For plain HTTP access (non-HTTPS) set `APIDOC_REQUIRE_HTTPS=false` in `.env` to log in to `/apidoc`; behind an external TLS reverse proxy forward `X-Forwarded-Proto: https` to Nginx (the compose config forwards it) and set `APIDOC_TRUST_PROXY=true`. After startup, follow [docker/README.md](docker/README.md) to initialize the oss admin password, S3 keys and bucket; to use MinIO instead, set `OBJECT_STORAGE_DISK=minio` and `MINIO_*` with no code changes. Run container commands via `docker compose exec app php artisan ...`.

### Run Locally

```bash
composer install
cp .env.example .env
php artisan key:generate
# generate a 32-byte sensitive-field encryption key (AES-256-GCM)
sed -i "s|^ENCRYPTION_KEY=.*|ENCRYPTION_KEY=base64:$(openssl rand -base64 32)|" .env
# generate API docs credentials and the /metrics token
sed -i "s|^APIDOC_PASSWORD=.*|APIDOC_PASSWORD=$(openssl rand -hex 12)|" .env
sed -i "s|^APIDOC_SECRET_KEY=.*|APIDOC_SECRET_KEY=$(openssl rand -hex 24)|" .env
sed -i "s|^OPS_METRICS_TOKEN=.*|OPS_METRICS_TOKEN=$(openssl rand -hex 24)|" .env
# prepare the PostgreSQL database per .env (defaults: ai_industry / ai_industry)
php artisan migrate --force
php artisan serve --host=127.0.0.1 --port=8000
curl -fsS http://127.0.0.1:8000/healthz
```

For local development, run `php artisan queue:work` and `php artisan schedule:work` in separate terminals. API docs are served under `/apidoc` by default; auth endpoints live under `/api/v1/auth/*` and `/api/v1/me`.

### Environment variables and security configuration (API hardening / cache protection / LLM)

All variables below can be set in `.env`; `.env.example` provides the common templates (notification/import/data-request/maintenance settings, `H5_API_BASE_URL` and `LLM_ALLOW_PRIVATE_NETWORKS` fall back to the defaults below when omitted); rate limits and SafeCache are on by default, while request signing and payload encryption are off by default; LLM settings prefer tenant B14 config, and environment variables are a fallback only.

| Variable | Default | Description |
|------|--------|------|
| `FEATURE_<KEY>_ENABLED` | `true` | Global business kill-switch hard stop (e.g. `FEATURE_LLM_ENABLED=false` cannot be overridden by a tenant); tenant B14 `feature.<key>.enabled` also supported; see `docs/ops/feature-switches.md` |
| `BACKUP_ENABLED` | `1` | Backup script/service switch; `0/false/off` skips backup and exits cleanly |
| `OPS_METRICS_TOKEN` | empty (installer generates) | `/metrics` access token (`Authorization: Bearer` or `X-Metrics-Token`); endpoint disabled (403) when empty |
| `CORS_ALLOWED_ORIGINS` | empty | Comma-separated exact origins allowed to call `api/*` cross-origin; required when `H5_API_BASE_URL` is an absolute cross-domain URL; empty disables CORS |
| `RATE_LIMIT_MFA_PER_MINUTE` | `10` | Per user/IP per-minute limit for `/me/mfa/*` management endpoints |
| `DB_RUNTIME_USERNAME` / `DB_RUNTIME_PASSWORD` / `DB_SCHEMA_RUNTIME_ROLE` | installer-generated | Docker Compose first-init non-superuser runtime role; the app connects as this role while `DB_SCHEMA_ADMIN_*` owns migrations and tenant/archive DDL |
| `OPS_HEARTBEAT_REQUIRED` / `OPS_BACKUP_REQUIRED` | `true` / production `true` | Whether scheduler heartbeat and backup freshness checks are required |
| `OPS_QUEUE_BACKLOG_WARN` / `OPS_QUEUE_OLDEST_WARN_SECONDS` / `OPS_FAILED_JOBS_WARN` | `500` / `600` / `10` | Queue backlog, oldest job wait and 24h failed-job warning thresholds |
| `OPS_OUTBOX_BACKLOG_WARN` / `OPS_OUTBOX_OLDEST_WARN_SECONDS` | `500` / `900` | Notification outbox backlog and oldest pending thresholds |
| `OPS_HEARTBEAT_STALE_SECONDS` / `OPS_BACKUP_AGE_WARN_HOURS` / `OPS_DISK_FREE_PERCENT_WARN` | `180` / `36` / `10` | Heartbeat staleness, backup age and free-disk-percent thresholds; see `docs/ops/observability.md` |
| `ATTACHMENT_SCANNER_DRIVER` | `signature` | Attachment scanner driver: `signature` / `clamav` / `noop` (use `clamav` in production); `CLAMAV_HOST` / `CLAMAV_PORT` / `CLAMAV_TIMEOUT_SECONDS` configure clamd |
| `OPS_LIFECYCLE_WARN_TABLE_MB` | `1024` | Per-table size warning threshold (MB) for lifecycle report; see `docs/ops/data-lifecycle.md` |
| `OPS_DRILL_REPORT_DIR` / `OPS_DRILL_REQUIRED` / `OPS_DRILL_MAX_AGE_HOURS` | `storage/app/drills` / production `true` / `192` | Restore drill JSON report directory, required freshness/success flag and stale threshold (hours) |
| `OPS_AUDIT_ARCHIVE_DIR` | `storage/app/audit-archives` | Default output directory for `audit:archive` (NDJSON + SHA-256 manifest) |
| `DB_PREFIX` | `erik_` | Physical table prefix (`core.erik_*`, `tenant_<id>.erik_*`, Laravel system tables `erik_*`); manifest `table_name` stays logical and Laravel/DDL add the prefix; upgrade an existing database with `php artisan migrate --force` (precheck renames `core.erik_migrations`, compatibility migration `2026_12_26_235000_rename_legacy_tables_to_erik_prefix.php` renames legacy core/tenant/archive tables) |
| `RATE_LIMIT_API_PER_MINUTE` | `120` | `throttle:api` requests per minute per actor (authenticated `user:<id>`, anonymous IP) and route |
| `RATE_LIMIT_LOGIN_PER_MINUTE` | `10` | Login endpoint limit per IP + username + `tenant_code` |
| `RATE_LIMIT_LOGIN_IP_PER_MINUTE` | `30` | Login endpoint limit per source IP |
| `API_SIGNATURE_ENABLED` | `false` | Enable `/api/v1` HMAC-SHA256 signature verification |
| `API_SIGNATURE_SECRET` | empty | Signing secret, **at least 16 characters**; shorter secrets fail closed with 500 `SIGNATURE_MISCONFIGURED` |
| `API_SIGNATURE_TIMESTAMP_HEADER` / `NONCE_HEADER` / `SIGNATURE_HEADER` | `X-Timestamp` / `X-Nonce` / `X-Signature` | Signature header names |
| `API_SIGNATURE_TOLERANCE_SECONDS` | `300` | Timestamp tolerance window (seconds) |
| `API_SIGNATURE_NONCE_TTL_SECONDS` | `600` | Nonce replay record TTL (seconds); multi-node deployments need a shared cache store |
| `API_PAYLOAD_ENCRYPTION_ENABLED` | `false` | Enable payload encryption |
| `API_PAYLOAD_ENCRYPTION_FORCE` | `false` | Force encryption on every `/api/v1` request (clients need no marker header) |
| `API_PAYLOAD_KEY` | empty | 32-byte master key (`base64:` prefix, 64-char hex, raw 32 bytes or plain base64); **must resolve to 32 bytes**, otherwise 500 `PAYLOAD_ENCRYPTION_MISCONFIGURED` |
| `API_PAYLOAD_CIPHER` | `aes-256-gcm` | Supports `aes-256-gcm`, `aes-256-cbc-hmac`, `sm4-cbc`, `zuc-128`, plus `sodium-xchacha20` when the sodium extension is loaded |
| `API_PAYLOAD_ENCRYPTION_HEADER` | `X-Payload-Encrypted` | Request/response encryption marker header (request value `1`/`true` triggers; response writes `1` with `Content-Type: text/plain; charset=UTF-8`) |
| `CACHE_SAFE_STORE` / `CACHE_SAFE_PREFIX` | default store / `safe_cache:` | SafeCache cache store and key prefix |
| `CACHE_SAFE_DEFAULT_TTL` / `CACHE_SAFE_JITTER` | `300` / `60` | Default TTL and TTL jitter (seconds) |
| `CACHE_SAFE_NEGATIVE_TTL` / `CACHE_SAFE_STALE_TTL` | `30` / `300` | Negative cache TTL and stale copy TTL (seconds) |
| `CACHE_SAFE_LOCK_SECONDS` / `CACHE_SAFE_LOCK_WAIT_SECONDS` | `10` / `3` | Mutex lock hold time and wait time (seconds) |
| `CACHE_SAFE_LOCK_PREFIX` | `safe_cache:lock:` | Mutex lock key prefix |
| `H5_API_BASE_URL` | `/api/v1` | H5/PWA client API base URL (injected into `window.__H5_CONFIG__.apiBaseUrl`); set an absolute URL (e.g. `https://api.example.com/api/v1`) for a separate API domain |
| `LLM_TIMEOUT_SECONDS` | `30` | Default LLM request timeout (seconds), clamped 1-120 |
| `LLM_ALLOW_PRIVATE_NETWORKS` | `false` | Explicitly allow loopback/private/intranet LLM `base_url` endpoints (blocked by default; local catalog providers such as Ollama may use loopback) |
| `LLM_MAX_TOKENS` | `1024` | Default max output tokens, clamped 1-32768 |
| `LLM_PROVIDER` | empty | Env fallback provider ID; leave empty to disable fallback (used when the tenant has no default provider) |
| `LLM_PROTOCOL` | `openai` | Fallback protocol: `openai` / `anthropic` / `gemini` |
| `LLM_BASE_URL` / `LLM_MODEL` / `LLM_API_KEY` | empty | Fallback base URL, model and key (`LLM_BASE_URL` and `LLM_MODEL` required; plaintext key in `.env`, never commit it) |
| `BACKUP_PASSPHRASE` | required (script-checked) | Backup encryption passphrase (GPG symmetric); configure script vars `BACKUP_DIR` / `BACKUP_OFFSITE_DIR` etc.; see `.env.example` and `docs/ops/backup-restore.md` |
| `BACKUP_RETENTION_DAYS` / `BACKUP_MIN_KEEP` / `BACKUP_INTERVAL_SECONDS` | `30` / `3` / `86400` | Backup retention days, minimum copies kept and backup loop interval (seconds); `BACKUP_BASEBACKUP` toggles pg_basebackup |
| `BACKUP_ON_START` / `BACKUP_BASEBACKUP` / `BACKUP_VERIFY_AFTER` / `BACKUP_OFFSITE_COMMAND` | `1` / `0` / `1` / empty | Backup immediately on container start, enable pg_basebackup, verify after backup, offsite copy command; `BACKUP_OFFSITE_DIR` is the offsite directory; see `.env.example` comments for `BACKUP_ALLOW_PLAINTEXT`, `BACKUP_DIR` and `PG_BIN` |
| `WAL_RETENTION_DAYS` / `DRILL_INTERVAL_SECONDS` / `BACKUP_EXTRA_DIRS` | `30` / `604800` / empty (Compose default `attachments=/attachments`) | WAL archive retention days, automatic restore-drill interval (seconds), extra directories archived in each batch (`name=path,...` as `<name>.tar.gz`) |
| `NOTIFICATION_LEASE_MINUTES` / `NOTIFICATION_MAX_RETRIES` / `NOTIFICATION_FAILURE_THRESHOLD` / `NOTIFICATION_ESCALATION_WINDOW_DAYS` | `5` / `5` / `5` / `7` (`config/notification.php` defaults) | Notification job lease minutes, max retries (1-5), channel failure alert threshold and escalation window days; backoff `1/5/15/60/240` minutes, batch size 100, daily digest at 08:30 (read only by `config/notification.php`; not listed in `.env.example`) |
| `WECOM_WEBHOOK_URL` / `WECOM_WEBHOOK_SECRET` / `WECOM_TIMEOUT_SECONDS`; `WECHAT_APP_ID` / `WECHAT_APP_SECRET` / `WECHAT_TEMPLATE_ID` / `WECHAT_API_BASE` / `WECHAT_TOKEN_TTL` / `WECHAT_TIMEOUT_SECONDS`; `NOTIFICATION_SMS_DRIVER` / `NOTIFICATION_SMS_ENDPOINT` / `NOTIFICATION_SMS_API_KEY` / `NOTIFICATION_SMS_SIGN` / `NOTIFICATION_SMS_TIMEOUT_SECONDS` | empty / defaults (timeouts 5s, `WECHAT_TOKEN_TTL=7000`, `NOTIFICATION_SMS_DRIVER=http`, `config/notification.php`) | WeCom webhook, WeChat service-account template message and SMS channel settings; unconfigured channels fall back and alert on failure threshold |
| `IMPORT_MAX_BYTES` / `IMPORT_MAX_ROWS` / `IMPORT_TOKEN_TTL_MINUTES` / `IMPORT_PREVIEW_ROWS` | `5242880` (5MB) / `5000` / `15` / `5` (`config/import.php`) | CSV import size/row limits, preview batch token TTL and preview row count; XLSX unsupported (read only by `config/import.php`; not listed in `.env.example`) |
| `DATA_REQUEST_REQUIRE_APPROVAL` | `false` (`config/data_request.php`) | Whether data request processing requires approval evidence; when true, completion without approval evidence is rejected (read by `config/data_request.php`) |
| `MAINTENANCE_PARTITION_MONTHS_AHEAD` / `MAINTENANCE_STORAGE_WARN_TABLE_MB` / `MAINTENANCE_STORAGE_TOP_TABLES` | `2` / `1024` / `15` (`config/maintenance.php`) | Future months pre-created by `maintenance:partitions`, per-table warning threshold and top-table count for `maintenance:storage-report` (read by `config/maintenance.php`; not listed in `.env.example`) |

**Production notes for signing / payload encryption**

- Always run over HTTPS: signing and payload encryption do not replace TLS; they add request-level integrity and confidentiality. Clients and servers must agree on secrets, headers and encryption switches.
- `API_SIGNATURE_SECRET` must be at least 16 characters (32+ random bytes recommended); `API_PAYLOAD_KEY` must resolve to 32 bytes; misconfiguration always fails closed (500) and never degrades to open access. `API_PAYLOAD_KEY` and `ENCRYPTION_KEY` are independent and must not be rotated casually.
- Replay protection relies on `Cache::add`: multi-node/multi-instance deployments must share one cache store (default `CACHE_STORE=database`, or a shared store) and keep node clocks in sync; keep nonce TTL at least as long as the timestamp tolerance (default 600 ≥ 300).
- SafeCache mutexes require a cache store implementing `LockProvider` (array / file / database / redis); multi-node deployments must share the store and lock prefix and use consistent `CACHE_SAFE_*` settings. On lock-wait timeout SafeCache falls back to the stale copy; with no stale copy and `fail_open=true` it loads directly, accepting brief stampede risk.
- `/apidoc` production protection: `APIDOC_AUTH_ENABLE=true` by default and the installer generates a strong `APIDOC_PASSWORD` and `APIDOC_SECRET_KEY` (or block `/apidoc` at the gateway); never expose it with empty credentials on the public internet.
- Sensitive-field encryption depends on `ENCRYPTION_KEY` (32 bytes, `base64:` prefix); see `.env.example` for rate limit, signing, payload encryption, LLM and cache protection variables, and never commit real secrets.
- Tenant-level LLM `api_key` values are encrypted with a key derived from `APP_KEY` (`enc:v1:`): rotating `APP_KEY` makes stored keys undecryptable and returns 500 `LLM_CONFIG_INVALID`, so re-enter keys via the admin API/CLI before rotating; store production keys through the admin API or CLI rather than the `.env` fallback, which is intended for local/demo use.

### Common Commands

| Command | Purpose |
|---------|---------|
| `php artisan automation:scan` | Scan and execute pack automation rules (scheduled every 10 minutes; events via `AutomationEngine`) |
| `php artisan notifications:dispatch` / `notifications:recover-leases` / `notifications:digest` / `notifications:scan-escalations` | Dispatch notifications (every minute), reclaim expired leases, daily 08:30 digest, escalation scan |
| `php artisan retention:scan` | Create `retention_cleanup` todos from B14 `retention.*` rules (no physical deletion) |
| `php artisan pack:validate MOLD` | Validate a pack manifest and its referenced files |
| `php artisan pack:list [--status=published] [--json]` | List the pack catalogue (fixed order, MOLD last) |
| `php artisan feature:list [--tenant=] [--json]` / `feature:set <key> <on\|off> --tenant=` | List/set tenant business kill switches (18 features) |
| `php artisan system:bootstrap [--tenant-code=platform] [--admin-username=admin] [--json]` | First-run bootstrap: platform tenant, platform admin (BASE_PLATFORM_ADMIN) and built-in industry pack publishing; idempotent |
| `php artisan user:reset-password --tenant=<id\|code> --username=<name> [--password=] [--json]` | Reset a tenant user password, clear lockout and force a password change at next login (generates a one-time password when omitted) |
| `php artisan agents:run --tenant=<id\|code> [--agent=] [--trigger=manual]` / `agent:eval [--suite=]` | Run an Agent manually / prompt and red-team eval gate |
| `php artisan pack:preview|install|upgrade|rollback|drift|reconcile|repair|switch|cleanup-archives` | Pack preview/install/upgrade/rollback, drift/reconcile/repair, controlled switch and archive cleanup |
| `php artisan pack:health --tenant=<id\|code> [--json]` | Check installed pack schema/table/index/definition health |
| `php scripts/ops/backup.sh` / `backup-verify.sh` / `restore.sh` / `restore-drill.sh` | Encrypted base backup with WAL archiving (PITR), verification, point-in-time restore and restore drill (`docker/backup` schedules automatically; see `.env.example` and `docs/ops/backup-restore.md`) |
| `php artisan maintenance:partitions [--report] [--ensure --months=2] [--archive-before=YYYY-MM --confirm]` | `core.erik_operation_log` partition report, idempotent future partitions, safe detach/archive (no DROP); scheduled daily |
| `php artisan maintenance:storage-report [--json] [--top=15] [--warn-mb=1024]` | Print top tables, index sizes and threshold warnings; scheduled daily |
| `php artisan maintenance:lifecycle-report [--json] [--fail-on=warn]` | Estimated rows/size and retention guidance for high-growth tables (read-only); daily schedule |
| `php artisan ops:heartbeat [--json]` | Record the scheduler heartbeat (scheduled every minute) for health report and `/metrics` |
| `php artisan ops:health-report [--json] [--fail-on=warn\|critical\|never]` | Health report across database/queue/outbox/heartbeat/backup/partitions/disk/scanner with exit code policy |
| `php artisan audit:export --tenant=<id\|code> [--from=] [--to=] [--result=] [--output=]` | Export B12 audit rows as NDJSON (admin API `/api/v1/admin/audit/export`, permission `admin:audit:read`) |
| `php artisan audit:archive --tenant=<id\|code> [--output-dir=] [--upload-command=] [--json]` | Write NDJSON + SHA-256 manifest (optional WORM/object-lock upload hook; logs `audit.archive`) |
| `php artisan maintenance:prune [--table=notification_outbox\|agent_run\|job_run_state] [--confirm] [--json]` | Prune expired terminal rows in high-growth tables (dry-run by default; logs `maintenance.prune`) |
| `bash scripts/security/security-check.sh` | Local security gate: secret scan + `composer audit --no-dev` + CycloneDX SBOM (`build/sbom.cdx.json`) |
| `php artisan migrate --force` | Run migrations (including legacy `erik_` prefix upgrade precheck and table renames) |
| `php artisan pack:publish MOLD --pack-version=1.0.0` | Publish a validated pack into `core.erik_pack_registry` |
| `php artisan llm:providers [--json]` | List built-in LLM providers, protocols and sample models |
| `php artisan llm:configure --tenant=<id\|code> --provider=<id> [--base-url=] [--api-key=] [--model=] [--protocol=] [--default] [--disable] [--json]` | Configure a tenant LLM provider (key encrypted at rest and never printed; omit `--api-key` to keep the existing key) |
| `php artisan llm:test --tenant=<id\|code> [--provider=<id>]` | Send a minimal ping to the configured provider and print the result |
| `php artisan test` | Run the test suite (same as `composer test`) |
| `php artisan route:list` | List registered routes (including all `/api/v1` business APIs and `/apidoc`) |
| `composer analyse` / `composer lint` | PHPStan static analysis and Pint style check |
| `composer validate` | Validate `composer.json` metadata and dependency declarations (`composer.lock` is committed for reproducible builds) |
| `php scripts/obfuscate-release.php [output-dir]` | Generate the release build directory (default `build/obfuscated`) and `build-manifest.json` |
| `curl http://127.0.0.1:8000/healthz` | Liveness probe (database / queue / storage); use `ops:health-report` or `/metrics` for full health |
| `curl -H "Authorization: Bearer <token>" http://127.0.0.1:8000/metrics` | Prometheus operational metrics (requires `OPS_METRICS_TOKEN`; `?format=json` returns JSON) |

> Current release v1.15.1: i18n limitation fixes (English `packs/<pack>/i18n/en.json` dictionaries and `prompts/en/*.md` for industry-pack metadata and prompts, English config comments, complete zh_CN Laravel validation/framework messages, reactive H5 switching and on-demand Chinese dictionary chunk, main bundle 193KB→162KB); previous release v1.15.0: i18n (English base + zh_CN translations, X-Locale/user locale preference, H5 and admin switching), deletion governance with secondary confirmation (business records soft-delete by default, admin:data:destroy hard delete, partners/dictionary/work calendar disable or soft delete for non-super users, attachment/draft confirmation), order locking and freeze actions (423 write protection for frozen records); previous release v1.14.0: seven new industry packs (14 packs / 241 tables) and full defect-fix batch (state-machine write protection and approval-to-transition loop, attachment/approval/LLM/MFA security fixes, H5 fixes and rebuild, Nginx `/h5` and `/apidoc` HTTP login, restore default privileges and WAL archive monitoring, backup/drill reliability, fresh-environment test fixes); previous release v1.13.0: security and operations fix batch (production-safe installer defaults and DB runtime role separation, record-level attachment authorization, LLM SSRF hardening, authenticated /apidoc by default, tenant-scoped notification/pack idempotency, approval concurrency locks, MFA/login session hardening, WAL retention and log rotation, backup healthcheck and automatic drills, Prometheus target fix, CORS config, H5 approval-center and presigned-upload fixes, reproducible builds); previous v1.12.0: forced password change and `user:reset-password` recovery command, LLM `base_url` private/metadata address guard with redirects disabled, B17 partner contact fields encrypted at rest, configurable H5 client API base URL (`H5_API_BASE_URL`) plus H5/admin fixes, and a CI H5 typecheck/test/build job; `install.sh` + `php artisan system:bootstrap` remain available and README and the static site are updated; the static site keeps only public product, feature, installation and usage information.

## Code Comments and Quality Conventions

- **Types and static analysis**: PHP code uses strict types and full type declarations with PHPDoc; `composer analyse` runs PHPStan level 6 (larastan, 0-error target).
- **Style**: `composer lint` runs Laravel Pint; naming, short array syntax and import order match the existing codebase.
- **Testing**: PHPUnit 12 with `tests/Unit` and `tests/Feature`; code changes come with tests, and existing tests are not modified to dodge failures.
- **Comment policy**: comments explain the "why" — constraints, boundaries, non-obvious decisions and `shortcut:` limits — never restate code. Never put secrets, passwords, plaintext copyright URLs or other sensitive data in comments.
- **Release build test**: `tests/Feature/ReleaseObfuscationTest.php` runs `scripts/obfuscate-release.php` into a temp directory and checks the `build-manifest.json` fields and that obfuscated PHP has no comments left.

## Release Obfuscation and Build

```bash
php scripts/obfuscate-release.php [output-dir]   # default build/obfuscated; --help for usage
```

- **Read-only source**: the script only reads the source tree and writes to the output directory; it refuses the source root or a non-empty output directory. Composer dependencies must be installed first (the script loads dependencies through `vendor/autoload.php`).
- **Copied paths**: `app`, `bootstrap`, `config`, `database`, `packs`, `public`, `resources`, `routes`, `artisan`, `composer.json` (and `composer.lock` when present), `README.md`, `README.en.md`, `LICENSE`, `NOTICE`; excludes `tests`, `docs`, `site`, `vendor`, `.env`, `docker` and build artifacts. The output does not include `vendor`; run `composer install --no-dev` when deploying it.
- **Obfuscation method**: PHP files under `app`, `bootstrap`, `config`, `database` and `routes` go through the tokenizer to strip `T_COMMENT` / `T_DOC_COMMENT` and collapse whitespace, then each is syntax-checked with `php -l`; all other files are copied unchanged.
- **Build manifest `build-manifest.json`**: records `generated_at`, `php_version`, per-file `source_sha256` / `output_sha256` / `obfuscated`, the `obfuscated_php_files` count.
- **Strength limit**: this is light obfuscation (comment and whitespace removal), not strong encryption or DRM. For stronger protection, integrate ionCube Loader, Swoole Compiler or YakPro-PO into the release pipeline, or deploy compiled artifacts; the open-source code remains Apache-2.0 and obfuscation does not change license obligations.

## Copyright and License

**Copyright © 2026 erik · <https://erik.xyz> · Apache-2.0**

- **Commercial licensing**: For commercial licensing, closed-source deployment or custom support, contact erik@erik.xyz.

- Code and documentation in this project are open source under [Apache-2.0](LICENSE).
- Repository contents (`app/`, `packs/`, `docs/`, `site/`, `tests/`, etc.) are licensed under Apache-2.0 unless otherwise stated in the file.
- The root [`NOTICE`](NOTICE) states the project name, `Copyright (c) 2026 erik`, <https://erik.xyz> and the Apache-2.0 notice, and is copied into release builds.
- `composer.json` `homepage` and `authors` (erik <erik@erik.xyz>) carry the same attribution metadata.
- Third-party dependencies follow their own licenses; see `site/assets/js/THREE-LICENSE.txt` for the three.js license.

## Documentation

- Architecture / features / request lifecycle / lifecycle diagrams: `docs/diagrams/zh/` and `docs/diagrams/en/` (the embedded SVGs above)
- Operations guides: `docs/ops/backup-restore.md` (backup/PITR/restore drill), `docs/ops/partitioning.md` (operation-log partitioning and storage report), `docs/ops/feature-switches.md` (business kill switches), `docs/ops/observability.md` (health/metrics/alerts), `docs/ops/security.md` (MFA/scanner/audit export/security gate) and `docs/ops/data-lifecycle.md` (high-growth table lifecycle); `docs/ops/runbooks.md` (on-call/release rollback/incident/security), `docs/ops/performance.md` (k6 load and capacity baseline), `docs/ops/uat.md` (UAT and go-live checklist); monitoring/alerting/dashboard templates live in `deploy/monitoring/`
- `docs/industry-packs/01-模具行业包.md` ~ `docs/industry-packs/14-服装行业包.md` (MOLD shown last): complete configuration for the fourteen industry packs
- Development planning, detailed functional design and the development task plan (`docs/通用底座-项目规划与功能拆分.md`, `docs/design/`, `docs/开发任务规划.md`) remain repository-only and are not published to the static site; the bilingual site (`site/`) publishes only the public product overview, features, one-click installation and usage guides, maintained on `main`: <https://github.com/erikwang2013/ai-industry>
- API docs: open `/apidoc` while the app is running (enable auth or block it at the gateway in production)
- Related repository: [`../ai-industry-saas`](../ai-industry-saas) (multi-platform edition: DingTalk / WeCom / Feishu)
