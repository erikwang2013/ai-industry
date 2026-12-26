<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Business Feature Kill Switches
    |--------------------------------------------------------------------------
    |
    | Every key below is a tenant-scoped kill switch stored in B14 as
    | feature.<key>.enabled (boolean, default true). A global emergency stop is
    | available with FEATURE_<UPPER_KEY>_ENABLED=false and cannot be overridden
    | by a tenant when disabled. Defaults keep all modules enabled.
    |
    */

    'definitions' => [
        'llm' => [
            'name' => 'LLM 大模型调用',
            'category' => 'ai',
            'description' => '关闭后禁止 LLM 对话/连通性测试及 Agent 模型调用；LLM 配置查看与修改仍可用。',
        ],
        'automation' => [
            'name' => '自动化引擎',
            'category' => 'workflow',
            'description' => '关闭后领域事件自动化动作与 automation:scan 定时扫描跳过执行。',
        ],
        'notifications' => [
            'name' => '通知发送',
            'category' => 'notification',
            'description' => '关闭后停止通知入队、外发通道发送、重试/降级、汇总与升级扫描；消息中心读取保留。',
        ],
        'agents' => [
            'name' => 'Agent 运行',
            'category' => 'ai',
            'description' => '关闭后禁止 AgentRunner 调度/事件/手动运行；Agent 定义与版本查看保留。',
        ],
        'qa' => [
            'name' => 'AI 问答',
            'category' => 'ai',
            'description' => '关闭后禁止 /api/v1/qa/ask 与 /qa/feedback 问答执行。',
        ],
        'tools' => [
            'name' => 'Agent 工具网关',
            'category' => 'ai',
            'description' => '关闭后 ToolGateway 拒绝工具调用并返回结构化 FEATURE_DISABLED。',
        ],
        'dashboards' => [
            'name' => '看板查询',
            'category' => 'data',
            'description' => '关闭后看板清单/数据 API 返回 503，DashboardQueryService 拒绝查询。',
        ],
        'import' => [
            'name' => 'CSV 导入',
            'category' => 'data',
            'description' => '关闭后导入模板/预览/提交 API 与 ImportService 拒绝执行。',
        ],
        'data_requests' => [
            'name' => '数据请求 B16',
            'category' => 'compliance',
            'description' => '关闭后数据请求创建/处理 API 返回 503。',
        ],
        'retention' => [
            'name' => '留存扫描',
            'category' => 'compliance',
            'description' => '关闭后 retention:scan 跳过扫描，留存摘要 API 返回 503。',
        ],
        'archive_export' => [
            'name' => '归档导出',
            'category' => 'data',
            'description' => '关闭后归档导出包 API 与 ArchiveExportService 拒绝执行。',
        ],
        'archive' => [
            'name' => '归档查询与清理',
            'category' => 'data',
            'description' => '关闭后归档只读查询、归档状态与 pack:cleanup-archives 拒绝执行。',
        ],
        'pack_upgrade' => [
            'name' => '行业包升级与覆盖层',
            'category' => 'platform',
            'description' => '关闭后同包升级、回滚、覆盖层写入 API 与 pack:upgrade/rollback/repair 拒绝执行。',
        ],
        'pack_switch' => [
            'name' => '受控行业切换',
            'category' => 'platform',
            'description' => '关闭后受控切换 SW1-SW10 API 与 pack:switch 拒绝执行。',
        ],
        'tenant_init' => [
            'name' => '租户初始化安装',
            'category' => 'platform',
            'description' => '关闭后租户创建、包预览/安装/参数/激活 API 与安装任务拒绝执行；只读目录/报告保留。',
        ],
        'admin_panel' => [
            'name' => 'Filament 管理端',
            'category' => 'ui',
            'description' => '关闭后 /admin 面板返回 503 维护响应；API 与 CLI 不受影响。',
        ],
        'h5' => [
            'name' => 'H5/PWA 前端入口',
            'category' => 'ui',
            'description' => '关闭后 /h5 入口返回 503 维护响应；静态资源文件保留。',
        ],
        'backup' => [
            'name' => '运维备份作业',
            'category' => 'ops',
            'description' => '通过 BACKUP_ENABLED=0 关闭 scripts/ops/backup.sh 与 docker backup 服务执行。',
        ],
    ],

];
