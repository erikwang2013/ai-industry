<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminPage;
use App\Filament\Support\ConfigValueMasker;
use App\Models\AgentRun;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Throwable;

/**
 * B13 Agent run/feedback inspection for the selected tenant. Runs are written by
 * the Agent runtime, so this page is read-only and degrades to a friendly empty
 * state when no runs exist in the current branch.
 */
class AgentRunAdmin extends AdminPage
{
    protected string $view = 'filament.pages.agent-run-admin';

    protected static ?string $slug = 'agent-runs';

    public function getTitle(): string|Htmlable
    {
        return __('Agent Run Records');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Agent Run Records');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cpu-chip';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 6;

    protected static string $requiredPermission = 'admin:config:read';

    protected static string $permissionResource = 'agent_run';

    private const LIST_LIMIT = 50;

    #[Url]
    public string $filterAgent = '';

    #[Url]
    public string $filterStatus = '';

    #[Url]
    public string $filterFeedback = '';

    /** @var array<string, mixed>|null */
    public ?array $detail = null;

    public function resetFilters(): void
    {
        $this->clearMessages();
        $this->filterAgent = '';
        $this->filterStatus = '';
        $this->filterFeedback = '';
    }

    public function select(int $id): void
    {
        $this->clearMessages();
        $run = AgentRun::query()
            ->where('tenant_id', $this->currentTenantId())
            ->whereKey($id)
            ->first();

        if (! $run instanceof AgentRun) {
            $this->detail = null;
            $this->fail(__('Agent run not found.'));

            return;
        }

        $this->detail = $this->mapRun($run);
    }

    public function closeDetail(): void
    {
        $this->clearMessages();
        $this->detail = null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenantId = $this->currentTenantId();
        $loadError = null;
        $rows = [];
        $total = 0;

        try {
            $query = AgentRun::query()->where('tenant_id', $tenantId);
            $agent = trim($this->filterAgent);

            if ($agent !== '') {
                $query->where('agent_code', $agent);
            }

            if ($this->filterStatus !== '') {
                $query->where('status', $this->filterStatus);
            }

            if (in_array($this->filterFeedback, ['accept', 'reject', 'correct'], true)) {
                $query->where('feedback_type', $this->filterFeedback);
            } elseif ($this->filterFeedback === 'none') {
                $query->whereNull('feedback_type');
            }

            $total = (clone $query)->count();

            $runs = (clone $query)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(self::LIST_LIMIT)
                ->get();

            foreach ($runs as $run) {
                $rows[] = $this->mapRun($run);
            }
        } catch (Throwable) {
            $loadError = __('Failed to load agent runs.');
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'limit' => self::LIST_LIMIT,
            'loadError' => $loadError,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRun(AgentRun $run): array
    {
        $masker = app(ConfigValueMasker::class);

        return [
            'id' => (int) $run->id,
            'agent_code' => $run->agent_code,
            'trigger_type' => $run->trigger_type,
            'trigger_source' => $run->trigger_source,
            'model' => $run->model,
            'prompt_version' => $run->prompt_version,
            'report_type' => $run->report_type,
            'status' => $run->status,
            'error' => $run->error,
            'token_input' => (int) $run->token_input,
            'token_output' => (int) $run->token_output,
            'cost' => (string) $run->cost,
            'feedback_type' => $run->feedback_type,
            'feedback_note' => $run->feedback_note,
            'input_summary' => $this->encodeJson($masker->redact($run->input_summary)),
            'output_json' => $run->output_json === null ? null : $this->encodeJson($masker->redact($run->output_json)),
            'started_at' => $run->started_at->format('Y-m-d H:i:s'),
            'finished_at' => $run->finished_at?->format('Y-m-d H:i:s'),
            'created_at' => $run->created_at->format('Y-m-d H:i:s'),
        ];
    }

    private function encodeJson(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';
    }
}
