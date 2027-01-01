<?php

namespace App\Filament\Pages;

use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Query\QueryException;
use App\Domain\Query\QueryService;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Filament\Support\AdminPage;
use App\Filament\Support\EntityCatalog;
use App\Filament\Support\HasOperationLogDrawer;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/**
 * Generic entity list: entity picker, search, dynamic filters and columns are
 * all derived from the active pack manifest; reads go through QueryService so
 * RBAC, data scope, field masking and sensitive-read audit stay in one place.
 */
class EntityList extends AdminPage
{
    use HasOperationLogDrawer;

    protected string $view = 'filament.pages.entity-list';

    protected static ?string $slug = 'entities';

    public function getTitle(): string|Htmlable
    {
        return __('Business Data');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Business Data');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Business Data');
    }

    protected static ?int $navigationSort = 10;

    #[Url]
    public string $entity = '';

    public string $search = '';

    /** @var list<array{field?: string, op?: string, value?: string}> */
    public array $filters = [];

    public string $filterField = '';

    public string $filterOp = 'eq';

    public string $filterValue = '';

    public int $limit = 50;

    public function updatedEntity(): void
    {
        $this->resetFilters();
        $this->closeLogs();
    }

    public function addFilter(): void
    {
        $field = trim($this->filterField);

        if ($field === '') {
            return;
        }

        $this->filters[] = [
            'field' => $field,
            'op' => $this->filterOp !== '' ? $this->filterOp : 'eq',
            'value' => trim($this->filterValue),
        ];
        $this->filterField = '';
        $this->filterOp = 'eq';
        $this->filterValue = '';
    }

    public function removeFilter(int $index): void
    {
        unset($this->filters[$index]);
        $this->filters = array_values($this->filters);
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->filters = [];
        $this->filterField = '';
        $this->filterOp = 'eq';
        $this->filterValue = '';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $ctx = $this->ctx();
        $user = $this->user();
        $tenantId = $ctx->tenantId();
        $catalog = app(EntityCatalog::class);
        $keys = $catalog->readableKeys($user, $tenantId);
        $requested = $this->entity !== '' ? $this->entity : (string) request()->query('entity', '');

        if ($requested !== '' && ! in_array($requested, $keys, true)) {
            abort(403, __('No permission to access this entity'));
        }

        if ($keys === []) {
            return [
                'entities' => [],
                'entity' => '',
                'schema' => null,
                'items' => [],
                'columns' => [],
                'searchFields' => [],
                'filterFields' => [],
                'canCreate' => false,
                'error' => null,
                'emptyReason' => __('No business entities are accessible to this account. Ensure the tenant has an industry pack installed and entity read permissions granted.'),
            ];
        }

        $entity = $requested !== '' ? $requested : $keys[0];
        $this->entity = $entity;
        $loader = app(EntitySchemaLoader::class);
        $error = null;
        $items = [];
        $columns = [];
        $schema = null;
        $searchFields = [];
        $filterFields = [];
        $searchFieldKeys = [];

        try {
            $schema = $loader->load($tenantId, $entity);
            $searchFieldKeys = $this->searchableFields($schema);
            $filterFields = $this->filterableFields($schema);
            $this->limit = max(1, min(200, $this->limit));

            $options = [
                'limit' => $this->limit,
                'search_fields' => $searchFieldKeys,
            ];
            $search = trim($this->search);

            if ($search !== '') {
                if ($searchFieldKeys === []) {
                    throw QueryException::validation(['search' => [__('This entity has no searchable text fields.')]]);
                }

                $options['search'] = $search;
            } else {
                unset($options['search_fields']);
            }

            $filters = $this->buildFilters($schema);

            if ($filters !== []) {
                $options['filters'] = $filters;
            }

            $result = app(QueryService::class)->records($tenantId, $entity, $options, [
                'user' => $user,
                'authorize' => true,
            ]);
            $items = $result['items'];
            $columns = $this->columns($schema, $items);
        } catch (RbacAccessDeniedException) {
            abort(403, __('No permission to access this entity'));
        } catch (QueryException $exception) {
            if ($exception->httpStatus === 403) {
                abort(403, $exception->getMessage());
            }

            $error = $exception->errors !== [] ? $this->firstError($exception->errors) : $exception->getMessage();
        } catch (RecordException $exception) {
            $error = $exception->getMessage();
        }

        return [
            'entities' => $keys,
            'entity' => $entity,
            'schema' => $schema,
            'items' => $items,
            'columns' => $columns,
            'searchFields' => $searchFieldKeys,
            'filterFields' => $filterFields,
            'canCreate' => $catalog->can($user, $entity, 'create'),
            'error' => $error,
            'emptyReason' => null,
        ];
    }

    /**
     * @return list<string>
     */
    private function searchableFields(EntitySchema $schema): array
    {
        $fields = [];

        foreach ($schema->fields as $key => $definition) {
            $type = $definition['type'] ?? null;

            if (in_array($type, ['string', 'text'], true) && $schema->hasColumn($key)) {
                $fields[] = $key;
            }
        }

        return array_slice($fields, 0, 5);
    }

    /**
     * @return list<array{key: string, label: string, type: string}>
     */
    private function filterableFields(EntitySchema $schema): array
    {
        $fields = [];

        foreach ($schema->fields as $key => $definition) {
            $type = $definition['type'] ?? null;

            if (is_string($type) && $type !== 'computed' && $schema->hasColumn($key)) {
                $fields[] = [
                    'key' => $key,
                    'label' => EntityCatalog::fieldLabel($key, $definition),
                    'type' => $type,
                ];
            }
        }

        foreach (['id' => 'integer', 'record_status' => 'string', 'created_at' => 'datetime'] as $key => $type) {
            if ($schema->hasColumn($key)) {
                $fields[] = ['key' => $key, 'label' => $key, 'type' => $type];
            }
        }

        return $fields;
    }

    /**
     * @return list<array{field: string, op: string, value: mixed}>
     */
    private function buildFilters(EntitySchema $schema): array
    {
        $types = [];

        foreach ($this->filterableFields($schema) as $field) {
            $types[$field['key']] = $field['type'];
        }

        $filters = [];

        foreach ($this->filters as $row) {
            $field = $row['field'] ?? '';
            $op = $row['op'] ?? 'eq';
            $raw = $row['value'] ?? '';

            if ($field === '' || ! isset($types[$field])) {
                continue;
            }

            $type = $types[$field];

            if ($op === 'is_null') {
                $value = in_array(strtolower((string) $raw), ['1', 'true', 'yes', __('Yes')], true);
            } elseif (in_array($op, ['in', 'not_in'], true)) {
                $parts = array_values(array_filter(array_map('trim', explode(',', (string) $raw)), static fn (string $v): bool => $v !== ''));
                $value = array_map(fn (string $v): mixed => $this->castValue($v, $type), $parts);
            } else {
                $value = $this->castValue((string) $raw, $type);
            }

            $filters[] = ['field' => $field, 'op' => $op, 'value' => $value];
        }

        return $filters;
    }

    private function castValue(string $value, string $type): mixed
    {
        if (in_array($type, ['integer', 'bigint'], true) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        if ($type === 'boolean') {
            $lower = strtolower($value);

            if (in_array($lower, ['1', 'true', 'yes', __('Yes')], true)) {
                return true;
            }

            if (in_array($lower, ['0', 'false', 'no', __('No')], true)) {
                return false;
            }
        }

        return $value;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{key: string, label: string}>
     */
    private function columns(EntitySchema $schema, array $items): array
    {
        $keys = [];

        foreach ($items as $item) {
            foreach (array_keys($item) as $key) {
                $keys[$key] = true;
            }
        }

        $ordered = [];

        if ($keys !== []) {
            foreach (array_keys($schema->fields) as $key) {
                if (isset($keys[$key])) {
                    $ordered[] = $key;
                }
            }

            foreach (['record_status', 'version', 'updated_at', 'id'] as $key) {
                if (isset($keys[$key]) && ! in_array($key, $ordered, true)) {
                    $ordered[] = $key;
                }
            }
        } else {
            foreach (array_keys($schema->fields) as $key) {
                if (($schema->fields[$key]['type'] ?? null) !== 'computed' && $schema->hasColumn($key)) {
                    $ordered[] = $key;
                }
            }

            foreach (['record_status', 'version', 'updated_at'] as $key) {
                if ($schema->hasColumn($key)) {
                    $ordered[] = $key;
                }
            }
        }

        $columns = [];

        foreach (array_slice($ordered, 0, 9) as $key) {
            $definition = $schema->fields[$key] ?? ['label' => $key];
            $columns[] = ['key' => $key, 'label' => EntityCatalog::fieldLabel($key, $definition)];
        }

        return $columns;
    }
}
