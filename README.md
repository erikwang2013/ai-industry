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
- **状态（v1.2.0，2026-12-26）**：P1 基础平台已收口，P2 核心引擎已落地（后端服务层）。已完成：认证与账号安全（Sanctum 令牌、密码策略与历史、失败锁定、统一错误包络、`/api/v1` 版本化目录）、RBAC/数据范围/字段裁剪/Gate、行业包 DDL 生成与声明式迁移、PackInstaller 预览/安装/激活（advisory lock、B18 幂等、事务与补偿回滚）、B14 配置与 B19 字典、动态表单、状态机 Guard DSL、RecordService 统一写入口、通用审批框架、工作日历、附件服务；接入 erikwang2013/security-php、encryptable（敏感字段加密）、apidoc-php（`/apidoc` 接口文档）。自动化引擎、通知引擎、HTTP API 控制器层（认证之外）、Filament 管理端与 Vue 3 H5、其余行业包、升级/切换/覆盖层按开发任务规划推进。
- **不做**：微服务拆分、消息中间件、原生 App、一期不做小程序与 SSO。

## 技术架构

```
[PC 管理端 Filament (Livewire/Blade)]   [移动 H5/PWA Vue3]
                 \                       /
                  \___ HTTPS / Nginx ___/
                            |
            [Laravel API + Filament (php-fpm)]
            ┌──────────────────────────────────────────┐
            │ 通用底座服务层                                │
            │  元模型 / 行业包引擎 / 状态机 / 校验 / 权限 / 审计  │
            │  通知 / 审批 / Agent 工具网关 / 看板查询服务       │
            └───────┬──────────────────┬───────────────┘
                    │                  │
     PostgreSQL 16（core + tenant_<id> schema）   附件本地卷 / oss 或 MinIO
                    │
          [Queue Worker + Laravel Schedule]
            定时扫描 / 通知发送 / Agent 运行 / 行业包安装与迁移
                    │
            [LLM Provider 适配层]
                    │
            [通知通道适配器：企业微信 / 微信服务号 / SMTP / 短信]
```

