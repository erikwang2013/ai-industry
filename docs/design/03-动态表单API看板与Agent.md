# 详细功能设计 03 — 动态表单、API、看板与 Agent（自建版）

> 版本：v1.0 / 2026-12-23
> 依据：`docs/通用底座-项目规划与功能拆分.md` 的 2.6-2.10、S1-S10、B7/B9/B11/B13/B14/B19、行业包 F/DB/G 系列
> 范围：动态表单元数据与渲染、PC 与 H5 页面结构、REST API 目录与约定、附件、看板查询、AI Agent 运行时与工具网关、AI 问答。

## 1. 动态表单元数据与渲染

### 1.1 表单 schema（由行业包 `forms.yaml` 安装到 `pack_installed_definition`，`def_type=form`）

```json
{
  "code": "F1",
  "name": "项目立项表单",
  "entity": "mold_project",
  "mode": "create",
  "title_field": "mold_no",
  "roles": ["R2"],
  "layout": {"type": "sections", "columns": 2},
  "sections": [
    {
      "key": "basic", "title": "基本信息",
      "fields": ["mold_no", "customer", "contract_no", "mold_type", "start_date", "pm_id", "remark"]
    }
  ],
  "fields": {
    "mold_no": {"component": "text", "readonly": true, "help": "系统按编码规则生成"},
    "customer": {"component": "select", "required": true, "rules": "required|max:128"},
    "pm_id": {"component": "user_select", "required": true, "scope": "role:R2|R1"},
    "mold_type": {"component": "dictionary_select", "dict": "MOLD.mold_type", "required": true}
  },
  "visible_when": {"F7.production_mode": {"field": "kit_status", "op": "eq", "value": "complete"}},
  "actions": [
    {"code": "submit", "label": "提交立项", "type": "submit", "permission": "form:F1:submit"},
    {"code": "save_draft", "label": "暂存", "type": "draft"}
  ],
  "on_submit": "POST /api/v1/forms/F1/submit"
}
```

**字段组件映射**

| manifest 类型 | Filament 组件（PC） | Vue/H5 组件 | 说明 |
|---------------|---------------------|-------------|------|
| string | TextInput / Select（dictionary） | `FormInput` / `FormSelect` | 长度、正则、唯一；编码规则字段只读+自动生成 |
| text | Textarea | `FormTextarea` | 支持计数/分步 |
| integer/decimal | TextInput numeric | `FormNumber` | 小数位/上下限；单位提示 |
| boolean | Toggle | `FormSwitch` | |
| date/datetime | DatePicker/DateTimePicker | `FormDateTime` | 时区转换；禁选非法日期（min/max） |
| enum | Select（字典） | `FormSelect` | 只显示启用项；显示历史停用项标签 |
| reference | Select（远程搜索） | `FormPicker` | 调用 `/api/v1/lookup/{entity}`；支持扫码带入（如模号/设备编号） |
| attachment | FileUpload | `FormUpload`（拍照/相册/文件） | 走附件 API；校验白名单/大小/张数；照片压缩后上传；3D/2D 大文件走对象存储链接字段 |
| json | KeyValue/JSON 编辑器 | 按子 schema 展开 | 非基层表单常用 |
| computed | 只读展示 | 只读文本 | 服务端计算 |

**校验执行**：前端即时校验（必填/格式/长度）仅提示；最终以 `FormService::submit()` 服务端校验为准：manifest rules（required/length/regex/min/max/unique/in/dictionary_enabled/date_logic）→ 状态机/前置依赖 → 业务规则（跨表：如收货累计不超过采购数量）→ 写库 + B12。校验失败返回 `422`，`errors: {field: [msg]}`，保留已填内容。

**表单动作模型**：每个动作（`submit`, 自定义 `action` 如 `receive/start/complete/approve`）在后端映射 `ActionRegistry`；动作可由 `FormService` 按 `entity + action_code` 调 `RecordService::action()` / `StateMachine` 执行；动作返回 `{record, next_actions, redirect?}`。

**草稿与弱网**：H5 表单支持本地草稿（IndexedDB/localStorage key `draft:tenant:user:form:record`）；提交带 `Idempotency-Key`；弱网超时提示重试不静默丢数据；附件先上传再提交（拿到 attachment_id 列表）。

**扫码**：H5 使用 `BarcodeDetector`（降级 zxing）或手输；扫码结果经 `/api/v1/lookup` 校验存在与状态（如设备启用/模号有效）后绑定到当前表单字段；不匹配返回 422 并阻断提交。

## 2. PC 与 H5 页面结构

### 2.1 PC 管理端（Filament）

