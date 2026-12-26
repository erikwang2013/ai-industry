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
- **Status (v1.2.0, 2026-12-26)**: P1 foundation closed out and P2 core engines landed (backend service layer). Delivered: auth and account security (Sanctum tokens, password policy and history, lockout, unified error envelope, `/api/v1` versioned routing), RBAC/data scope/field masking/Gate, pack DDL generation and declarative migrations, PackInstaller preview/install/activate (advisory lock, B18 idempotency, transactional compensation), B14 config and B19 dictionaries, dynamic forms, state machine Guard DSL, RecordService unified writes, approval framework, work calendar and attachment service; integrated erikwang2013/security-php, encryptable (sensitive-field encryption) and apidoc-php (`/apidoc` API docs). Automation/notification engines, HTTP API controllers beyond auth, Filament admin and Vue 3 H5, remaining packs and upgrade/switch/override layers continue per the task plan.
- **Out of scope**: microservice decomposition, message middleware, native apps, and mini programs/SSO in phase one.

## Technical Architecture

```
[PC Admin Filament (Livewire/Blade)]   [Mobile H5/PWA Vue3]
                 \                       /
                  \___ HTTPS / Nginx ___/
                            |
            [Laravel API + Filament (php-fpm)]
            ┌──────────────────────────────────────────┐
            │ Common Core Service Layer                 │
            │  Metamodel / Pack Engine / State Machine /│
            │  Validation / Permissions / Audit         │
            │  Notifications / Approvals / Agent Gateway│
            │  Dashboard Query Service                  │
            └───────┬──────────────────┬───────────────┘
                    │                  │
     PostgreSQL 16 (core + tenant_<id> schema)   Attachments / oss or MinIO
                    │
          [Queue Worker + Laravel Schedule]
            Scheduled scans / notifications / Agent runs / pack install & migration
                    │
            [LLM Provider Adapter Layer]
                    │
            [Notification Channel Adapters: WeCom / WeChat Service Account / SMTP / SMS]
```

