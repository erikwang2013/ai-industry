<x-filament-panels::page>
    <div class="adm-stack">
        @if ($notice)
            <div class="adm-flash-ok">{{ $notice }}</div>
        @endif
        @if ($errorMessage)
            <div class="adm-flash-err">{{ $errorMessage }}</div>
        @endif
        @if ($loadError)
            <div class="adm-flash-err">{{ $loadError }}</div>
        @endif

        <div class="adm-card">
            <div class="adm-row adm-between">
                <h2 class="adm-section-title" style="margin: 0;">{{ __('Agent Runs (total') }} {{ $total }} {{ __(' records, showing the latest') }} {{ $limit }} {{ __(' records)') }}</h2>
                <button type="button" class="adm-btn adm-btn-sm" wire:click="resetFilters">{{ __('Reset Filters') }}</button>
            </div>
            <div class="adm-toolbar" style="margin-top: 12px;">
                <div class="adm-field">
                    <label class="adm-label" for="adm-agent-code">{{ __('Agent Code') }}</label>
                    <input id="adm-agent-code" class="adm-input" type="search" wire:model.live.debounce.300ms="filterAgent" placeholder="{{ __('e.g. sales_assistant') }}">
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-agent-status">{{ __('Run Status') }}</label>
                    <select id="adm-agent-status" class="adm-select" wire:model.live="filterStatus">
                        <option value="">{{ __('All') }}</option>
                        <option value="running">running</option>
                        <option value="succeeded">succeeded</option>
                        <option value="failed">failed</option>
                        <option value="schema_failed">schema_failed</option>
                        <option value="blocked">blocked</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label class="adm-label" for="adm-agent-feedback">{{ __('User Feedback') }}</label>
                    <select id="adm-agent-feedback" class="adm-select" wire:model.live="filterFeedback">
                        <option value="">{{ __('All') }}</option>
                        <option value="accept">accept</option>
                        <option value="reject">reject</option>
                        <option value="correct">correct</option>
                        <option value="none">{{ __('No Feedback') }}</option>
                    </select>
                </div>
            </div>
            <div class="adm-hint">{{ __('Read-only view: agent runs and user feedback are written by the runtime service; sensitive fields in input/output follow audit redaction rules and display as [REDACTED].') }}</div>
        </div>

        <div class="adm-card">
            @if ($rows === [])
                <div class="adm-empty">{{ __('No agent runs yet.') }}</div>
                <div class="adm-hint" style="text-align: center;">{{ __('This tenant has no agent runs or feedback yet. Run records appear here after agent jobs execute.') }}</div>
            @else
                <div class="adm-table-wrap">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>{{ __('Created At') }}</th>
                                <th>Agent</th>
                                <th>{{ __('Trigger') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th>{{ __('Model / Prompt Version') }}</th>
                                <th>{{ __('Tokens (in/out)') }}</th>
                                <th>{{ __('Cost') }}</th>
                                <th>{{ __('User Feedback') }}</th>
                                <th>{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="agent-run-{{ $row['id'] }}">
                                    <td>{{ $row['created_at'] ?? '-' }}</td>
                                    <td><span class="adm-code">{{ $row['agent_code'] }}</span></td>
                                    <td>{{ $row['trigger_type'] }}<div class="adm-muted">{{ $row['trigger_source'] }}</div></td>
                                    <td>
                                        <span class="adm-badge {{ $row['status'] === 'succeeded' ? 'adm-badge-ok' : (in_array($row['status'], ['failed', 'schema_failed', 'blocked'], true) ? 'adm-badge-err' : 'adm-badge-muted') }}">{{ $row['status'] }}</span>
                                    </td>
                                    <td>{{ $row['model'] ?? '-' }}<div class="adm-muted">{{ $row['prompt_version'] ?? '-' }}</div></td>
                                    <td>{{ $row['token_input'] }} / {{ $row['token_output'] }}</td>
                                    <td>{{ $row['cost'] }}</td>
                                    <td>
                                        @if ($row['feedback_type'])
                                            <span class="adm-badge {{ $row['feedback_type'] === 'accept' ? 'adm-badge-ok' : ($row['feedback_type'] === 'reject' ? 'adm-badge-err' : 'adm-badge-warn') }}">{{ $row['feedback_type'] }}</span>
                                        @else
                                            <span class="adm-muted">-</span>
                                        @endif
                                    </td>
                                    <td>
                                        <button type="button" class="adm-btn adm-btn-sm" wire:click="select({{ $row['id'] }})">{{ __('Details') }}</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if (is_array($detail))
            <div class="adm-card">
                <div class="adm-row adm-between">
                    <h2 class="adm-section-title" style="margin: 0;">{{ __('Run Details #') }}{{ $detail['id'] }}</h2>
                    <button type="button" class="adm-btn adm-btn-sm" wire:click="closeDetail">{{ __('Close') }}</button>
                </div>
                <div class="adm-grid adm-grid-2" style="margin-top: 12px;">
                    <div><div class="adm-muted">{{ __('Agent Code') }}</div><div class="adm-code">{{ $detail['agent_code'] }}</div></div>
                    <div><div class="adm-muted">{{ __('Status') }}</div><div>{{ $detail['status'] }}</div></div>
                    <div><div class="adm-muted">{{ __('Trigger / Source') }}</div><div>{{ $detail['trigger_type'] }} / {{ $detail['trigger_source'] }}</div></div>
                    <div><div class="adm-muted">{{ __('Model / Prompt Version') }}</div><div>{{ $detail['model'] ?? '-' }} / {{ $detail['prompt_version'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Report Type') }}</div><div>{{ $detail['report_type'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('Cost') }}</div><div>{{ $detail['cost'] }}</div></div>
                    <div><div class="adm-muted">{{ __('Tokens (in / out)') }}</div><div>{{ $detail['token_input'] }} / {{ $detail['token_output'] }}</div></div>
                    <div><div class="adm-muted">{{ __('Start / End') }}</div><div>{{ $detail['started_at'] ?? '-' }} / {{ $detail['finished_at'] ?? '-' }}</div></div>
                    <div><div class="adm-muted">{{ __('User Feedback') }}</div><div>{{ $detail['feedback_type'] ?? __('No Feedback') }}</div></div>
                    <div><div class="adm-muted">{{ __('Feedback Note') }}</div><div>{{ $detail['feedback_note'] ?? '-' }}</div></div>
                </div>
                @if ($detail['error'])
                    <div class="adm-field">
                        <div class="adm-label">{{ __('Error Message') }}</div>
                        <div class="adm-error">{{ $detail['error'] }}</div>
                    </div>
                @endif
                <div class="adm-field">
                    <div class="adm-label">{{ __('Input Summary (masked)') }}</div>
                    <pre class="adm-pre">{{ $detail['input_summary'] }}</pre>
                </div>
                <div class="adm-field">
                    <div class="adm-label">{{ __('Output (masked)') }}</div>
                    @if ($detail['output_json'] === null)
                        <div class="adm-muted">{{ __('No output.') }}</div>
                    @else
                        <pre class="adm-pre">{{ $detail['output_json'] }}</pre>
                    @endif
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