| 页面/资源 | 内容 | 主要角色 |
|-----------|------|----------|
| 登录/首次改密/个人中心 | 登录、强改密、会话管理、MFA（预留） | 全部 |
| 仪表盘工作台 | 按角色显示看板（DB 系列）与待办摘要 | R1..R14 |
| 业务实体列表/详情（动态资源） | 按 manifest entity 生成：列表列、筛选（状态/负责人/日期/字典）、详情页含关联子表、状态动作按钮（按状态机）、操作日志抽屉、附件 | 各角色（数据范围+字段裁剪） |
| 表单/动作页 | 由 form schema 渲染（创建/编辑/动作弹窗） | 按 roles 授权 |
| 我的待办 | 派生待办（任务卡/审批/确认事项）列表 + 动作按钮 | 各角色 |
| 审批中心 | 待我审批/已处理/我发起的/全部；审批详情（字段差异、附件、AI 摘要、影响） | 相关角色/管理员 |
| 看板中心 | 行业包 DB 看板（Widgets/ECharts） | 管理层/各角色授权 |
| AI 问答 | 问答窗口、引用记录链接、反馈按钮（采纳/驳回/修正） | 管理层（executive） |
| 主数据管理 | B17/B15、包内主数据 D 表（设备/工序/BOM/字典）维护与导入 | R12/系统管理员 |
| 系统配置 | B14 参数/编码规则/审批路由/阈值/留存期限；通知规则与模板 B8/规则表；字典 B19 | 系统管理员 |
| 通知规则与模板 | 列表/编辑/测试发送/启停 | 系统管理员 |
| 通知中心 | 我的通知、未读/已读、跳转业务 | 全部 |
| 数据请求与销毁 | B16 列表/受理/步骤/删除证明/审批 | 系统管理员 + R1 |
| 归档与留存 | 归档导出包、到期清理待办、归档只读查询 | 系统管理员/审计 |
| 行业包管理 | B4 包列表、版本/发布状态、租户列表/绑定状态；安装向导 INIT；升级/切换控制台；覆盖层定制；B6 操作记录；健康检查报告 | 平台管理员/租户负责人 |
| 租户与用户管理 | 租户资料、用户/组织、角色分配、账号锁定/解锁/重置密码（F26） | 系统管理员/平台管理员 |
| 审计查询 | B12 日志检索（操作人/来源/时间/对象/动作/结果），只读；导出受控 | 系统管理员/审计角色 |
| 初始化导入与导出 | 模板下载、dry-run、批次导入、失败清单；导出包 | 系统管理员 |

> 所有动态资源使用自定义权限与数据范围；列表筛选与导出均受字段级脱敏约束。

### 2.2 移动 H5/PWA（Vue 3 + TS + Vite）

页面：登录/首次改密；我的待办（任务卡/审批卡/确认卡）；表单页（动态渲染，分步向导，扫码/拍照）；我的任务/我的采购/收货等快捷入口（按行业包配置）；通知中心（已读/未读）；个人中心（改密/登出全部会话）；AI 问答（仅授权角色，可选）；个人通知偏好。PWA manifest + service worker 缓存静态资源；提交失败保留草稿；相机权限/HTTPS 要求见部署。

## 3. REST API 目录

### 3.1 约定

- Base：`/api/v1`；认证：H5 使用 `Authorization: Bearer <sanctum-token>`；管理端（Filament）走 session（独立 `/admin` 路由）；所有请求带 `X-Request-Id`（可自动生成），写请求带 `Idempotency-Key`。
- 幂等：同租户+同操作+同键重复提交返回首次结果；执行中返回 409 `IDEMPOTENCY_IN_PROGRESS`；同键不同请求体返回 422；规则见 00 文档 2.4。
- 响应：`{"code":0,"message":"ok","data":...,"request_id":"..."}`；错误 `{"code":"ERROR_CODE","message":"...","errors":{...},"request_id":"..."}` + HTTP 状态。
- 分页：`?page=1&page_size=20`（≤100）；返回 `{items:[],total,page,page_size}`。
- 时间：ISO 8601 带时区；展示用租户时区。
- 通用错误码：`UNAUTHENTICATED(401)`、`FORBIDDEN(403)`、`NOT_FOUND(404)`、`VALIDATION_FAILED(422)`、`INVALID_TRANSITION(409)`、`CONFLICT(409)`、`IDEMPOTENCY_IN_PROGRESS(409)`、`TENANT_FROZEN(423)`、`RATE_LIMITED(429)`、`INTERNAL(500)`。

### 3.2 认证与个人

| 方法 | 路径 | 说明 |
|------|------|------|
| POST | `/auth/login` | 用户名+密码（租户内唯一；支持 tenant_code）；返回 token、must_change_password、用户信息；首次登录强制改密 |
| POST | `/auth/logout` | 吊销当前 token |
| POST | `/auth/logout-all` | 吊销全部会话/token |
| GET | `/me` | 当前用户、角色、租户、时区 |
| PUT | `/me/password` | 修改密码（校验旧密码、策略） |
| GET | `/me/notification-preferences` | B10 列表 + mandatory 标记 |
| PUT | `/me/notification-preferences` | 更新订阅/免打扰/通道（必达不可关闭） |

