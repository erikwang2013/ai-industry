<?php

namespace App\Http\Controllers\Api\V1\Meta;

use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Query\QueryDsl;
use App\Domain\Query\QueryException;
use App\Domain\Query\QueryService;
use App\Domain\Query\RecordApiQuery;
use App\Domain\Record\EntitySchema;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Remote reference search. Returns only id + safe display fields within the
 * actor's data scope and field masking; never joins or returns storage paths.
 */
class LookupController extends Controller
{
    use ResolvesApiActor;

    private const PREFERRED_DISPLAY = ['name', 'title', 'mold_no', 'label', 'code', 'mold_code', 'no'];

    public function __construct(
        private readonly RecordApiQuery $records,
        private readonly QueryService $query,
    ) {}

    public function show(Request $request, string $entity): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->tenantId($request, $user);

        if ($tenantId <= 0 || $tenantId !== (int) $user->tenant_id) {
            throw new RbacAccessDeniedException('tenant_mismatch');
        }

        $q = $this->normalizeQuery($request->query('q'));
        $limit = $this->normalizeLimit($request->query('limit'));

        if ($entity === 'sys_user') {
            return $this->lookupUsers($request, $tenantId, $q, $limit);
        }

        $schema = $this->records->loadSchema($tenantId, $entity);
        $fields = $this->displayFields($user, $schema);
        $searchFields = $this->searchFields($user, $schema);

        if ($q !== null && $searchFields === []) {
            return ApiResponse::success($request, [
                'entity' => $schema->entityKey,
                'items' => [],
                'total' => 0,
                'limit' => $limit,
            ]);
        }

        $options = [
            'fields' => $fields,
            'order_by' => [[$schema->primaryKey, 'asc']],
            'limit' => $limit,
        ];
        if ($q !== null) {
            $options['search'] = $q;
            $options['search_fields'] = $searchFields;
        }

        $result = $this->query->records($tenantId, $schema->entityKey, $options, [
            'user' => $user,
            'authorize' => true,
        ]);

        return ApiResponse::success($request, [
            'entity' => $result['entity'],
            'items' => $result['items'],
            'total' => $result['total'],
            'limit' => $result['limit'],
        ]);
    }

    private function lookupUsers(Request $request, int $tenantId, ?string $q, int $limit): JsonResponse
    {
        $base = DB::table('core.sys_user')
            ->where('tenant_id', $tenantId)
            ->where('status', 'active');

        if ($q !== null) {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
            $base->where(function (Builder $group) use ($term): void {
                $group->orWhere('username', 'ilike', $term)
                    ->orWhere('name', 'ilike', $term);
            });
        }

        $total = (int) (clone $base)->count();
        $rows = $base->select(['id', 'username', 'name'])->orderBy('id')->limit($limit)->get();
        $items = [];
        foreach ($rows->all() as $row) {
            $data = (array) $row;
            $items[] = [
                'id' => (int) $data['id'],
                'username' => is_string($data['username'] ?? null) ? $data['username'] : '',
                'name' => is_string($data['name'] ?? null) ? $data['name'] : '',
            ];
        }

        return ApiResponse::success($request, [
            'entity' => 'sys_user',
            'items' => $items,
            'total' => $total,
            'limit' => $limit,
        ]);
    }

    /**
     * @return list<string>
     */
    private function displayFields(SysUser $user, EntitySchema $schema): array
    {
        $allowed = QueryDsl::allowedColumns($schema);
        $visible = $this->records->visibleKeys($user, $schema);
        $fields = [$schema->primaryKey];
        $display = [];

        foreach (self::PREFERRED_DISPLAY as $candidate) {
            if (count($display) >= 5) {
                break;
            }
            if (! $this->isDisplayable($candidate, $allowed, $visible, $schema->primaryKey)) {
                continue;
            }
            $display[] = $candidate;
            $fields[] = $candidate;
        }

        foreach ($allowed as $key => $meta) {
            if (count($display) >= 5) {
                break;
            }
            if (! $this->isDisplayable($key, $allowed, $visible, $schema->primaryKey) || in_array($key, $display, true)) {
                continue;
            }
            if (! in_array($meta['type'], ['string', 'text', 'enum'], true)) {
                continue;
            }
            $display[] = $key;
            $fields[] = $key;
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private function searchFields(SysUser $user, EntitySchema $schema): array
    {
        $allowed = QueryDsl::allowedColumns($schema);
        $visible = $this->records->visibleKeys($user, $schema);
        $fields = [];

        foreach ($allowed as $key => $meta) {
            if (count($fields) >= 8) {
                break;
            }
            if ($key === $schema->primaryKey || $key === 'tenant_id' || ! isset($visible[$key])) {
                continue;
            }
            if (! in_array($meta['type'], ['string', 'text'], true)) {
                continue;
            }
            if (QueryDsl::isSensitive($meta['def']) || preg_match('/secret|password|token|hash/i', $key) === 1) {
                continue;
            }
            $fields[] = $key;
        }

        return $fields;
    }

    /**
     * @param  array<string, array{type: string, def: array<string, mixed>}>  $allowed
     * @param  array<string, true>  $visible
     */
    private function isDisplayable(string $key, array $allowed, array $visible, string $primaryKey): bool
    {
        if ($key === $primaryKey) {
            return false;
        }
        if ($key === 'tenant_id' || ! isset($allowed[$key]) || ! isset($visible[$key])) {
            return false;
        }
        if (! in_array($allowed[$key]['type'], ['string', 'text', 'enum'], true)) {
            return false;
        }

        return ! QueryDsl::isSensitive($allowed[$key]['def']) && preg_match('/secret|password|token|hash/i', $key) !== 1;
    }

    private function normalizeQuery(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw) || mb_strlen($raw) > 200 || str_contains($raw, "\0")) {
            throw QueryException::validation(['q' => ['q must be a string of at most 200 characters.']]);
        }
        $trimmed = trim($raw);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeLimit(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return 20;
        }
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && ctype_digit($raw)) {
            $value = (int) $raw;
        } else {
            throw QueryException::validation(['limit' => ['limit must be an integer between 1 and 50.']]);
        }
        if ($value < 1) {
            throw QueryException::validation(['limit' => ['limit must be an integer between 1 and 50.']]);
        }

        return min(50, $value);
    }
}
