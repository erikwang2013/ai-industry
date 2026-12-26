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
- **Documentation and site**: documentation (plan, detailed design, development task plan and seven pack configurations), code and the bilingual static site (`site/`) are maintained together on `main`.
- **Status (v1.2.0, 2026-12-26)**: P1 foundation closed out and P2 core engines landed (backend service layer). Delivered: auth and account security (Sanctum tokens, password policy and history, lockout, unified error envelope, `/api/v1` versioned routing), RBAC/data scope/field masking/Gate, pack DDL generation and declarative migrations, PackInstaller preview/install/activate (advisory lock, B18 idempotency, transactional compensation), B14 config and B19 dictionaries, dynamic forms, state machine Guard DSL, RecordService unified writes, approval framework, work calendar, attachment service, API hardening (rate limits, HMAC signature replay guard, payload encryption, tenant freeze/terminate gates) and SafeCache; integrated erikwang2013/security-php, encryptable (sensitive-field encryption), encryption and apidoc-php (`/apidoc` API docs); code-layer AES-256-GCM encrypted copyright watermark (`App\Support\Copyright`) and release obfuscation build script (`scripts/obfuscate-release.php`). Automation/notification engines, HTTP API controllers beyond auth, Filament admin and Vue 3 H5, remaining packs and upgrade/switch/override layers continue per the task plan.
- **Out of scope**: microservice decomposition, message middleware, native apps, and mini programs/SSO in phase one.

## Architecture

<img src="docs/diagrams/en/architecture.svg" alt="AI Industry architecture diagram: clients, HTTPS/Nginx, Laravel 13 middleware chain, domain services, PostgreSQL 16 and security components" width="980">