### 3.3 元数据

| 方法 | 路径 | 说明 |
|------|------|------|
| GET | `/meta/manifest` | 当前租户行业包信息、主对象、授权实体/表单/字典/动作（按角色裁剪） |
| GET | `/meta/forms/{form_code}` | 表单 schema（含可见字段、字段校验、动作、初始值/默认值、当前记录值） |
| GET | `/meta/entities/{entity}` | 实体字段定义、列表列、筛选项、可执行动作 |
| GET | `/meta/dictionaries/{dict_code}` | 启用字典项（停用项可按 recorded 值回显） |
| GET | `/lookup/{entity}` | 远程搜索记录（用于 reference 选择/扫码核对）；返回 id + 展示字段，受数据范围 |
| GET | `/meta/work-calendar?from=&to=` | 厂历/班次可用工时（排程/表单联动） |

### 3.4 业务实体与动作

| 方法 | 路径 | 说明 |
|------|------|------|
| GET | `/entities/{entity}` | 列表；query：`filter[field]=value`、`status`、`q`、`sort`（白名单字段）、日期范围；返回字段按角色裁剪 |
| GET | `/entities/{entity}/{id}` | 详情（含关联摘要、可用动作 `allowed_actions`） |
| POST | `/entities/{entity}` | 创建（仅管理员/允许的角色；基层走表单提交） |
| PATCH | `/entities/{entity}/{id}` | 更新（白名单字段；带 `version`）；写审计 |
| POST | `/entities/{entity}/{id}/actions/{action}` | 执行状态/业务动作（如 `receive`、`start`、`complete`、`cancel`、`submit`）；body 含动作参数、`version`、`Idempotency-Key` |
| POST | `/forms/{form_code}/submit` | 表单提交（创建/更新/动作，由 form schema 决定）；返回记录与后续动作 |
| POST | `/forms/{form_code}/draft` | 可选：服务端草稿（默认仅客户端草稿） |
| GET | `/entities/{entity}/export` | 导出 Excel/CSV（需 export 权限，写审计；字段裁剪；行数上限/异步） |

**动作通用响应**：`{record, allowed_actions, notifications?}`；冲突 409 返回当前 `version` 与差异字段。

### 3.5 附件

| 方法 | 路径 | 说明 |
|------|------|------|
| POST | `/attachments/presign` | 大文件（对象存储）签名上传 URL；body：filename、mime、size、business_type；返回 upload_url、attachment_token |
| POST | `/attachments` | 小文件 multipart 直传（≤20MB，可多图）；校验类型/大小/张数；落盘（随机路径/哈希）；返回 attachment_id、url（需鉴权下载） |
| POST | `/attachments/complete` | 大文件上传完成确认（校验存在/大小/哈希，写 B7） |
| GET | `/attachments/{id}/download` | 鉴权下载（校验业务权限/敏感级）；写审计（下载）；对象存储返回短时签名 URL（≤5 分钟）或代理流 |
| DELETE | `/attachments/{id}` | 逻辑删除（若未被业务引用/有权限）；写审计 |
| POST | `/attachments/{id}/preview-url` | 大型/图片预览签名 URL（如允许） |

### 3.6 通知与审批

| 方法 | 路径 | 说明 |
|------|------|------|
| GET | `/notifications` | 当前用户站内消息（B9，channel=inapp），`unread=1` 过滤；返回内容摘要、对象链接、已读状态 |
| POST | `/notifications/{id}/read` | 标记已读 |
| POST | `/notifications/read-all` | 全部已读 |
| GET | `/approvals/inbox` | 待我审批（含待审批的超时状态） |
| GET | `/approvals/outbox` | 我发起/已处理 |
| GET | `/approvals/{businessType}/{businessId}` | 审批详情（业务摘要、变更前后、附件、AI 摘要、B11 历史、可用动作） |
| POST | `/approvals/{businessType}/{businessId}/approve` | 同意（comment）；幂等 |
| POST | `/approvals/{businessType}/{businessId}/reject` | 驳回（comment 必填） |
| POST | `/approvals/{businessType}/{businessId}/transfer` | 转交（transfer_to_user_id；启用且非本人、非提交人） |
| POST | `/approvals/{businessType}/{businessId}/withdraw` | 发起人撤回（未终态） |

### 3.7 看板、AI 问答与审计

