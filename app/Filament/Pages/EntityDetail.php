<?php

namespace App\Filament\Pages;

use App\Domain\Attachment\AttachmentPolicy;
use App\Domain\Query\QueryException;
use App\Domain\Query\QueryService;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Filament\Support\AdminPage;
use App\Filament\Support\EntityCatalog;
use App\Filament\Support\HasOperationLogDrawer;
use App\Models\Attachment;
use App\Models\SysUser;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Throwable;

/**
 * Generic record detail: fields cropped by FieldMasker, reference summaries
 * resolved through QueryService (tenant + data scope + permission enforced)
 * and a B12 operation log drawer.
 */
class EntityDetail extends AdminPage
{
    use HasOperationLogDrawer;

    protected string $view = 'filament.pages.entity-detail';

    protected static ?string $slug = 'entities/detail';

    public function getTitle(): string|Htmlable
    {
        return __('Record Details');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Record Details');
    }

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public string $entity = '';

    #[Url]
    public int $recordId = 0;

    public string $recordTitle = '';

    /** @var array<string, mixed> */
    public array $record = [];

    /** @var list<array{key: string, label: string, type: string, value: mixed}> */
    public array $fieldDefs = [];

    /** @var list<array{field: string, label: string, summary: string, url: string|null}> */
    public array $relations = [];

    /** @var list<array<string, mixed>> */
    public array $attachments = [];

    public bool $canEdit = false;

    public function mount(): void
    {
        if ($this->entity === '') {
            $this->entity = (string) request()->query('entity', '');
        }

        if ($this->recordId <= 0) {
            $this->recordId = (int) request()->query('recordId', 0);
        }

        $ctx = $this->ctx();
        $user = $this->user();
        $tenantId = $ctx->tenantId();
        $catalog = app(EntityCatalog::class);
        $keys = $catalog->readableKeys($user, $tenantId);

        if ($this->entity === '' || $this->recordId <= 0) {
            abort(404);
        }

        if (! in_array($this->entity, $keys, true)) {
            abort(403, __('No permission to access this entity'));
        }

        try {
            $schema = app(EntitySchemaLoader::class)->load($tenantId, $this->entity);
            $result = app(QueryService::class)->findOne($tenantId, $this->entity, $this->recordId, [
                'user' => $user,
                'authorize' => true,
            ]);
        } catch (QueryException $exception) {
            abort($exception->httpStatus >= 400 ? $exception->httpStatus : 400, $exception->getMessage());
        } catch (RecordException $exception) {
            abort(404, $exception->getMessage());
        }

        $this->record = $result['record'];
        $this->fieldDefs = $this->buildFieldDefs($schema, $this->record);
        $this->relations = $this->buildRelations($schema, $tenantId, $user, $keys);
        $this->attachments = $this->loadAttachments($tenantId, $user);
        $this->recordTitle = $this->titleOf($this->record, '#'.$this->recordId);
        $this->canEdit = ($this->record['record_status'] ?? 'active') === 'active'
            && $catalog->can($user, $this->entity, 'update');
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<array{key: string, label: string, type: string, value: mixed}>
     */
    private function buildFieldDefs(EntitySchema $schema, array $record): array
    {
        $fields = [];

        foreach ($schema->fields as $key => $definition) {
            if (! array_key_exists($key, $record)) {
                continue;
            }

            $fields[] = [
                'key' => $key,
                'label' => EntityCatalog::fieldLabel($key, $definition),
                'type' => is_string($definition['type'] ?? null) ? $definition['type'] : 'string',
                'value' => $record[$key],
            ];
        }

        foreach (['record_status', 'version', 'created_at', 'updated_at', 'created_by', 'updated_by', 'id'] as $key) {
            if (array_key_exists($key, $record) && ! in_array($key, array_column($fields, 'key'), true)) {
                $fields[] = [
                    'key' => $key,
                    'label' => $key,
                    'type' => 'string',
                    'value' => $record[$key],
                ];
            }
        }

        return $fields;
    }

    /**
     * @param  list<string>  $readableKeys
     * @return list<array{field: string, label: string, summary: string, url: string|null}>
     */
    private function buildRelations(EntitySchema $schema, int $tenantId, SysUser $user, array $readableKeys): array
    {
        $relations = [];

        foreach ($schema->fields as $key => $definition) {
            if (($definition['type'] ?? null) !== 'reference') {
                continue;
            }

            $value = $this->record[$key] ?? null;

            if (! is_numeric($value) || (int) $value <= 0) {
                continue;
            }

            $refId = (int) $value;
            $ref = is_string($definition['ref'] ?? null) ? $definition['ref'] : '';
            $label = EntityCatalog::fieldLabel($key, $definition);
            $summary = $ref !== '' ? $ref.' #'.$refId : '#'.$refId;
            $url = null;

            if ($ref === 'sys_user') {
                $target = SysUser::query()->where('tenant_id', $tenantId)->find($refId);
                $summary = $target instanceof SysUser
                    ? trim($target->name.' ('.$target->username.')')
                    : __('User #').$refId;
            } elseif ($ref !== '' && in_array($ref, $readableKeys, true)) {
                try {
                    $related = app(QueryService::class)->findOne($tenantId, $ref, $refId, [
                        'user' => $user,
                        'authorize' => true,
                    ]);
                    $summary = $this->titleOf($related['record'], $ref.' #'.$refId);
                    $url = self::getUrl(['entity' => $ref, 'recordId' => $refId]);
                } catch (Throwable) {
                    $summary = __('Related record is not visible or has been deleted');
                }
            }

            $relations[] = [
                'field' => $key,
                'label' => $label,
                'summary' => $summary,
                'url' => $url,
            ];
        }

        return $relations;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadAttachments(int $tenantId, SysUser $user): array
    {
        $rows = [];
        $policy = app(AttachmentPolicy::class);

        $attachments = Attachment::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', $this->entity)
            ->where('business_id', $this->recordId)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        foreach ($attachments as $attachment) {
            if (! $policy->canReadAttachment($user, $tenantId, $attachment)) {
                continue;
            }

            $rows[] = [
                'id' => (int) $attachment->id,
                'field_code' => $attachment->field_code,
                'filename' => (string) $attachment->filename,
                'mime' => (string) $attachment->mime,
                'size_bytes' => (int) $attachment->size_bytes,
                'sensitivity_level' => (string) $attachment->sensitivity_level,
                'created_at' => $attachment->created_at->format('Y-m-d H:i:s'),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function titleOf(array $record, string $fallback): string
    {
        foreach (['name', 'title', 'mold_no', 'code', 'no'] as $key) {
            if (isset($record[$key]) && is_scalar($record[$key]) && (string) $record[$key] !== '') {
                return (string) $record[$key];
            }
        }

        return $fallback;
    }
}