- **Clients and entry**: PC admin Filament (Livewire/Blade + Widgets + ECharts) and mobile H5/PWA (Vue 3 + TypeScript + Vite) are planned (dashed in the diagram) and enter Laravel 13 (php-fpm) through HTTPS / Nginx (TLS termination, reverse proxy); API clients (H5, third-party services, integrations) use `/api/v1`.
- **API v1 middleware chain**: RequestId → security-php → AuditContext / DenialAudit → `throttle:api` → `api-signature` (optional) → `api-encrypt` (optional) → `auth:sanctum` → `tenant` → RBAC / FieldMasker → Controller V1 → Service layer; see [Request lifecycle](#request-lifecycle).
- **Modular monolith**: one repository, layered into common core / industry pack definitions / business API / Filament admin / mobile H5 / automation / Agent / notifications; no service decomposition.
- **Domain services**: single write entry, single transaction boundary, append-only B12 audit; delivered: Auth V1/RBAC, Pack engine (DDL/migration/install-activate), Config B14/Dictionary B19, Form, Flow/Guard DSL, RecordService (B18 idempotency/optimistic lock/events), Approval, Calendar, Attachment, Audit B12, SafeCache.
- **Multi-tenancy and industry isolation**: the `core` schema holds generic tables B1-B20 and industry pack metadata; each tenant's `tenant_<id>` schema holds business tables for the current industry pack; switched/upgraded schemas are archived as read-only `archive_<tenant_id>_<timestamp>` schemas.
- **Storage and async**: PostgreSQL 16 (business + B12 + B18 + domain events committed in one transaction); form attachments (≤20MB) go to a local mounted volume, design files and large files go to [oss](https://github.com/erikwang2013/oss) or [MinIO](https://github.com/minio/minio) (S3-compatible, signed download URLs, traceable versions); Queue Worker / Laravel Schedule are planned (dashed in the diagram) for scheduled scans, notifications, Agents and pack install/migration.
- **Deployment**: Docker Compose (nginx + php-fpm + queue worker + postgres + oss/MinIO), starting from a single 4C8G / 100GB host; HTTPS is mandatory (H5 camera scanning requires a secure context).
- **Runtime and consistency**: database locks for task locks, no Redis; every write command has a single PostgreSQL transaction boundary (business tables + B12 audit + B9 outbox + B18 idempotency record + queue jobs committed together), with no external network calls inside transactions; write APIs support `Idempotency-Key` replay, queues and outbox use lease claims and expired-lease reclaim, external side effects are at-least-once, and long-running flows roll back per a compensation list.
- **Security and platform components**: erikwang2013/security-php (WAF and security headers), encryptable (sensitive-field encryption), encryption (used by `App\Support\Copyright`), apidoc-php (`/apidoc`); `App\Support\Copyright` stores the encrypted copyright watermark via AES-256-GCM in code (not comments), and `scripts/obfuscate-release.php` performs the release build obfuscation.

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
| AI | Laravel HTTP client for LLM calls (Anthropic / OpenAI-compatible, switched by environment variables), JSON Schema-validated structured output; industry packs define Agents/prompts/schemas |
| Deployment & ops | Docker Compose + Nginx + Let's Encrypt + structured logs + `/healthz` + daily backups; release builds in [Release obfuscation and build](#release-obfuscation-and-build) |

## Feature Design

<img src="docs/diagrams/en/features.svg" alt="AI Industry feature design diagram: delivered backend capabilities and in-progress/planned capabilities grouped by domain" width="980">

**Delivered (backend services, 13 items)**: auth and account security; RBAC / data scope / field masking / Gate; industry pack engine; B14 config / B19 dictionaries; dynamic forms; state machine / Guard DSL; RecordService unified write entry; approvals; work calendar; attachment service; API hardening; SafeCache; platform security and copyright protection (security-php, encryptable, encryption, apidoc-php, `App\Support\Copyright`, `scripts/obfuscate-release.php`).

**In progress / planned (7 items)**: automation engine; notification engine / message center; business HTTP API controller layer (`/api/v1` resource endpoints beyond auth); Filament + Vue 3 H5; upgrade / switch / override layers (P4); remaining six industry packs (P5); Agents / dashboards / Q&A (P3).

## Request Lifecycle

<img src="docs/diagrams/en/request-lifecycle.svg" alt="AI Industry request lifecycle diagram: middleware order, error paths and single transaction boundary from client to unified response envelope" width="980">

### Middleware order

1. **Global prepend**: `RequestId` (validate or generate `X-Request-Id` and echo it on responses, including exceptions) → `security-php` `SecurityMiddleware` (WAF and security headers before routing and auth, so blocked requests never touch the database).
2. **Global append**: `AuditContextMiddleware` (audit context: IP / terminal / source) → `DenialAuditMiddleware` (records 401/403/423 denials into B12 audit).
3. **`/api/v1` route group** (`routes/api.php`): `throttle:api` → `api-signature` → `api-encrypt`, with `auth:sanctum` → `AuditIdentityMiddleware` → binding and authorization (`SubstituteBindings` → `Authorize`) sorted by priority. Priority is defined in `bootstrap/app.php`: throttling before signature, signature before payload crypto, authentication after crypto, and `AuditIdentityMiddleware` right after authentication.
4. **Login route**: `POST /api/v1/auth/login` adds `throttle:login` and `throttle:login-ip`; it has neither `auth:sanctum` nor `tenant` (the login request resolves the tenant by `tenant_code`).
5. **Authenticated routes**: `POST /api/v1/auth/logout`, `POST /api/v1/auth/logout-all`, `GET /api/v1/me` and `PUT /api/v1/me/password` carry `auth:sanctum` + `tenant`; `tenant` resolves the active binding (`tenant_<id>` / `pack_id` / `pack_version`), returning 403 `TENANT_TERMINATED` for terminated tenants, 403 `TENANT_NOT_FOUND` when missing, and 423 `TENANT_FROZEN` for write methods (POST/PUT/PATCH/DELETE, with `/api/v1/auth/*` exempted) on frozen tenants.
6. **Business handling**: RBAC / FieldMasker permission and data-scope checks → Controller V1 validation (422) → Service layer writes inside a single PostgreSQL transaction (business tables + B12 audit + B18 idempotency + domain events).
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
| 403 | `TENANT_TERMINATED` / `TENANT_NOT_FOUND` | Tenant terminated / tenant not found |
| 423 | `TENANT_FROZEN` | Write request on a frozen tenant (`/api/v1/auth/*` exempted) |
| 403 | `FORBIDDEN` | RBAC / data-scope denial (also recorded as denied-access audit) |
| 422 | `VALIDATION_FAILED` | Request validation failed; `errors` lists field details |
| 401 / 422 / 423 | `INVALID_CREDENTIALS` / `PASSWORD_POLICY_VIOLATION` / `PASSWORD_REUSED` / `INVALID_OLD_PASSWORD` / `ACCOUNT_LOCKED` / `TENANT_INACTIVE` etc. | Auth and account-security business errors (rendered uniformly by `AuthException`) |

### Unified response envelope

- Success: `{"code": 0, "message": "ok", "data": ..., "request_id": "..."}`
- Failure: `{"code": "ERROR_CODE", "message": "...", "errors": {...}, "request_id": "..."}` (`errors` appears for validation-type errors only)

## Lifecycle

<img src="docs/diagrams/en/lifecycle.svg" alt="AI Industry lifecycle diagram: industry pack/tenant binding lifecycle, business record lifecycle and P0-P6 delivery phases" width="980">

### Industry pack / tenant binding lifecycle

`provisioning` (tenant created, pack not yet selected; admin onboarding wizard is P4 planned) → `preview` (install preview: DDL / resources / conflicts; `PackInstaller::preview` delivered) → `installing` (single transaction, advisory lock, B18 idempotency, compensation rollback; `install` delivered) → `active` (binding active, read/write, `tenant_<id>` in service; `activate` delivered) → `frozen` (read-only, writes return 423, pre-state for upgrade / controlled switch; P4 planned, freeze gate delivered) → `archived` (`archive_<tenant>_<ts>` read-only, `archive_reader` queries; SchemaManager archive support delivered) → `retention cleanup` (retention expired, approved cleanup and deletion proof B16; P4 planned).

### Business record lifecycle

`create` (validate + RBAC/FieldMasker, `version = 1`, B12 audit and domain events, B18 `Idempotency-Key`) → `update / transition` (update checks optimistic lock `version`; transition evaluates the state machine Guard DSL with optional approval gate and domain events; conflicts or illegal transitions roll back the transaction) → `softDelete` (`record_status` marks logical deletion, B12 audit and B18 key, still queryable for audit) → archive / read-only (read-only when frozen or archived, `archive_reader` queries; retention cleanup P4 planned). All write paths are delivered by `RecordService`, and SchemaManager supports archive read-only access.

**Cross-cutting**: append-only B12 audit (writes + denials); B18 idempotency replays the first result; domain events commit with the transaction; optimistic locking prevents concurrent overwrites.

### Delivery phases P0 → P6

| Phase | Status |
|------|------|
| P0 Scope / security baseline | Closed |
| P1 Foundation | Closed |
| P2 Core engines | Landed (backend service layer) |
| P3 Agents / dashboards / Q&A | In progress / planned |
| P4 Onboarding / switch / overrides | In progress / planned (preview/install/activate and archive read-only delivered) |
| P5 Remaining six industry packs | Planned (P1-PACK-01 MOLD draft validated) |
| P6 Integration / trial run / acceptance | Planned |

## Launch Industry Packs

| No. | Industry pack | Pack ID | Main object (key) | Document |
|------|--------|--------|------------------|------|
| 01 | Mold | MOLD | Mold number (mold_no) | [`docs/industry-packs/01-模具行业包.md`](docs/industry-packs/01-模具行业包.md) |
| 02 | Textile | TEXT | Fabric/order number (fabric_no/order_no) | [`docs/industry-packs/02-纺织行业包.md`](docs/industry-packs/02-纺织行业包.md) |
| 03 | 3C | CONS | Work order number (work_order_no) | [`docs/industry-packs/03-3C行业包.md`](docs/industry-packs/03-3C行业包.md) |
| 04 | Charger | CHGR | Batch number (batch_no) / order number | [`docs/industry-packs/04-充电器行业包.md`](docs/industry-packs/04-充电器行业包.md) |
| 05 | Lighting | LIGHT | Order number (order_no) / product model | [`docs/industry-packs/05-照明灯具行业包.md`](docs/industry-packs/05-照明灯具行业包.md) |
| 06 | Furniture | FURN | Order number (order_no) | [`docs/industry-packs/06-家具行业包.md`](docs/industry-packs/06-家具行业包.md) |
| 07 | Design | DSGN | Project number (project_no) | [`docs/industry-packs/07-设计行业包.md`](docs/industry-packs/07-设计行业包.md) |

Each pack follows the same template: industry positioning, end-to-end workflows and state machines, data table dictionary (D series, mapped to generic support tables B), roles and entry points (R series), forms and cards (F series), automation triggers (A series), AI Agents (G series), dashboards and AI Q&A (DB series), coding rules/dictionaries/sample data, poka-yoke rules (PY series), onboarding and acceptance checklist, industry default parameters and decisions, dedicated phase-two extensions, and repository landing gaps.

## Core Features

| Module | Main capabilities |
|------|----------|
| Industry pack engine | Pack registration/versioning/signing, compatibility checks, install preview (DDL/resource list), transactional install with compensating rollback, tenant override layer, upgrades, controlled switching, read-only archives, health checks |
| Admin industry onboarding | Filament wizard: create tenant → choose pack → preview → parameters → approval → create tenant schema tables and resources → initial import → self-check → activate |
| Controlled switching and upgrades | Request → impact report → approval → freeze → snapshot/export → archive old schema as read-only → install target pack → data mapping → verification → activate → audit → retention cleanup |
| Common core | Tenants/users/organizations, RBAC + row-level scope + dynamic authorization, generic tables B1-B20, append-only audit logs, notification center, approval center, work calendar, dictionaries/coding, data requests and destruction |
| Automation and workflows | State machines, event hooks + Laravel Schedule scans, reminders/escalation/digests/silence, idempotency keys and first-result replay for writes, single transaction boundary and interruption rollback, queue/outbox lease recovery, optimistic locking |
| AI Agents and Q&A | In-process controlled service tool layer, JSON Schema validation, write-back allowlist, human confirmation gate, run records and feedback, management AI Q&A with cited records |
| Dashboards | Filament Widgets + ECharts dynamic dashboard queries |
| Data governance and security | Attachment and design file protection (authenticated downloads/watermarks/audit), data classification and masking, retention and destruction, backup and restore, host/database hardening, LLM data minimization, prompt injection protection |
| API security and cache protection | Named rate limits (`api` / `login` / `login-ip`, 429 + `Retry-After`), HMAC-SHA256 signature and nonce replay guard, request/response payload encryption, tenant freeze/terminate gates; SafeCache against stampede (mutex + double-check + stale fallback), penetration (negative cache) and avalanche (TTL jitter + stale copy) |
| Mobile H5/PWA | Metadata-driven dynamic forms/task cards, my todos, in-app message center, scanning, photo upload, retroactive entry, profile and account security |

### Hardening and security

- **Rate limits**: `RateLimitServiceProvider` registers `api` (per actor + route: `user:<id>` for authenticated users, `ip:<ip>` for anonymous, default 120/min), `login` (per IP + username + `tenant_code`, default 10/min) and `login_ip` (per source IP, default 30/min); over-limit requests return 429 `RATE_LIMITED` with the `Retry-After` header passed through.
- **Request signing and replay guard**: `ApiSignatureMiddleware` / `config/api_security.php`, off by default; when enabled, HMAC-SHA256 covers method, URI, timestamp, nonce and raw body hash; a secret shorter than 16 chars fails closed (500 `SIGNATURE_MISCONFIGURED`); nonces are cached only after the HMAC passes, and replays return 409 `REPLAY_DETECTED`.
- **Payload encryption**: `ApiPayloadCipher` + `ApiPayloadEncryptionMiddleware`, off by default; base64 ciphertext request bodies are decrypted and replace request input, responses are encrypted as base64 with `X-Payload-Encrypted: 1`; exception responses (including signature errors) also pass through `maybeEncryptResponse`; misconfiguration fails closed.
- **Tenant gates and denial audit**: terminated/missing tenants return 403, write requests on frozen tenants return 423 (`/api/v1/auth/*` exempted); 401/403/423 denials are written to B12 by `DenialAuditMiddleware`.
- **SafeCache**: `SafeCache::remember($key, $loader, $options)` wraps Cache Aside; per-key mutex (`lock_prefix + key`) with double-check inside the lock; on lock-wait timeout it re-checks the main entry, then falls back to the stale copy, then computes directly when `fail_open` is on (otherwise throws `CacheLockTimeoutException`); `null` results are cached as a negative entry (default 30s); TTL jitter (default 60s) and stale copy (default 300s); lock 10s, wait 3s; options `ttl/jitter/negative_ttl/stale_ttl/lock_seconds/lock_wait_seconds/store/fail_open`, configured in `config/cache_safe.php`.
- **Sensitive data and API docs**: encryptable encrypts `SysUser.mobile/email` and `SysTenant.contact_phone/contact_email` (column-widening migration + `ENCRYPTION_KEY`); security-php security headers; apidoc-php serves `/apidoc`, which production must protect with auth or a gateway block.
- **Copyright protection**: code-layer AES-256-GCM encrypted watermark in `App\Support\Copyright` (not comments) and the release obfuscation build `scripts/obfuscate-release.php`; see [Copyright and license](#copyright-and-license) and [Release obfuscation and build](#release-obfuscation-and-build).
- **Supply chain**: `composer audit --no-dev` is part of CI and local checks.

### Current implementation status (v1.2.0)

**Delivered backend services**
- Auth & account security: login/password change/logout/logout-all, Sanctum 8h tokens, password policy (≥10 chars with 3 of 4 categories) and last-3 history, 5-attempt lockout for 30 minutes, B12 audit, unified error envelope.
- Permissions: RBAC (archetype defaults + explicit grants union), DataScope (all/self/owner_or_org/org_tree/dynamic), FieldMasker, Laravel Gate integration and denied-access audit.
- Pack engine: `pack:validate` / `pack:publish`, field type mapping, deterministic DDL generation, declarative migration runner, `PackInstaller::preview/install/activate` (advisory lock, B18 idempotency key, transactional compensation, asset/definition/role/dictionary/coding-rule writes).
- Common core: B14 `ConfigService` (tenant/pack scope, versioning, effective time, audit) and B19 `DictionaryService` (reference and source protection).
- Workflow engines: dynamic form schema/validation/conditional visibility/action registry, state machine and Guard DSL (optimistic locking, approval gates, domain events), `RecordService` unified write entry (single transaction boundary, B18 idempotent replay, audit), approval framework (routing, approve/reject/transfer/withdraw, timeout reminders), work calendar and threshold service, attachment service (allowlist/size/count, presign, short-lived download, soft delete).
- API hardening: named rate limits (`api` / `login` / `login-ip`), HMAC-SHA256 request signing and nonce replay guard (off by default), payload encryption (off by default; AES-256-GCM / AES-256-CBC-HMAC / SM4-CBC / ZUC-128 / sodium-xchacha20), tenant terminate/freeze/missing gates (403/423) with denial audit, exception responses that attach `request_id` and encrypt for encrypted requests.
- Cache protection: `SafeCache` (mutex + double-check + stale fallback, negative cache, TTL jitter, stale copy, configurable options).
- Platform enhancements: security-php middleware and security headers, encryptable sensitive-field encryption (`SysUser.mobile/email`, `SysTenant.contact_phone/contact_email` with column widening migration), apidoc-php API docs (`/apidoc`); versioned API directories (`routes/api/v1.php`, `app/Http/Controllers/Api/V1`, `app/Domain/Auth/V1`); `App\Support\Copyright` encrypted copyright watermark and `scripts/obfuscate-release.php` release obfuscation build; root `NOTICE` and `composer.json` homepage/authors metadata.

**In progress**: automation engine, notification engine and message center, business HTTP API controllers (beyond auth), Filament admin and Vue 3 H5, upgrade/controlled switch/override layers (P4), the remaining six packs (P5).

**Quality gates**: 454 automated tests (9437 assertions), PHPStan level 6 (0 errors), Pint, CI dependency audit.

## Project Structure

```
ai-industry/
├── app/
│   ├── Console/Commands/        # pack:validate / pack:publish
│   ├── Domain/                  # domain service layer (modular monolith core)
│   │   ├── Api/                 # ApiPayloadCipher payload encryption
│   │   ├── Approval/            # approval framework (routing/actions/transfer/withdraw/timeout)
│   │   ├── Attachment/          # attachment service (allowlist/presign/short-lived URL/soft delete)
│   │   ├── Audit/               # audit context, OperationLogger, redaction
│   │   ├── Auth/                # V1 auth (login/password/logout) and RBAC/DataScope/FieldMasker/Gate
│   │   ├── Cache/               # SafeCache (stampede/penetration/avalanche guards)
│   │   ├── Calendar/            # work calendar and timeout threshold service
│   │   ├── Config/              # B14 ConfigService and B19 DictionaryService
│   │   ├── Flow/                # state machine, Guard DSL, domain events
│   │   ├── Form/                # dynamic form schema/validation/visibility/actions
│   │   ├── Meta/                # metamodel (field type mapping, form schema)
│   │   ├── Pack/                # pack validation/DDL generation/migration/PackInstaller
│   │   ├── Record/              # RecordService write entry (B18 idempotency/optimistic lock)
│   │   ├── Storage/             # object storage adapters (oss / MinIO)
│   │   └── Tenancy/             # tenant context, TenantContextMiddleware, SchemaManager, EntityRegistry
│   ├── Http/
│   │   ├── Controllers/Api/V1/  # /api/v1 auth controller (AuthController)
│   │   ├── Middleware/          # RequestId, signature, payload crypto, audit, tenant middleware
│   │   ├── Requests/Api/V1/     # form request validation
│   │   └── Responses/           # ApiResponse unified response envelope
│   ├── Models/                  # B1-B20 generic tables and platform Eloquent models
│   ├── Providers/               # App / Authorization / RateLimit service providers
│   └── Support/Copyright.php    # AES-256-GCM encrypted copyright watermark (code, not comments)
├── bootstrap/                   # app bootstrap: middleware priority/aliases, exception rendering, providers
├── config/                      # api_security, rate_limit, cache_safe, security, apidoc, audit, pack, rbac, database, encryptable, ...
├── database/migrations/         # core schema B1-B20, Sanctum, password history, encrypted column widening
├── docs/
│   ├── design/                  # 00-04 detailed functional design
│   ├── industry-packs/          # 01-07 complete industry pack configurations
│   ├── pet/                     # Xiaoye bilingual asset sets
│   ├── diagrams/                # README architecture/features/request-lifecycle/lifecycle SVGs (zh / en)
│   ├── 开发任务规划.md
│   └── 通用底座-项目规划与功能拆分.md
├── packs/mold/                  # mold pack declarative definitions (manifest/entities/states/...)
├── public/                      # web entry (index.php, etc.)
├── resources/                   # views and frontend asset placeholders
├── routes/
│   ├── api.php                  # /api group: throttle:api + api-signature + api-encrypt + v1 prefix
│   ├── api/v1.php               # /api/v1 login and auth:sanctum + tenant routes
│   ├── console.php              # scheduled tasks / console routes
│   └── web.php                  # web routes
├── scripts/obfuscate-release.php # release build: copy runtime files, strip comments/whitespace, php -l, build-manifest.json
├── site/                        # bilingual static site (features/releases/install/usage, ...)
├── tests/                       # Unit + Feature (PHPUnit 12)
├── docker/                      # Dockerfile, nginx, php, worker, scheduler, oss config
├── docker-compose.yml           # nginx + app + worker + scheduler + postgres + oss
├── composer.json / composer.lock
├── phpstan.neon / phpunit.xml
├── NOTICE / LICENSE / README.md / README.en.md
└── .env.example
```

## Project Pet · Xiaoye

<img src="docs/pet/en/xiaoye-onduty.svg" width="150" alt="Xiaoye on duty">

**Xiaoye (小业)** is the project pet of AI Industry, a little bee on duty in the hive: the common core is the hive, industry packs are the honeycomb cells, and seven industry workflows revolve around the same center. Its five states change with platform scenarios, and its twelve expressions react to your clicks. On the [project site](https://package.erik.xyz/ai-industry/) it is the hero on the landing page, the inspector on the 404 page, and the back-to-top button with only the pet image and no text. Chinese and English each have an independent asset set (`docs/pet/zh/` and `docs/pet/en/`).

| On duty `(⌐■_■)` | Selecting `(・_・)?` | Inspecting `(⊙_⊙)` | Migrating `(￣▽￣)ノ` | Alarmed `(>_<)!` |
|---|---|---|---|---|
| <img src="docs/pet/en/xiaoye-onduty.svg" width="80" alt="On duty"> | <img src="docs/pet/en/xiaoye-selecting.svg" width="80" alt="Selecting"> | <img src="docs/pet/en/xiaoye-inspecting.svg" width="80" alt="Inspecting"> | <img src="docs/pet/en/xiaoye-migrating.svg" width="80" alt="Migrating"> | <img src="docs/pet/en/xiaoye-alarmed.svg" width="80" alt="Alarmed"> |
| Platform standby, core and pack bindings consistent | Choose industry in admin, preview then apply | Verify tenant schema, permissions and audit | Controlled switch, old schema archived read-only | Block illegal migration and unauthorized write-back |

Twelve expressions: smile, joy, cry, depressed, terrified, angry, coquettish, cute, pleasing, knocking, facepalm, tongue (`docs/pet/en/expressions/`).

## Applicable Industries

Seven launch packs, each independently enabled:

1. **Mold**: injection/die-casting/stamping/blow molding mold manufacturing, mold-number key, design-procurement-machining-outsourcing-delivery full flow
2. **Textile**: weaving/dyeing/finishing, fabric/order number key, sampling-procurement-weaving-dyeing-inspection-shipping
3. **3C**: consumer electronics/accessories/smart hardware manufacturing, work-order key, NPI-BOM-procurement-IQC-SMT/assembly-testing-shipping-ECN/traceability
4. **Charger**: power adapters/chargers/fast charging/wireless charging, batch key, spec review-procurement-IQC-assembly-burn-in/safety-shipping-certification traceability
5. **Lighting**: LED luminaires/commercial/outdoor/residential lighting, order key, design selection-procurement-assembly-burn-in/optoelectronic testing-shipping-engineering installation
6. **Furniture**: custom/panel/solid wood/upholstered furniture, order key, measurement-orders cutting-edge banding-drilling-painting/assembly-packaging-delivery/installation
7. **Design**: brand/graphic/industrial/spatial/UI design services, project key, opportunity pitch-contract-project initiation-design review-delivery acceptance-collection

More industries (hardware, packaging, medical devices, apparel, etc.) can be added following the industry pack specification.

## Installation and Usage

### Requirements

- PHP 8.5 (with `pdo_pgsql`) and Composer
- PostgreSQL 16
- Docker Engine + Compose v2 (recommended)
- Object storage: [oss](https://github.com/erikwang2013/oss) or [MinIO](https://github.com/minio/minio) (S3-compatible)

### Start with Docker Compose (recommended)

1. Prepare environment variables (never commit `.env`):

```bash
cp .env.example .env
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
sed -i "s|^ENCRYPTION_KEY=.*|ENCRYPTION_KEY=base64:$(openssl rand -base64 32)|" .env
# fill in OSS_ACCESS_KEY_ID and OSS_SECRET_ACCESS_KEY in .env
```

2. Build and start nginx, app, worker, scheduler, postgres and oss:

```bash
docker compose up -d --build
curl -fsS http://127.0.0.1:8000/healthz
```

The first build compiles oss (about 10 minutes). After startup, follow [docker/README.md](docker/README.md) to initialize the oss admin password, S3 keys and bucket; to use MinIO instead, set `OBJECT_STORAGE_DISK=minio` and `MINIO_*` with no code changes. Run container commands via `docker compose exec app php artisan ...`.

### Run Locally

```bash
composer install
cp .env.example .env
php artisan key:generate
# generate a 32-byte sensitive-field encryption key (AES-256-GCM)
sed -i "s|^ENCRYPTION_KEY=.*|ENCRYPTION_KEY=base64:$(openssl rand -base64 32)|" .env
# prepare the PostgreSQL database per .env (defaults: ai_industry / ai_industry)
php artisan migrate --force
php artisan serve --host=127.0.0.1 --port=8000
curl -fsS http://127.0.0.1:8000/healthz
```

For local development, run `php artisan queue:work` and `php artisan schedule:work` in separate terminals. API docs are served under `/apidoc` by default; auth endpoints live under `/api/v1/auth/*` and `/api/v1/me`.

### Environment variables and security configuration (API hardening / cache protection)

All variables below have templates in `.env.example`; rate limits and SafeCache are on by default, while request signing and payload encryption are off by default.

| Variable | Default | Description |
|------|--------|------|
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

**Production notes for signing / payload encryption**

- Always run over HTTPS: signing and payload encryption do not replace TLS; they add request-level integrity and confidentiality. Clients and servers must agree on secrets, headers and encryption switches.
- `API_SIGNATURE_SECRET` must be at least 16 characters (32+ random bytes recommended); `API_PAYLOAD_KEY` must resolve to 32 bytes; misconfiguration always fails closed (500) and never degrades to open access. `API_PAYLOAD_KEY` and `ENCRYPTION_KEY` are independent and must not be rotated casually.
- Replay protection relies on `Cache::add`: multi-node/multi-instance deployments must share one cache store (default `CACHE_STORE=database`, or a shared store) and keep node clocks in sync; keep nonce TTL at least as long as the timestamp tolerance (default 600 ≥ 300).
- SafeCache mutexes require a cache store implementing `LockProvider` (array / file / database / redis); multi-node deployments must share the store and lock prefix and use consistent `CACHE_SAFE_*` settings. On lock-wait timeout SafeCache falls back to the stale copy; with no stale copy and `fail_open=true` it loads directly, accepting brief stampede risk.
- `/apidoc` production protection: set `APIDOC_AUTH_ENABLE=true` with a strong `APIDOC_PASSWORD` and `APIDOC_SECRET_KEY` (or block `/apidoc` at the gateway); never expose it anonymously on the public internet.
- Sensitive-field encryption depends on `ENCRYPTION_KEY` (32 bytes, `base64:` prefix); see `.env.example` for rate limit, signing, payload encryption and cache protection variables, and never commit real secrets.

### Common Commands

| Command | Purpose |
|---------|---------|
| `php artisan pack:validate MOLD` | Validate a pack manifest and its referenced files |
| `php artisan pack:publish MOLD --pack-version=1.0.0` | Publish a validated pack into `core.pack_registry` |
| `php artisan test` | Run the test suite (same as `composer test`) |
| `php artisan route:list` | List registered routes (including `/api/v1` auth and `/apidoc`) |
| `composer analyse` / `composer lint` | PHPStan static analysis and Pint style check |
| `composer validate` | Validate `composer.json` and `composer.lock` consistency |
| `php scripts/obfuscate-release.php [output-dir]` | Generate the release build directory (default `build/obfuscated`) and `build-manifest.json` |
| `curl http://127.0.0.1:8000/healthz` | Health check (database / queue / storage) |

> Current release v1.2.0: P1 foundation closed out and P2 core engines landed (backend service layer); automation/notification engines, HTTP API controllers, Filament admin and Vue 3 H5 continue per the development task plan.

## Code Comments and Quality Conventions

- **Types and static analysis**: PHP code uses strict types and full type declarations with PHPDoc; `composer analyse` runs PHPStan level 6 (larastan, 0-error target).
- **Style**: `composer lint` runs Laravel Pint; naming, short array syntax and import order match the existing codebase.
- **Testing**: PHPUnit 12 with `tests/Unit` and `tests/Feature`; code changes come with tests, and existing tests are not modified to dodge failures.
- **Comment policy**: comments explain the "why" — constraints, boundaries, non-obvious decisions and `shortcut:` limits — never restate code. Never put secrets, passwords, plaintext copyright URLs or other sensitive data in comments.
- **No copyright comment headers**: no PHP file carries a copyright comment header; the copyright watermark lives in the code layer (`App\Support\Copyright`), not in comments, so it is not stripped by comment removal or greppable as plaintext.
- **`App\Support\Copyright` design**: uses erikwang2013/encryption AES-256-GCM (key derived from a fixed context via SHA-256) to decrypt the constant ciphertext `SEALED_URL`; `url()` returns the plaintext copyright URL, `watermark()` returns `ai-industry-copyright:` plus the first 16 hex chars of the URL's SHA-256, `sealed()` returns the ciphertext, and `verify($candidate)` compares in constant time with `hash_equals`. Neither source nor comments contain the plaintext URL or a `Copyright (c)` marker; `tests/Unit/CopyrightTest.php` verifies the decoded URL, watermark format, constant-time verification and the absence of a plaintext URL in source.
- **Release build test**: `tests/Feature/ReleaseObfuscationTest.php` runs `scripts/obfuscate-release.php` into a temp directory and checks the `build-manifest.json` fields and that obfuscated PHP has no comments left.

## Release Obfuscation and Build

```bash
php scripts/obfuscate-release.php [output-dir]   # default build/obfuscated; --help for usage
```

- **Read-only source**: the script only reads the source tree and writes to the output directory; it refuses the source root or a non-empty output directory. Composer dependencies must be installed first (the script loads `App\Support\Copyright` through `vendor/autoload.php`).
- **Copied paths**: `app`, `bootstrap`, `config`, `database`, `public`, `resources`, `routes`, `artisan`, `composer.json`, `composer.lock`, `README.md`, `README.en.md`, `LICENSE`, `NOTICE`; excludes `tests`, `docs`, `site`, `vendor`, `.env`, `docker` and build artifacts. The output does not include `vendor`; run `composer install --no-dev` when deploying it.
- **Obfuscation method**: PHP files under `app`, `bootstrap`, `config`, `database` and `routes` go through the tokenizer to strip `T_COMMENT` / `T_DOC_COMMENT` and collapse whitespace, then each is syntax-checked with `php -l`; all other files are copied unchanged.
- **Build manifest `build-manifest.json`**: records `generated_at`, `php_version`, per-file `source_sha256` / `output_sha256` / `obfuscated`, the `obfuscated_php_files` count, and `watermark`, `sealed_copyright`, `copyright_sha256` (produced by `App\Support\Copyright`, with no plaintext URL).
- **Strength limit**: this is light obfuscation (comment and whitespace removal), not strong encryption or DRM. For stronger protection, integrate ionCube Loader, Swoole Compiler or YakPro-PO into the release pipeline, or deploy compiled artifacts; the open-source code remains Apache-2.0 and obfuscation does not change license obligations.
- **Copyright is not in comments**: obfuscation strips comments, so copyright is carried only by the `App\Support\Copyright` code-layer ciphertext and `build-manifest.json`, backed by `CopyrightTest` and `ReleaseObfuscationTest`.

## Copyright and License

**Copyright © 2026 erik · <https://erik.xyz> · Apache-2.0**

- Code and documentation in this project are open source under [Apache-2.0](LICENSE).
- Repository contents (`app/`, `packs/`, `docs/`, `site/`, `tests/`, etc.) are licensed under Apache-2.0 unless otherwise stated in the file.
- The root [`NOTICE`](NOTICE) states the project name, `Copyright (c) 2026 erik`, <https://erik.xyz> and the Apache-2.0 notice, and is copied into release builds.
- `composer.json` `homepage` and `authors` (erik <erik@erik.xyz>) carry the same attribution metadata.
- The code-layer encrypted copyright watermark (`App\Support\Copyright`) and release obfuscation script (`scripts/obfuscate-release.php`) identify project ownership and do not change the Apache-2.0 license terms; see the two sections above.
- Third-party dependencies follow their own licenses; see `site/assets/js/THREE-LICENSE.txt` for the three.js license.

## Documentation

- Architecture / features / request lifecycle / lifecycle diagrams: `docs/diagrams/zh/` and `docs/diagrams/en/` (the embedded SVGs above)
- `docs/industry-packs/01-模具行业包.md` ~ `docs/industry-packs/07-设计行业包.md`: complete configuration for the seven launch industry packs
- Development planning, detailed functional design and the development task plan (`docs/通用底座-项目规划与功能拆分.md`, `docs/design/`, `docs/开发任务规划.md`) plus the bilingual static site (`site/`) are maintained together on `main`: <https://github.com/erikwang2013/ai-industry>
- API docs: open `/apidoc` while the app is running (enable auth or block it at the gateway in production)
- Related repository: [`../ai-industry-saas`](../ai-industry-saas) (multi-platform edition: DingTalk / WeCom / Feishu)