| 方法 | 路径 | 说明 |
|------|------|------|
| GET | `/dashboards` | 当前角色可见看板清单（代码/名称/布局） |
| GET | `/dashboards/{code}/data` | 看板数据（按 manifest 查询定义聚合，返回图表数据；可带 `date_from/date_to`）；缓存 60s |
| POST | `/qa/ask` | 管理层提问（`question`，`conversation_id?`）；返回 `answer`、`citations[]`（对象类型/ID/编号/记录链接）、`agent_run_id`；工具循环≤8、超时 30s |
| POST | `/qa/feedback` | 反馈 `{agent_run_id, feedback_type: accept|reject|correct, note?}` 写 B13 |
| GET | `/agent-runs` | Agent 运行记录（授权角色/管理员），可按 Agent/时间/状态筛选 |
| GET | `/agent-runs/{id}` | 运行详情（输出、token、反馈） |
| GET | `/audit-logs` | 审计查询（管理员/审计角色；筛选对象/操作人/来源/动作/时间/结果） |
| GET | `/audit-logs/export` | 审计导出（受控、写审计） |
| GET | `/data-requests`、POST `/data-requests`、POST `/data-requests/{id}/process` | 数据请求与销毁（B16，管理员+审批） |
| POST | `/import/preview`、POST `/import/commit` | 初始化/业务导入（模板校验、dry-run、批次事务、错误清单） |
| GET | `/healthz` | 健康检查（服务/DB/队列延迟摘要，不暴露敏感信息） |

> 行业包管理/租户/包引擎接口见 `01-行业包引擎与选行业切换.md` 第 3 节；统一走 `/admin/api/*`（平台/租户管理员权限）。

## 4. 看板与查询服务

### 4.1 看板定义 schema（`dashboards.yaml` → `pack_installed_definition`）

```json
{
  "code": "DB1",
  "name": "全流程总进度",
  "roles": ["R1", "R2"],
  "layout": {"cols": 12, "rows": []},
  "widgets": [
    {
      "key": "w1", "type": "bar", "title": "在制项目阶段分布",
      "query": {
        "entity": "mold_project",
        "group_by": ["status"],
        "aggregates": [{"fn": "count", "field": "id", "as": "count"}],
        "filters": [{"field": "status", "op": "not_in", "value": ["completed", "cancelled"]}],
        "order_by": [["count", "desc"]],
        "limit": 20
      }
    },
    {
      "key": "w2", "type": "stat", "title": "高风险项目数",
      "query": {"entity": "mold_project", "aggregates": [{"fn": "count", "field": "id", "as": "count"}], "filters": [{"field": "risk_level", "op": "eq", "value": "high"}]}
    }
  ]
}
```

- 查询 DSL 仅支持 `entity`（当前包实体）、`group_by`（白名单字段）、`aggregates: count/sum/avg/min/max`、`filters: eq/ne/in/gt/gte/lt/lte/between/like/is_null`、`time_field` + 日期范围、`order_by`、`limit ≤ 1000`；由 `DashboardQueryService` 转参数化 SQL，字段都来自 manifest。
- 角色/数据范围裁剪：按当前用户 `data_scope` 叠加过滤（如项目经理仅本人项目），角色无权则 403。
- 响应：`{widgets: [{key,type,title,data:{labels,series}|items,total}], generated_at}`；缓存 60 秒（租户+用户范围+看板 code+参数哈希）。
- 看板支持下钻：widget 声明 `drilldown: { route: "/entities/mold_project", params: {status: "${label}"} }`，前端跳转列表。
- AI 问答可复用同一查询 DSL（Agent 的 `query_aggregate` 工具）。

## 5. AI Agent 运行时与工具网关

### 5.1 Agent 定义（`agents.yaml` → `pack_installed_definition`，`def_type=agent`）

```json
{
  "code": "G1",
  "name": "项目总控 Agent",
  "enabled": true,
  "triggers": [{"type": "schedule", "cron": "30 8 * * *", "scan": "daily_report"}, {"type": "event", "event": "main_object.delivered"}, {"type": "qa"}],
  "qa_roles": ["R1"],
  "read_entities": ["mold_project", "design_task", "purchase_order", "warehouse_receipt", "production_schedule", "work_time_record"],
  "write_tools": ["update_ai_summary", "create_outbox_notification"],
  "output_schema": "schemas/G1.report.json",
  "prompt_file": "prompts/G1.md",
  "prompt_version": "v3",
  "limits": {"max_tool_rounds": 8, "timeout_seconds": 30, "max_tokens": 4000}
}
```

- Agent 只读通过 `read_*` 工具按实体白名单读取；写只允许 `write_tools` 中声明的白名单工具；人工闸门事项（行业包声明）无写工具。
- 提示词与 schema 文件在行业包发布时校验（存在、JSON Schema 合法、版本非空）；运行时由 `AgentRegistry` 从 `pack_installed_definition` 读取并记录 `prompt_version` 到 B13。