- **Modular monolith**: one repository, layered into common core / industry pack definitions / business API / Filament admin / mobile H5 / automation / Agent / notifications; no service decomposition
- **Multi-tenancy and industry isolation**: the `core` schema holds generic tables B1-B20 and industry pack metadata; each tenant's `tenant_<id>` schema holds business tables for the current industry pack; switched/upgraded schemas are archived as read-only `archive_<tenant_id>_<timestamp>` schemas
- **Deployment**: Docker Compose (nginx + php-fpm + queue worker + postgres + oss/MinIO), starting from a single 4C8G / 100GB host; HTTPS is mandatory (H5 camera scanning requires a secure context)
- **Files**: form attachments (≤20MB) go to a local mounted volume; design files and large files go to [oss](https://github.com/erikwang2013/oss) or [MinIO](https://github.com/minio/minio) (S3-compatible object storage) with signed download URLs and traceable versions
- **Runtime and consistency**: database locks for task locks, no Redis; every write command has a single PostgreSQL transaction boundary (business tables + B12 audit + B9 outbox + B18 idempotency record + queue jobs committed together), with no external network calls inside transactions; write APIs support `Idempotency-Key` replay, queues and outbox use lease claims and expired-lease reclaim, external side effects are at-least-once, and long-running flows roll back per a compensation list

### Technology Stack

| Layer | Choice |
|-------|--------|
| Backend | PHP 8.5 + Laravel 13 + Laravel Sanctum; Filament + Filament Shield are wired in the UI stage |
| PC Admin | Filament (Livewire/Blade) + Widgets + ECharts |
| Mobile | Vue 3 + TypeScript + Vite + PWA (responsive H5, installable to home screen) |
| Database | PostgreSQL 16 (`core` schema with generic tables B1-B20 + tenant schema business tables) |
| Object storage | [oss](https://github.com/erikwang2013/oss) or [MinIO](https://github.com/minio/minio) (S3-compatible) |
| Auth & permissions | Session login (admin) / Sanctum tokens (H5) + RBAC + service-layer row-level data scope + dynamic authorization |
| Security & API docs | erikwang2013/security-php (middleware and headers) + encryptable (sensitive-field encryption) + apidoc-php (`/apidoc` API docs) |
| Scheduling & queues | Laravel Schedule + database queue + Supervisor-managed worker |
| Notifications | Channel adapters: WeCom webhook / WeChat Service Account template message / SMTP email / SMS (fallback) |
| AI | Laravel HTTP client for LLM calls (Anthropic / OpenAI-compatible, switched by environment variables), JSON Schema-validated structured output; industry packs define Agents/prompts/schemas |
| Deployment & ops | Docker Compose + Nginx + Let's Encrypt + structured logs + `/healthz` + daily backups |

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
| Mobile H5/PWA | Metadata-driven dynamic forms/task cards, my todos, in-app message center, scanning, photo upload, retroactive entry, profile and account security |

### Current implementation status (v1.2.0)

**Delivered backend services**
- Auth & account security: login/password change/logout/logout-all, Sanctum 8h tokens, password policy (≥10 chars with 3 of 4 categories) and last-3 history, 5-attempt lockout for 30 minutes, B12 audit, unified error envelope.
- Permissions: RBAC (archetype defaults + explicit grants union), DataScope (all/self/owner_or_org/org_tree/dynamic), FieldMasker, Laravel Gate integration and denied-access audit.
- Pack engine: `pack:validate` / `pack:publish`, field type mapping, deterministic DDL generation, declarative migration runner, `PackInstaller::preview/install/activate` (advisory lock, B18 idempotency key, transactional compensation, asset/definition/role/dictionary/coding-rule writes).
- Common core: B14 `ConfigService` (tenant/pack scope, versioning, effective time, audit) and B19 `DictionaryService` (reference and source protection).
- Workflow engines: dynamic form schema/validation/conditional visibility/action registry, state machine and Guard DSL (optimistic locking, approval gates, domain events), `RecordService` unified write entry (single transaction boundary, B18 idempotent replay, audit), approval framework (routing, approve/reject/transfer/withdraw, timeout reminders), work calendar and threshold service, attachment service (allowlist/size/count, presign, short-lived download, soft delete).
- Platform enhancements: security-php middleware and security headers, encryptable sensitive-field encryption (`SysUser.mobile/email`, `SysTenant.contact_phone/contact_email` with column widening migration), apidoc-php API docs (`/apidoc`); versioned API directories (`routes/api/v1.php`, `app/Http/Controllers/Api/V1`, `app/Domain/Auth/V1`).

**In progress**: automation engine, notification engine and message center, business HTTP API controllers (beyond auth), Filament admin and Vue 3 H5, upgrade/controlled switch/override layers (P4), the remaining six packs (P5).

**Quality gates**: 397 automated tests (8459 assertions), PHPStan level 6 (0 errors), Pint, CI dependency audit.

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

For local development, run `php artisan queue:work` and `php artisan schedule:work` in separate terminals. API docs are served under `/apidoc` by default (production must set `APIDOC_AUTH_ENABLE=true` with a strong `APIDOC_PASSWORD`/`APIDOC_SECRET_KEY` or block it at the gateway); auth endpoints live under `/api/v1/auth/*` and `/api/v1/me`. Sensitive-field encryption depends on `ENCRYPTION_KEY` (32 bytes, `base64:` prefix), which production must set independently and never change casually.

### Common Commands

| Command | Purpose |
|---------|---------|
| `php artisan pack:validate MOLD` | Validate a pack manifest and its referenced files |
| `php artisan pack:publish MOLD --pack-version=1.0.0` | Publish a validated pack into `core.pack_registry` |
| `php artisan test` | Run the test suite (same as `composer test`) |
| `php artisan route:list` | List registered routes (including `/api/v1` auth and `/apidoc`) |
| `composer analyse` / `composer lint` | PHPStan static analysis and Pint style check |
| `curl http://127.0.0.1:8000/healthz` | Health check (database / queue / storage) |

> Current release v1.2.0: P1 foundation closed out and P2 core engines landed (backend service layer); automation/notification engines, HTTP API controllers, Filament admin and Vue 3 H5 continue per the development task plan.

## Documentation

- `docs/industry-packs/01-模具行业包.md` ~ `docs/industry-packs/07-设计行业包.md`: complete configuration for the seven launch industry packs
- Development planning, detailed functional design and the development task plan (`docs/通用底座-项目规划与功能拆分.md`, `docs/design/`, `docs/开发任务规划.md`) plus the bilingual static site (`site/`) are maintained together on `main`: <https://github.com/erikwang2013/ai-industry>
- API docs: open `/apidoc` while the app is running (enable auth or block it at the gateway in production)
- Related repository: [`../ai-industry-saas`](../ai-industry-saas) (multi-platform edition: DingTalk / WeCom / Feishu)

## License

Code and documentation in this project are open source under [Apache-2.0](LICENSE).

- Repository contents (`app/`, `packs/`, `docs/`, `site/`, `tests/`, etc.) are licensed under Apache-2.0 unless otherwise stated in the file.
- Third-party dependencies follow their own licenses; see `site/assets/js/THREE-LICENSE.txt` for the three.js license.
