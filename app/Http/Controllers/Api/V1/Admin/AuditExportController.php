<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Audit\AuditExportService;
use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditExportController extends AdminController
{
    public function __construct(
        private readonly AuditExportService $exporter,
        private readonly OperationLogger $logger,
        PermissionService $permissions,
    ) {
        parent::__construct($permissions);
    }

    public function export(Request $request): StreamedResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:audit:read', 'audit');

        $input = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'action' => ['nullable', 'string', 'max:64'],
            'object_type' => ['nullable', 'string', 'max:64'],
            'object_id' => ['nullable', 'string', 'max:128'],
            'result' => ['nullable', 'in:success,denied,error'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50000'],
        ]);

        $filters = [
            'tenant_id' => $tenantId,
            'from' => isset($input['from']) ? (string) $input['from'] : null,
            'to' => isset($input['to']) ? (string) $input['to'] : null,
            'action' => isset($input['action']) ? (string) $input['action'] : null,
            'object_type' => isset($input['object_type']) ? (string) $input['object_type'] : null,
            'object_id' => isset($input['object_id']) ? (string) $input['object_id'] : null,
            'result' => isset($input['result']) ? (string) $input['result'] : null,
            'limit' => isset($input['limit']) ? (int) $input['limit'] : 10000,
        ];

        $this->logger->log(
            action: 'audit.export',
            objectType: 'operation_log',
            after: [
                'filters' => array_merge($filters, ['tenant_id' => $tenantId]),
            ],
            overrides: [
                'tenant_id' => $tenantId,
                'actor_type' => 'human',
                'actor_id' => (int) $user->id,
                'terminal' => 'api',
            ],
        );

        $filename = 'audit-export-ten'.(int) $tenantId.'-'.now()->format('YmdHis').'.ndjson';

        return response()->stream(function () use ($filters): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            foreach ($this->exporter->export($filters) as $row) {
                fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => 'application/x-ndjson; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