### 5.2 工具网关（S1-S10 实现）

| 工具 key | 类型 | 输入 | 输出/约束 |
|----------|------|------|-----------|
| `read_entity` | 读 | entity、fields、filters、order、limit≤200 | 返回字段裁剪+数据范围过滤后的记录；敏感字段脱敏 |
| `query_aggregate` | 读 | 同看板查询 DSL | 聚合结果；仅允许白名单字段；最多 1000 行 |
| `search_records` | 读 | q、entity白名单、limit | 关键字搜索（主对象编码/名称/单号） |
| `get_record_detail` | 读 | entity、id | 详情 + 关联摘要（受限） |
| `update_ai_summary` | 写 | entity、id、field（必须在 AI 专属字段白名单）、summary | 更新指定 AI 字段（如 `ai_summary`），写 B12+B13；不触碰人工字段 |
| `update_ai_impact_summary` | 写 | 同上（变更类实体） | 同上 |
| `create_outbox_notification` | 写 | rule_node、recipients、template、vars、object_ref | 只能写 B9 通知（受通知规则/模板校验），不直接发外部 |
| `list_dictionaries` | 读 | dict_code | 字典项 |
| `get_work_calendar` | 读 | date range | 可用工时/工作日 |

工具调用记录：每次调用写入 `agent_run` 的输入摘要/调用轨迹（受脱敏）、`operation_log`（读敏感字段同样记录）；工具执行异常捕获返回结构化错误给 LLM，不抛出未处理异常。

### 5.3 运行流程（`AgentRunner`）

1. **触发**：schedule（Schedule 调度 + 去重键 `agent:G1:YYYY-MM-DD`）、event（Service 事件）、qa（`/qa/ask`）。取租户上下文与生效包。
2. **上下文构建**：按 agent 定义读取必要数据（工具白名单，脱敏敏感字段）；拼接提示词（系统提示 + 规则/人工闸门说明 + 输出 schema 摘要 + 当前时间/租户时区/主对象编码引用要求）；记录 `agent_run`（status=running）。
3. **模型调用**：`LlmClient`（Laravel HTTP；Anthropic/OpenAI 兼容 Provider，通过环境变量切换）；超时 30s、超时/5xx 重试最多 2 次、指数退避；记录 token/费用；`max_tool_rounds` 限制（QA 8 轮，定时任务默认 3 轮）。
4. **结构化输出校验**：`OutputValidator` 用 JSON Schema 校验；失败自动修复重试最多 2 次（携带校验错误再请求）；仍失败 → `agent_run.status=schema_failed`，跳过写回，告警管理员（B9 + 日志）。
5. **写回执行**：仅执行 `write_tools` 白名单中的调用；参数二次校验（字段白名单、记录属于当前租户、人工闸门检查）；写入经 Service 层并写 B12（`actor_type=ai_agent`，`source_ref=agent_run.id`）。
6. **结果落库/推送**：报告/摘要写 `agent_run.output_json`；报告类型通知按通知规则入 B9（站内/外部）；更新 `agent_run` 状态、token、完成时间；触发反馈入口（用户后可 `/qa/feedback` 或 PC 页面反馈写 B13）。
7. **失败与降级**：模型不可用/超时 → 记录失败、告警管理员、不写回；LLM 无返回引用 → 不进入写回；成本/频率按租户配置预算（B14 `llm.budget.*`）限流。

### 5.4 AI 问答（QA）

- 权限：仅 `executive` 原型或行业包 `qa_roles` 声明的角色；其他角色 403。
- 流程：`/qa/ask` → 校验频率/过滤敏感词? → 建 `agent_run`（trigger_type=qa）→ 多轮 tool loop（`read_entity`/`query_aggregate`/`get_record_detail`/`list_dictionaries`）→ 组装最终答案（必须引用至少一条记录依据；无相关记录时返回"无相关记录"）；返回 `{answer, citations: [{entity, id, code, label, route}], agent_run_id}`。
- **引用校验**：LLM 输出的 citations 必须来自工具实际读取过的记录 ID 集合；未出现在工具结果中的 citation 将被剔除/触发重答；禁止编造记录。
- 敏感字段：按工具层脱敏后送 LLM；问答日志/输出不存原敏感值。
- 反馈：`/qa/feedback` 记录采纳/驳回/修正；纳入评测集（T15）。
- 提示词注入防护：系统提示与记录/附件文本分隔标记；记录内容作为不可信数据；输出渲染白名单（纯文本/markdown 有限子集，禁 HTML/危险链接）；工具参数校验（entity/fields 白名单）。

### 5.5 工具/Agent 接口

