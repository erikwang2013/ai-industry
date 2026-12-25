[English](README.en.md) | 简体中文

# AI Industry — 多行业协同管理平台（自建版：通用底座 + 行业包）

> 自主建设的多行业全流程协同管理系统：通用底座 + 可插拔行业包；后台选行业，自动套用该行业的表结构、流程、角色、表单、自动化、Agent 与看板
>
> 在线站点：[中文](https://package.erik.xyz/ai-industry/) · [English](https://package.erik.xyz/ai-industry/en/)

## 简介

本仓库为**方案 B（自建版）**的规划与设计仓库，对应多平台版 `../ai-industry-saas`（钉钉 / 企业微信 / 飞书）。自建版去除对第三方平台的依赖，将表格、卡片表单、自动化、审批、通讯录权限、Agent 工具网关全部自建，形成独立可控的业务系统。

采用「**通用底座 + 行业包**」架构：

- **通用底座**：租户/用户/角色权限、通用数据表 B1-B20、审计、通知、审批、Agent 工具网关与运行时、行业包引擎、动态表单/看板查询框架，以及**后台选行业初始化**与**受控行业切换/升级**机制。
- **行业包**：声明式定义该行业的主对象、数据表、状态机流程、角色、表单、自动化、Agent、看板、字典/编码与防呆规则。租户初始化时选择一次行业，系统自动在租户 schema 建表并套用全部配置；后续切换行业或升级行业包走受控流程。
- **文档构成**：首批 7 个行业包配置在 `main` 分支维护；通用底座规划、可开发级详细功能设计与开发任务规划在 `dev` 分支维护。
- **状态**：已进入 P1 基础平台实现阶段（规划 v2.0）：Laravel 应用骨架、Docker Compose + oss/MinIO、B1-B20 core schema、审计、租户隔离、行业包 manifest 校验/发布 CLI 与 MOLD 草案已落地，其余模块在 `dev` 分支按开发任务规划推进。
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
| 后端 | PHP 8.5 + Laravel（最新稳定版）+ Filament + Filament Shield + Laravel Sanctum |
| PC 管理端 | Filament（Livewire/Blade）+ Widgets + ECharts |
| 移动端 | Vue 3 + TypeScript + Vite + PWA（响应式 H5，可添加到主屏） |
| 数据库 | PostgreSQL 16（`core` schema 通用表 B1-B20 + 租户 schema 行业包业务表） |
| 对象存储 | [oss](https://github.com/erikwang2013/oss) 或 [MinIO](https://github.com/minio/minio)（S3 兼容） |
| 认证与权限 | 会话登录（后台）/ Sanctum 令牌（H5）+ RBAC + 服务层行级数据范围 + 动态授权 |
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
# 按 .env 准备 PostgreSQL 数据库（默认 ai_industry / ai_industry）
php artisan migrate --force
php artisan serve --host=127.0.0.1 --port=8000
curl -fsS http://127.0.0.1:8000/healthz
```

本地可另开终端运行 `php artisan queue:work` 与 `php artisan schedule:work`。

### 常用命令

| 命令 | 说明 |
|------|------|
| `php artisan pack:validate MOLD` | 校验行业包清单与引用文件 |
| `php artisan pack:publish MOLD --pack-version=1.0.0` | 校验通过后发布行业包到 `core.pack_registry` |
| `php artisan test` | 运行测试套件（与 `composer test` 等价） |
| `composer analyse` / `composer lint` | PHPStan 静态分析与 Pint 代码风格检查 |
| `curl http://127.0.0.1:8000/healthz` | 健康检查（database / queue / storage） |

> 当前处于 P1 基础平台阶段：应用骨架、core schema、审计、租户隔离与行业包校验/发布 CLI 已可用；管理端与业务模块按 `dev` 分支的开发任务规划逐步落地。

## 文档

- `docs/industry-packs/01-模具行业包.md` ~ `docs/industry-packs/07-设计行业包.md`：首批 7 个行业包完整配置
- 开发规划、详细功能设计与开发任务规划（`docs/通用底座-项目规划与功能拆分.md`、`docs/design/`、`docs/开发任务规划.md`）在 `dev` 分支维护，后续实施开发也在 `dev` 分支进行：<https://github.com/erikwang2013/ai-industry/tree/dev>
- 关联仓库：[`../ai-industry-saas`](../ai-industry-saas)（多平台版：钉钉 / 企业微信 / 飞书）

## 开源许可

本项目代码与文档以 [Apache-2.0](LICENSE) 许可开源。

- 仓库内容（`app/`、`packs/`、`docs/`、`site/`、`tests/` 等）遵循 Apache-2.0（除非文件另有说明）。
- 第三方依赖遵循各自许可证；three.js 许可证见 `site/assets/js/THREE-LICENSE.txt`。
