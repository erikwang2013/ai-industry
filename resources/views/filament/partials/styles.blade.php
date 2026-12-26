<style>
    .adm-login-card {
        background: #ffffff;
        border: 1px solid #e5e7eb;
        border-radius: 12px;
        padding: 28px;
        color: #111827;
        box-shadow: 0 10px 30px rgba(15, 23, 42, .08);
    }
    .adm-context-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 16px;
        padding: 8px 14px;
        border: 1px solid #e5e7eb;
        border-radius: 8px;
        background: #f8fafc;
        color: #374151;
        font-size: 13px;
    }
    .adm-card {
        background: #ffffff;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        padding: 18px;
        color: #111827;
        box-shadow: 0 1px 2px rgba(15, 23, 42, .04);
    }
    .adm-card + .adm-card { margin-top: 16px; }
    .adm-stack { display: flex; flex-direction: column; gap: 16px; }
    .adm-row { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    .adm-between { justify-content: space-between; }
    .adm-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; }
    .adm-grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 16px; }
    .adm-field { display: flex; flex-direction: column; gap: 4px; margin-bottom: 12px; }
    .adm-card .adm-field:last-child { margin-bottom: 0; }
    .adm-label { font-size: 13px; font-weight: 600; color: #374151; }
    .adm-input, .adm-select, .adm-textarea {
        width: 100%;
        box-sizing: border-box;
        border: 1px solid #d1d5db;
        border-radius: 6px;
        padding: 8px 10px;
        background: #ffffff;
        color: #111827;
        font-size: 14px;
        line-height: 1.4;
    }
    .adm-textarea { min-height: 84px; resize: vertical; }
    .adm-code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
    .adm-input:disabled, .adm-select:disabled, .adm-textarea:disabled {
        background: #f3f4f6;
        color: #6b7280;
    }
    .adm-error { color: #b91c1c; font-size: 12px; }
    .adm-hint { color: #6b7280; font-size: 12px; line-height: 1.5; margin: 10px 0 0; }
    .adm-muted { color: #6b7280; }
    .adm-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 8px 14px;
        border: 1px solid #d1d5db;
        border-radius: 6px;
        background: #ffffff;
        color: #111827;
        font-size: 14px;
        line-height: 1.2;
        cursor: pointer;
        text-decoration: none;
    }
    .adm-btn:hover { background: #f3f4f6; }
    .adm-btn:disabled { opacity: .55; cursor: not-allowed; }
    .adm-btn-primary { background: #2563eb; border-color: #2563eb; color: #ffffff; }
    .adm-btn-primary:hover { background: #1d4ed8; }
    .adm-btn-danger { color: #b91c1c; border-color: #fca5a5; }
    .adm-btn-danger:hover { background: #fef2f2; }
    .adm-btn-sm { padding: 4px 10px; font-size: 12px; }
    .adm-btn-block { width: 100%; }
    .adm-link { color: #2563eb; text-decoration: none; cursor: pointer; }
    .adm-link:hover { text-decoration: underline; }
    .adm-badge {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 999px;
        background: #eef2ff;
        color: #3730a3;
        font-size: 12px;
        line-height: 1.5;
        white-space: nowrap;
    }
    .adm-badge-ok { background: #ecfdf5; color: #065f46; }
    .adm-badge-warn { background: #fffbeb; color: #92400e; }
    .adm-badge-err { background: #fef2f2; color: #991b1b; }
    .adm-badge-muted { background: #f3f4f6; color: #4b5563; }
    .adm-flash-ok {
        padding: 10px 12px;
        margin-bottom: 14px;
        border: 1px solid #a7f3d0;
        border-radius: 6px;
        background: #ecfdf5;
        color: #065f46;
        font-size: 14px;
    }
    .adm-flash-err {
        padding: 10px 12px;
        margin-bottom: 14px;
        border: 1px solid #fecaca;
        border-radius: 6px;
        background: #fef2f2;
        color: #991b1b;
        font-size: 14px;
    }
    .adm-table-wrap { overflow-x: auto; }
    .adm-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .adm-table th, .adm-table td {
        padding: 8px 10px;
        border-bottom: 1px solid #e5e7eb;
        text-align: left;
        vertical-align: top;
    }
    .adm-table th { background: #f9fafb; color: #374151; font-weight: 600; white-space: nowrap; }
    .adm-table tr:last-child td { border-bottom: none; }
    .adm-table td.adm-num { text-align: right; white-space: nowrap; }
    .adm-pre {
        margin: 0;
        padding: 12px;
        border-radius: 6px;
        background: #0f172a;
        color: #e2e8f0;
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: 12px;
        line-height: 1.5;
        overflow: auto;
        max-height: 420px;
        white-space: pre-wrap;
        word-break: break-word;
    }
    .adm-toolbar { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; }
    .adm-toolbar .adm-field { margin-bottom: 0; min-width: 150px; flex: 0 1 auto; }
    .adm-toolbar .adm-input, .adm-toolbar .adm-select { min-width: 150px; }
    .adm-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px; }
    .adm-tab {
        padding: 6px 12px;
        border: 1px solid #e5e7eb;
        border-radius: 6px;
        background: #f9fafb;
        color: #374151;
        font-size: 13px;
        cursor: pointer;
    }
    .adm-tab-active { background: #2563eb; border-color: #2563eb; color: #ffffff; }
    .adm-steps { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 16px; }
    .adm-step {
        padding: 6px 10px;
        border-radius: 6px;
        background: #f3f4f6;
        color: #6b7280;
        font-size: 12px;
        white-space: nowrap;
    }
    .adm-step-active { background: #2563eb; color: #ffffff; }
    .adm-step-done { background: #d1fae5; color: #065f46; }
    .adm-drawer {
        position: fixed;
        inset: 0;
        z-index: 1000;
        display: flex;
        justify-content: flex-end;
        background: rgba(15, 23, 42, .45);
    }
    .adm-drawer-panel {
        width: min(760px, 100%);
        height: 100%;
        overflow: auto;
        box-sizing: border-box;
        padding: 20px;
        background: #ffffff;
        color: #111827;
        box-shadow: -8px 0 24px rgba(15, 23, 42, .18);
    }
    .adm-drawer-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 14px;
    }
    .adm-kv { display: grid; grid-template-columns: 150px 1fr; gap: 6px 12px; margin: 0; font-size: 13px; }
    .adm-kv dt { color: #6b7280; }
    .adm-kv dd { margin: 0; color: #111827; word-break: break-word; }
    .adm-section-title { margin: 0 0 10px; font-size: 15px; font-weight: 600; color: #111827; }
    .adm-check { display: inline-flex; align-items: center; gap: 6px; font-size: 14px; color: #111827; }
    .adm-bar-row { display: grid; grid-template-columns: 160px 1fr 64px; gap: 8px; align-items: center; font-size: 12px; margin-bottom: 6px; }
    .adm-bar-track { height: 14px; border-radius: 4px; background: #e5e7eb; overflow: hidden; }
    .adm-bar-fill { height: 100%; border-radius: 4px; background: #2563eb; }
    .adm-bar-value { text-align: right; font-variant-numeric: tabular-nums; }
    .adm-empty { padding: 28px 16px; text-align: center; color: #6b7280; font-size: 14px; }
    .adm-list { margin: 0; padding-left: 18px; font-size: 13px; color: #111827; }
    .adm-list li + li { margin-top: 4px; }
</style>