| 方法 | 路径 | 说明 |
|------|------|------|
| GET | `/agents` | 当前租户启用的 Agent 清单与开关（管理员可查看，运行历史只读） |
| POST | `/agents/{code}/run` | 管理员手动触发（带幂等键；写审计） |
| PATCH | `/agents/{code}` | 启停/参数（仅管理员，记录配置变更） |
| GET | `/agent-runs` / `/agent-runs/{id}` | 运行记录与人工反馈（见 3.7） |

### 5.6 验收用例（摘要）

| 用例 | 期望 |
|------|------|
| 动态表单渲染 | GET /meta/forms/F1 返回字段/字典/校验/动作；无权限角色 403；非法提交 422 且错误字段精确 |
| 状态机闸门 | 非法状态动作返回 409 + allowed_actions；并发更新 version 冲突 409 |
| 幂等 | 同 Idempotency-Key 重复提交同表单返回同结果，不重复建单 |
| 通知重试降级 | 主通道失败重试 5 次后 failed 并降级记录、管理员告警；必达偏好不可关闭（422） |
| 审批自批 | 提交人审批本人申请被拒并记录审计；转交给提交人也被拒 |
| 看板数据范围 | 项目经理仅看到本人项目数据；管理员全量；字段裁剪生效 |
| Agent 写白名单 | 请求写非白名单字段/审批动作被工具网关拒绝并记录 |
| QA 引用 | 输出包含实际读取过的记录 ID；无依据时返回无相关记录；越权角色 403 |
| schema 失败 | 模型返回非法 JSON 重试 2 次后 schema_failed，不写回，告警 |

### 5.7 v1.3.0 实现补充：多厂商 LLM Provider 网关与管理端配置

本小节记录已落地的 LLM Provider 网关与管理端配置，作为 §5.3 模型调用的底层实现；不改变上文既有设计与验收条款，AgentRunner 接入、重试/降级与评测门禁仍按 P3 计划推进。

- **配置键（B14，tenant 作用域）**：`llm.default_provider`（默认 Provider ID，空表示未设置）与 `llm.providers`（`provider_id => {protocol, base_url, model, enabled, api_key}`）；保存经 `ConfigService` 写入并生成 B12 `config.set` 审计，`ConfigValidator` 将 `llm.*` 路由至 `LlmConfigValidator` 校验（Provider ID `^[a-z][a-z0-9_]{0,31}$`、URL 仅 http(s) 且 ≤255、model ≤128、api_key ≤4096）。
- **Provider 目录与协议适配**：`App\Domain\Llm\ProviderCatalog` 内置 21 个 Provider（国际 6：`openai` / `anthropic` / `gemini` / `openrouter` / `xai` / `mistral`；国内 13：`deepseek` / `qwen` / `zhipu` / `moonshot` / `doubao` / `hunyuan` / `baidu_qianfan` / `minimax` / `siliconflow` / `spark` / `baichuan` / `stepfun` / `lingyiwanwu`；本地与自定义 2：`ollama` / `custom`）。三套客户端：`OpenAiCompatibleClient`（`POST {base_url}/chat/completions`，Bearer）、`AnthropicClient`（`POST {base_url}/v1/messages`，`x-api-key` + `anthropic-version: 2023-06-01`，`system` 提升顶层、`max_tokens` 必填）、`GeminiClient`（`POST {base_url}/v1beta/models/{model}:generateContent`，`x-goog-api-key`，`systemInstruction` / `model` 角色 / `usageMetadata`）；`LlmManager::chat()` 统一校验 `messages`（`system` / `user` / `assistant`）与选项（`model`、`temperature` 0-2、`max_tokens` 1-32768），`LlmResponse` 统一 `{provider, protocol, model, content, usage}`，连接失败 / 非 2xx / 响应非法归一化为 502 `LLM_PROVIDER_UNREACHABLE` / `LLM_PROVIDER_ERROR` / `LLM_INVALID_RESPONSE`，错误中的 Key 脱敏为 `[REDACTED]`。
- **解析优先级与环境回退**：请求/CLI 显式 `provider` > 租户 `llm.default_provider` > `config/llm.php` 环境回退（`LLM_TIMEOUT_SECONDS`、`LLM_MAX_TOKENS`、`LLM_PROVIDER`、`LLM_PROTOCOL`、`LLM_BASE_URL`、`LLM_API_KEY`、`LLM_MODEL`；仅当租户未设默认 Provider 且回退 ID 匹配时生效）。错误码：422 `LLM_NOT_CONFIGURED` / `LLM_PROVIDER_NOT_CONFIGURED` / `LLM_PROVIDER_DISABLED` / `LLM_API_KEY_MISSING` / `LLM_API_KEY_REQUIRED` / `LLM_INVALID_REQUEST`，422 或 500 `LLM_CONFIG_INVALID`（保存校验 / 已存配置损坏或解密失败）。
- **管理端 API 与权限**：`GET /api/v1/admin/llm/providers`、`GET /api/v1/admin/llm/config`（`admin:config:read`）；`PUT /api/v1/admin/llm/config`、`POST /api/v1/admin/llm/test`（`admin:config:llm`）；业务对话 `POST /api/v1/llm/chat`（`ai.ask`）；均挂 `auth:sanctum` + `tenant`，越权返回 403 `FORBIDDEN` 并由 `DenialAuditMiddleware` 写 B12。`PUT` 为局部合并（未提交 Provider 保留，省略/空 `api_key` 保留旧 Key，启用需要 Key 的 Provider 但缺失返回 422 `LLM_API_KEY_REQUIRED`，`default_provider` 必须已配置且启用否则 422 `LLM_CONFIG_INVALID`）。
- **密钥加密与审计**：`api_key` 经 `LlmSecretCipher` 以 erikwang2013/encryption AES-256-GCM（密钥由 `APP_KEY` 按固定上下文派生）加密为 `enc:v1:` + base64 落库；Admin API 仅返回 `api_key_masked`（`****` + 末 4 位）与 `has_api_key`，绝不返回明文或密文；B12 配置审计与 `llm.chat` / `llm.test` 运行日志只记录 Provider、协议、模型、耗时与中性键用量（`prompt` / `completion` / `total`），不含 Key、密文与对话正文。
- **CLI 与测试**：`php artisan llm:providers [--json]`、`php artisan llm:configure --tenant=<id|code> --provider=<id> [--base-url=] [--api-key=] [--model=] [--protocol=] [--default] [--disable] [--json]`、`php artisan llm:test --tenant=<id|code> [--provider=<id>]`；对应测试 `tests/Feature/LlmAdminApiTest.php`、`LlmCommandTest.php`、`LlmConfigTest.php`、`LlmManagerTest.php` 与 `tests/Unit/ProviderCatalogTest.php`。

