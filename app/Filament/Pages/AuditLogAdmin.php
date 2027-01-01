<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminPage;
use App\Filament\Support\ConfigValueMasker;
use App\Models\OperationLog;
use Illuminate\Contracts\Support\Htmlable;
use Throwable;

/**
 * Read-only B12 audit log viewer for the selected tenant. Filters by action,
 * result and object type; detail JSON is re-masked defensively before display.
 */
class AuditLogAdmin extends AdminPage
{
    protected string $view = 'filament.pages.audit-log-admin';

    protected static ?string $slug = 'audit-logs';

    public function getTitle(): string|Htmlable
    {
        return __('Audit Logs');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Audit Logs');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 9;

    protected static string $requiredPermission = 'admin:audit:read';

    protected static string $permissionResource = 'audit';

    private const LIST_LIMIT = 100;

    public string $filterAction = '';

    public string $filterResult = '';

    public string $filterObjectType = '';

    /** @var array<string, mixed>|null */
    public ?array $detail = null;

    public function resetFilters(): void
    {
        $this->clearMessages();
        $this->filterAction = '';
        $this->filterResult = '';
        $this->filterObjectType = '';
        $this->detail = null;
    }

    public function select(int $id): void
    {
        $this->clearMessages();
        $log = OperationLog::query()
            ->where('tenant_id', $this->currentTenantId())
            ->whereKey($id)
            ->first();

        if (! $log instanceof OperationLog) {
            $this->detail = null;
            $this->fail(__('Audit log not found.'));

            return;
        }

        $masker = app(ConfigValueMasker::class);
        $this->detail = [
            'id' => (int) $log->id,
            'created_at' => $log->created_at->format('Y-m-d H:i:s'),
            'actor_type' => $log->actor_type,
            'actor_id' => $log->actor_id,
            'terminal' => $log->terminal,
            'action' => $log->action,
            'object_type' => $log->object_type,
            'object_id' => $log->object_id,
            'result' => $log->result,
            'reason' => $log->reason,
            'request_id' => $log->request_id,
            'business_no' => $log->business_no,
            'ip' => $log->ip,
            'before_json' => $this->encodeJson($masker->redact($log->before_json)),
            'after_json' => $this->encodeJson($masker->redact($log->after_json)),
        ];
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
        $rows = [];
        $total = 0;
        $loadError = null;

        try {
            $query = OperationLog::query()->where('tenant_id', $tenantId);
            $action = trim($this->filterAction);

            if ($action !== '') {
                $query->where('action', 'like', $action.'%');
            }

            if ($this->filterResult !== '') {
                $query->where('result', $this->filterResult);
            }

            $objectType = trim($this->filterObjectType);

            if ($objectType !== '') {
                $query->where('object_type', $objectType);
            }

            $total = (clone $query)->count();
            $logs = $query->orderByDesc('id')->limit(self::LIST_LIMIT)->get();

            foreach ($logs as $log) {
                $rows[] = [
                    'id' => (int) $log->id,
                    'created_at' => $log->created_at->format('Y-m-d H:i:s'),
                    'actor' => $log->actor_type.($log->actor_id !== null ? ' #'.$log->actor_id : ''),
                    'terminal' => $log->terminal,
                    'action' => $log->action,
                    'object' => trim($log->object_type.($log->object_id !== null ? ' #'.$log->object_id : '')),
                    'result' => $log->result,
                    'reason' => $log->reason,
                ];
            }
        } catch (Throwable) {
            $loadError = __('Failed to load audit logs.');
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'limit' => self::LIST_LIMIT,
            'loadError' => $loadError,
        ];
    }

    private function encodeJson(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';
    }
}