- **模块化单体**：一个代码仓库，按 通用底座 / 行业包定义 / 业务 API / Filament 管理端 / 移动 H5 / 自动化 / Agent / 通知 分层，不拆服务
- **多租户与行业隔离**：`core` schema 放通用表 B1-B20 与行业包元数据；每租户 `tenant_<id>` schema 放当前行业包业务表；切换/升级归档为只读 `archive_<tenant_id>_<时间戳>` schema
- **部署**：Docker Compose（nginx + php-fpm + queue worker + postgres + oss/MinIO），单机 4C8G / 100GB 起步，HTTPS 必须开启（H5 相机扫码依赖安全上下文）
- **文件**：表单附件（≤20MB）存本地挂载卷；设计/大文件走 [oss](https://github.com/erikwang2013/oss) 或 [MinIO](https://github.com/minio/minio)（S3 兼容对象存储），签名鉴权下载、版本可追溯
- **运行态与一致性**：任务锁用数据库锁，不引入 Redis；每个写命令只有一个 PostgreSQL 事务边界（业务表 + B12 审计 + B9 发件箱 + B18 幂等记录 + 队列任务同事务提交），事务内禁止外部网络调用；写接口支持 `Idempotency-Key` 幂等重放，队列与发件箱用租约抢占和过期回收，外部副作用按 at-least-once 处理，长流程失败按补偿清单回滚

### 技术选型

| 层 | 选型 |
|----|------|
| 后端 | PHP 8.5 + Laravel 13 + Laravel Sanctum；Filament + Filament Shield 在前端阶段接入 |
| PC 管理端 | Filament（Livewire/Blade）+ Widgets + ECharts |
| 移动端 | Vue 3 + TypeScript + Vite + PWA（响应式 H5，可添加到主屏） |
| 数据库 | PostgreSQL 16（`core` schema 通用表 B1-B20 + 租户 schema 行业包业务表） |
| 对象存储 | [oss](https://github.com/erikwang2013/oss) 或 [MinIO](https://github.com/minio/minio)（S3 兼容） |
| 认证与权限 | 会话登录（后台）/ Sanctum 令牌（H5）+ RBAC + 服务层行级数据范围 + 动态授权 |
| 安全与接口文档 | erikwang2013/security-php（安全中间件与响应头）+ encryptable（敏感字段加密）+ apidoc-php（`/apidoc` 接口文档） |
| 定时与队列 | Laravel Schedule + database queue + Supervisor 常驻 worker |
| 通知 | 通道适配器：企业微信 webhook / 微信服务号模板消息 / SMTP 邮件 / 短信（降级） |
| AI | Laravel HTTP 客户端调用 LLM（Anthropic / OpenAI 兼容，环境变量切换），JSON Schema 校验结构化输出；行业包定义 Agent/提示词/schema |
| 部署运维 | Docker Compose + Nginx + Let's Encrypt + 结构化日志 + `/healthz` + 每日备份 |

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
| AI Agent 与问答 | 进程内受控 service 工具层、JSON Schema 校验、写回白名单、人工确认闸门、运行记录与人工反馈、管理层 AI 问答（附记录依据） |
| 看板 | Filament Widgets + ECharts 动态看板查询 |
| 数据治理与安全 | 附件与设计文件保护（鉴权下载/水印/审计）、数据分级与脱敏、留存与销毁、备份恢复、主机与数据库加固、LLM 数据最小化、提示词注入防护 |
| 移动端 H5/PWA | 元数据驱动动态表单/任务卡、我的待办、站内消息中心、扫码、拍照上传、补录、个人中心与账号安全 |

### 当前实现进度（v1.2.0）

**已落地的后端服务**
- 认证与账号安全：登录/改密/登出/登出全部、Sanctum 8 小时令牌、密码策略（≥10 位且 3/4 类字符）与最近 3 次历史、连续失败 5 次锁定 30 分钟、B12 审计、统一错误 envelope。
- 权限：RBAC（角色原型默认权限 + 显式配置并集）、DataScope（all/self/owner_or_org/org_tree/dynamic）、FieldMasker 字段掩码、Laravel Gate 集成与越权审计。
- 行业包引擎：`pack:validate` / `pack:publish`、字段类型映射、确定性 DDL 生成、声明式迁移执行、`PackInstaller::preview/install/activate`（advisory lock、B18 幂等键、事务与补偿回滚、资产/定义/角色/字典/编码规则写入）。
- 通用底座：B14 `ConfigService`（tenant/pack 作用域、版本与生效时间、审计）与 B19 `DictionaryService`（引用与来源保护）。
- 流程引擎：动态表单 schema/校验/条件可见/动作注册、状态机与 Guard DSL（乐观锁、审批闸门、领域事件）、`RecordService` 统一写入口（单事务边界、B18 幂等重放、审计）、通用审批框架（路由、审批/驳回/转交/撤回、超时提醒）、工作日历与阈值服务、附件服务（白名单/大小/张数、预签名、短时下载、逻辑删除）。
- 平台增强：security-php 安全中间件与安全响应头、encryptable 敏感字段加密（`SysUser.mobile/email`、`SysTenant.contact_phone/contact_email` 及列加宽迁移）、apidoc-php 接口文档（`/apidoc`）；API 版本化目录（`routes/api/v1.php`、`app/Http/Controllers/Api/V1`、`app/Domain/Auth/V1`）。

**推进中**：自动化引擎、通知引擎与消息中心、业务 HTTP API 控制器层（认证之外）、Filament 管理端与 Vue 3 H5、升级/受控切换/覆盖层（P4）、其余 6 个行业包（P5）。

**质量门禁**：397 项自动化测试（8459 断言）、PHPStan level 6（0 错误）、Pint、CI 依赖审计。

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

本地可另开终端运行 `php artisan queue:work` 与 `php artisan schedule:work`。接口文档默认挂在 `/apidoc`（生产需设置 `APIDOC_AUTH_ENABLE=true` 与强 `APIDOC_PASSWORD`/`APIDOC_SECRET_KEY` 或在网关拦截）；认证接口位于 `/api/v1/auth/*` 与 `/api/v1/me`。敏感字段加密依赖 `ENCRYPTION_KEY`（32 字节，`base64:` 前缀），生产环境必须独立配置且不可随意更换。

### 常用命令

| 命令 | 说明 |
|------|------|
| `php artisan pack:validate MOLD` | 校验行业包清单与引用文件 |
| `php artisan pack:publish MOLD --pack-version=1.0.0` | 校验通过后发布行业包到 `core.pack_registry` |
| `php artisan test` | 运行测试套件（与 `composer test` 等价） |
| `php artisan route:list` | 查看已注册路由（含 `/api/v1` 认证与 `/apidoc`） |
| `composer analyse` / `composer lint` | PHPStan 静态分析与 Pint 代码风格检查 |
| `curl http://127.0.0.1:8000/healthz` | 健康检查（database / queue / storage） |

> 当前版本 v1.2.0：P1 基础平台收口、P2 核心引擎落地（后端服务层）；自动化/通知引擎、HTTP API 控制器层、Filament 管理端与 Vue 3 H5 前端按开发任务规划继续推进。

## 文档

- `docs/industry-packs/01-模具行业包.md` ~ `docs/industry-packs/07-设计行业包.md`：首批 7 个行业包完整配置
- 开发规划、详细功能设计与开发任务规划（`docs/通用底座-项目规划与功能拆分.md`、`docs/design/`、`docs/开发任务规划.md`）及中英双语静态站点（`site/`）统一在 `main` 分支维护：<https://github.com/erikwang2013/ai-industry>
- 接口文档：应用运行后访问 `/apidoc`（生产环境需开启鉴权或网关拦截）
- 关联仓库：[`../ai-industry-saas`](../ai-industry-saas)（多平台版：钉钉 / 企业微信 / 飞书）

## 开源许可

本项目代码与文档以 [Apache-2.0](LICENSE) 许可开源。

- 仓库内容（`app/`、`packs/`、`docs/`、`site/`、`tests/` 等）遵循 Apache-2.0（除非文件另有说明）。
- 第三方依赖遵循各自许可证；three.js 许可证见 `site/assets/js/THREE-LICENSE.txt`。