## 6. v1.4.0 实现补充：工具网关、看板查询、导入与数据治理

本节记录 P3-BE-23/28/29 与 P2-BE-21/22 的落地实现；§5 工具表、§3 看板 DSL 与 §4 导入约定继续作为设计基线。

### 6.1 Agent 工具网关（`App\Domain\Agent`）

- **实现**：`ToolGateway` + `ToolRegistry` + `ToolContext` + `ToolReadHandler` / `ToolWriteHandler` + `ToolArguments`；统一校验参数、工具白名单、DataScope 与 FieldMasker 字段脱敏、B12 审计与结构化 `ToolException` 错误，事务内不发起外部调用。
- **9 个工具**：`read_entity`、`query_aggregate`、`search_records`、`get_record_detail`、`update_ai_summary`、`update_ai_impact_summary`、`create_outbox_notification`、`list_dictionaries`、`get_work_calendar`（与 §5 清单一致）。AI 字段写回经 `RecordService` 并带 `WriteContext::aiAgent` 来源标记；外发通知经 `NotificationServiceGateway` 进入通知引擎（默认 `NullNotificationGateway` 在未装配时拒绝/空实现，生产由 `NotificationServiceProvider` 绑定）。
- **边界**：审批写操作与任意表写仍不在工具白名单；`invoke_agent` 自动化与 AgentRunner 运行时待 P3-BE-24/26/27。

### 6.2 安全查询 DSL 与看板 API（`App\Domain\Query` / `App\Domain\Dashboard`）

- **查询 DSL**：仅允许白名单实体/字段/操作符/聚合，limit 上限 1000，全部参数化绑定，禁止原始 SQL 片段；DataScope 与 FieldMasker 在查询服务统一生效；非法字段/操作符返回 422 结构化错误。
- **看板查询**：`DashboardQueryService` 从 `core.erik_pack_installed_definition` 载入 `def_type=dashboard` 定义，合并 B20 租户覆盖（合并 B20 覆盖；覆盖写入由 `TenantOverrideService` 与管理 API 提供），按 Widget 执行 DSL 查询并支持下钻；结果经 SafeCache 缓存 60 秒（按租户+看板+参数隔离键），查询与下钻写 B12 审计。
- **API**：`GET /api/v1/dashboards`（当前租户可用看板列表）与 `GET /api/v1/dashboards/{code}/data`（按看板/Widget/筛选参数取数，执行 DataScope/FieldMasker）。

### 6.3 CSV 导入（`App\Domain\Import`）

