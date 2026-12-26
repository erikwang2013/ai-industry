<?php

namespace App\Http\Controllers\Api\V1\Entity;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Query\RecordApiQuery;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequestId;
use App\Models\SysUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Context;

class EntityExportController extends Controller
{
    use ResolvesApiActor;

    public function __construct(
        private readonly RecordApiQuery $records,
        private readonly OperationLogger $logger,
    ) {}

    public function export(Request $request, string $entity): Response|JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $result = $this->records->exportRows($user, $tenantId, $entity, $request->query());
        $schema = $result['schema'];

        $overrides = [
            'tenant_id' => $tenantId,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
            'pack_id' => $schema->packId,
            'pack_version' => $schema->packVersion,
        ];
        $requestId = $this->requestId($request);
        if ($requestId !== null) {
            $overrides['request_id'] = $requestId;
        }

        $this->logger->log(
            action: 'export',
            objectType: $schema->entityKey,
            objectId: null,
            after: [
                'entity' => $schema->entityKey,
                'format' => 'csv',
                'fields' => $result['fields'],
                'rows' => count($result['rows']),
                'filter_fields' => $result['filter_fields'],
            ],
            overrides: $overrides,
        );

        $csv = $this->buildCsv($result['fields'], $result['rows']);
        $filename = $schema->entityKey.'_export_'.now()->format('YmdHis').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  list<string>  $fields
     * @param  list<array<string, mixed>>  $rows
     */
    private function buildCsv(array $fields, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $fields, ',', '"', '');

        foreach ($rows as $row) {
            $line = [];
            foreach ($fields as $field) {
                $line[] = $this->csvCell($row[$field] ?? null);
            }
            fputcsv($handle, $line, ',', '"', '');
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return is_string($csv) ? $csv : '';
    }

    private function csvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return is_string($encoded) ? $encoded : '';
        }
        $text = (string) $value;
        if (! is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }

    private function requestId(Request $request): ?string
    {
        $requestId = $request->attributes->get(RequestId::ATTRIBUTE) ?? Context::get(RequestId::ATTRIBUTE);

        return is_string($requestId) && $requestId !== '' ? $requestId : null;
    }

    private function requireTenant(Request $request, SysUser $user): int
    {
        $tenantId = $this->tenantId($request, $user);
        if ($tenantId <= 0 || $tenantId !== (int) $user->tenant_id) {
            throw new RbacAccessDeniedException('tenant_mismatch');
        }

        return $tenantId;
    }
}