- **流程**：`GET /api/v1/import/template` 下载 UTF-8（含 BOM）CSV 模板；`POST /api/v1/import/preview` 做 dry-run 校验并返回 HMAC 签名的批次令牌（默认 15 分钟有效，返回前 5 行预览）；`POST /api/v1/import/commit` 校验令牌后单事务写入，带幂等键、失败整体回滚并返回逐行错误报告。
- **限制与权限**：默认最大 5MB（`IMPORT_MAX_BYTES=5242880`）、5000 行（`IMPORT_MAX_ROWS`），预览行数 `IMPORT_PREVIEW_ROWS=5`，令牌 TTL `IMPORT_TOKEN_TTL_MINUTES=15`；仅支持 CSV，**XLSX 不支持**；权限 `admin:import:*`（模板/预览/提交），全部写 B12 审计。
- **用途**：同时承接 INIT7 初始数据导入与日常业务导入（见 `docs/design/01` §10）。

### 6.4 B16 数据请求与留存扫描（`App\Domain\DataRequest` / `App\Domain\Retention`）

- **API**：`GET/POST /api/v1/data-requests`、`GET /api/v1/data-requests/{id}`、`POST /api/v1/data-requests/{id}/process`；状态流转 `pending → processing → completed / rejected`，记录步骤时间线与操作人；`completed` 前校验删除证明附件，`DATA_REQUEST_REQUIRE_APPROVAL=true`（`config/data_request.php`，默认 false）时还需审批证据；权限 `admin:data:*`。
- **留存扫描**：`RetentionService` + `php artisan retention:scan` 按 B14 `retention.*` 规则扫描到期数据并生成 `retention_cleanup` 待办（**不执行物理删除**）；`GET /api/v1/admin/retention/summary` 返回各规则到期/待处理汇总；物理销毁仍走审批与人工执行并留删除证明。

### 6.5 归档导出（`App\Domain\Archive`）

- `ArchiveExportService` 生成 zip/JSON 归档包：数据以 NDJSON 导出、按字段分级脱敏、附校验和（SHA-256）与审计记录；`POST /api/v1/admin/archives/export` 触发导出，权限 `admin:archive:export`（或 `admin:data:*` 视路由定义），导出过程与结果写 B12 审计。



## 7. v1.5.0 实现补充：Agent 运行时、AI 问答、业务 API 与 H5/管理端

- **Agent 运行时**：`AgentRunner`/`AgentRegistry`/`AgentDefinition`/`AgentModelClient`/`AgentPromptBuilder`/`AgentRunStore`/`ToolGateway` 以受约束 JSON 工具调用协议循环执行（`{"tool_call":...}`/`{"final":...}`），经 `JsonSchemaValidator` 校验/修复工具参数与最终输出，累计 Token 费用并写入 B13 `agent_run`；`RunAgentJob` 异步执行，`agents:run` 手动触发。
- **AI 问答与评测**：`QaService` 校验权限/数据范围、引用与拒答策略，`POST /api/v1/qa/ask|feedback` 记录反馈；`PromptRegistry` 管理提示词/JSON Schema 版本激活与回滚，`AgentEvalService`/`agent:eval` 提供评测门禁。
- **看板/查询**：看板查询 DSL 与 `DashboardQueryService` 组合 SafeCache、数据范围与字段裁剪，受 `dashboards` 开关控制。
- **业务 API 与前端**：`Meta`/`Entity`/`Form`/`Attachment`/`Approval` V1 控制器落地；Filament 5 `/admin` 与 Vue 3 H5/PWA `/h5` 提供动态业务界面；`feature:<key>` 中间件与服务层守卫贯穿上述模块。
- **质量**：968 项自动化测试 / 82474 断言通过，PHPStan level 6 0 错误。


## 8. v1.6.0 实现补充：可观测性、附件扫描与生命周期报告

- **可观测性**：`App\Domain\Ops\OpsHealthService` 聚合数据库、数据库队列、通知发件箱、调度心跳、备份新鲜度、`operation_log` 分区覆盖、磁盘与附件扫描器模式；`/metrics`（`OPS_METRICS_TOKEN` 保护，Prometheus/JSON）、`GET /api/v1/admin/ops/health`（`admin:config:read`）、Filament「运维健康」页、`ops:heartbeat`（每分钟调度）与 `ops:health-report --fail-on=warn|critical|never`（每 15 分钟调度）；配置与告警规则见 `docs/ops/observability.md`。
- **附件恶意文件扫描**：`AttachmentServiceProvider` 按 `ATTACHMENT_SCANNER_DRIVER` 绑定 `SignatureAttachmentScanner`（EICAR/可执行头/嵌入式 PHP）或 `ClamAvAttachmentScanner`（clamd `zINSTREAM`，错误失败关闭）；扫描拒绝删除已上传对象并写 `attachment.upload` denied `scan_rejected` 审计。
- **高增长表生命周期**：`DataLifecycleService` 用 PostgreSQL catalog 估算核心高增长表行数/体积并输出留存/分区建议，`maintenance:lifecycle-report [--json] [--fail-on=warn]` 每日调度；手册见 `docs/ops/data-lifecycle.md`。
