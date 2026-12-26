<?php

namespace App\Domain\Partner;

use App\Domain\Audit\OperationLogger;
use App\Models\PartnerMaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * B17 partner master (supplier/customer/partner) tenant-scoped CRUD with
 * immutable code after creation, reference-protected deletion and B12 audit.
 */
class PartnerMasterService
{
    public const TYPE_SUPPLIER = 'supplier';

    public const TYPE_CUSTOMER = 'customer';

    public const TYPE_PARTNER = 'partner';

    public const TYPES = [self::TYPE_SUPPLIER, self::TYPE_CUSTOMER, self::TYPE_PARTNER];

    public const STATUS_ENABLED = 'enabled';

    public const STATUS_DISABLED = 'disabled';

    public const STATUSES = [self::STATUS_ENABLED, self::STATUS_DISABLED];

    private const CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/';

    public function __construct(
        private readonly OperationLogger $logger,
        private readonly PartnerReferenceChecker $references,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  type, status, q
     * @return array{items: list<PartnerMaster>, total: int}
     */
    public function list(int $tenantId, array $filters = [], int $page = 1, int $pageSize = 20): array
    {
        $query = PartnerMaster::query()->where('tenant_id', $tenantId);

        $type = $this->nullableString($filters['type'] ?? null);

        if ($type !== null) {
            if (! in_array($type, self::TYPES, true)) {
                throw $this->invalid('type', 'Partner type must be supplier, customer or partner.');
            }

            $query->where('type', $type);
        }

        $status = $this->nullableString($filters['status'] ?? null);

        if ($status !== null) {
            if (! in_array($status, self::STATUSES, true)) {
                throw $this->invalid('status', 'Partner status must be enabled or disabled.');
            }

            $query->where('status', $status);
        }

        $q = $this->nullableString($filters['q'] ?? null);

        if ($q !== null) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
            $needle = '%'.$escaped.'%';

            $query->where(function (Builder $builder) use ($needle): void {
                $builder->where('code', 'like', $needle)
                    ->orWhere('name', 'like', $needle)
                    ->orWhere('contact_name', 'like', $needle);
            });
        }

        $total = (clone $query)->count();
        $items = $query->orderBy('id')->forPage($page, $pageSize)->get()->all();

        return ['items' => array_values($items), 'total' => $total];
    }

    /**
     * @throws PartnerMasterException
     */
    public function find(int $tenantId, int $id): PartnerMaster
    {
        $partner = PartnerMaster::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        if (! $partner instanceof PartnerMaster) {
            throw new PartnerMasterException(
                PartnerMasterException::NOT_FOUND,
                "Partner [{$id}] was not found.",
                404,
            );
        }

        return $partner;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws PartnerMasterException
     * @throws QueryException
     */
    public function create(int $tenantId, array $data): PartnerMaster
    {
        $code = $this->parseCode($data['code'] ?? null);
        $type = $this->parseType($data['type'] ?? null);
        $name = $this->parseName($data['name'] ?? null);
        $category = array_key_exists('category', $data) ? $this->optionalString($data['category'], 32, 'category') : null;
        $contactName = array_key_exists('contact_name', $data) ? $this->optionalString($data['contact_name'], 64, 'contact_name') : null;
        $contactPhone = array_key_exists('contact_phone', $data) ? $this->optionalString($data['contact_phone'], 32, 'contact_phone') : null;
        $contactEmail = array_key_exists('contact_email', $data) ? $this->optionalEmail($data['contact_email']) : null;
        $status = array_key_exists('status', $data) ? $this->parseStatus($data['status']) : self::STATUS_ENABLED;

        $exists = PartnerMaster::query()
            ->where('tenant_id', $tenantId)
            ->where('code', $code)
            ->exists();

        if ($exists) {
            throw $this->codeExists($code);
        }

        try {
            return DB::transaction(function () use (
                $tenantId,
                $code,
                $type,
                $name,
                $category,
                $contactName,
                $contactPhone,
                $contactEmail,
                $status,
            ): PartnerMaster {
                $partner = new PartnerMaster;
                $partner->fill([
                    'tenant_id' => $tenantId,
                    'code' => $code,
                    'type' => $type,
                    'name' => $name,
                    'category' => $category,
                    'contact_name' => $contactName,
                    'contact_phone' => $contactPhone,
                    'contact_email' => $contactEmail,
                    'status' => $status,
                ]);
                $partner->save();

                $this->logger->log(
                    action: 'partner.create',
                    objectType: 'partner_master',
                    objectId: (string) $partner->id,
                    before: null,
                    after: $this->snapshot($partner),
                    overrides: ['tenant_id' => $tenantId],
                );

                return $partner;
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw $this->codeExists($code);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws PartnerMasterException
     * @throws QueryException
     */
    public function update(int $tenantId, int $id, array $data): PartnerMaster
    {
        return DB::transaction(function () use ($tenantId, $id, $data): PartnerMaster {
            $partner = PartnerMaster::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if (! $partner instanceof PartnerMaster) {
                throw new PartnerMasterException(
                    PartnerMasterException::NOT_FOUND,
                    "Partner [{$id}] was not found.",
                    404,
                );
            }

            if (array_key_exists('code', $data)) {
                if (! is_string($data['code'])) {
                    throw $this->invalid('code', 'Partner code must be a string.');
                }

                if (trim($data['code']) !== $partner->code) {
                    throw new PartnerMasterException(
                        PartnerMasterException::CODE_IMMUTABLE,
                        'Partner code cannot be changed after creation.',
                        422,
                        ['code' => ['Partner code cannot be changed after creation.']],
                    );
                }
            }

            $changes = [];

            if (array_key_exists('type', $data)) {
                $changes['type'] = $this->parseType($data['type']);
            }

            if (array_key_exists('name', $data)) {
                $changes['name'] = $this->parseName($data['name']);
            }

            if (array_key_exists('category', $data)) {
                $changes['category'] = $this->optionalString($data['category'], 32, 'category');
            }

            if (array_key_exists('contact_name', $data)) {
                $changes['contact_name'] = $this->optionalString($data['contact_name'], 64, 'contact_name');
            }

            if (array_key_exists('contact_phone', $data)) {
                $changes['contact_phone'] = $this->optionalString($data['contact_phone'], 32, 'contact_phone');
            }

            if (array_key_exists('contact_email', $data)) {
                $changes['contact_email'] = $this->optionalEmail($data['contact_email']);
            }

            if (array_key_exists('status', $data)) {
                $changes['status'] = $this->parseStatus($data['status']);
            }

            $before = $this->snapshot($partner);

            if ($changes !== []) {
                $partner->fill($changes);
            }

            $partner->save();

            $this->logger->log(
                action: 'partner.update',
                objectType: 'partner_master',
                objectId: (string) $partner->id,
                before: $before,
                after: $this->snapshot($partner),
                overrides: ['tenant_id' => $tenantId],
            );

            return $partner;
        });
    }

    /**
     * Delete only when the reference checker reports zero references; callers
     * should disable referenced partners instead.
     *
     * @throws PartnerMasterException
     * @throws QueryException
     */
    public function delete(int $tenantId, int $id): void
    {
        DB::transaction(function () use ($tenantId, $id): void {
            $partner = PartnerMaster::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if (! $partner instanceof PartnerMaster) {
                throw new PartnerMasterException(
                    PartnerMasterException::NOT_FOUND,
                    "Partner [{$id}] was not found.",
                    404,
                );
            }

            $references = $this->references->referenceCount($tenantId, $partner);

            if ($references > 0) {
                throw new PartnerMasterException(
                    PartnerMasterException::IN_USE,
                    "Partner [{$partner->code}] is referenced ({$references}) and cannot be deleted; disable it instead.",
                    409,
                );
            }

            $before = $this->snapshot($partner);
            $partner->delete();

            $this->logger->log(
                action: 'partner.delete',
                objectType: 'partner_master',
                objectId: (string) $partner->id,
                before: $before,
                after: null,
                overrides: ['tenant_id' => $tenantId],
            );
        });
    }

    private function parseCode(mixed $value): string
    {
        if (! is_string($value)) {
            throw $this->invalid('code', 'Partner code must be a string.');
        }

        $code = trim($value);

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw $this->invalid('code', 'Partner code must be 1..32 chars of letters/digits/._- and start with a letter or digit.');
        }

        return $code;
    }

    private function parseType(mixed $value): string
    {
        if (! is_string($value) || ! in_array($value, self::TYPES, true)) {
            throw $this->invalid('type', 'Partner type must be supplier, customer or partner.');
        }

        return $value;
    }

    private function parseName(mixed $value): string
    {
        if (! is_string($value)) {
            throw $this->invalid('name', 'Partner name must be a string.');
        }

        $name = trim($value);

        if ($name === '' || mb_strlen($name) > 128) {
            throw $this->invalid('name', 'Partner name must be 1..128 characters.');
        }

        return $name;
    }

    private function parseStatus(mixed $value): string
    {
        if (! is_string($value) || ! in_array($value, self::STATUSES, true)) {
            throw $this->invalid('status', 'Partner status must be enabled or disabled.');
        }

        return $value;
    }

    private function optionalString(mixed $value, int $max, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw $this->invalid($field, "Partner {$field} must be a string.");
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > $max) {
            throw $this->invalid($field, "Partner {$field} must be at most {$max} characters.");
        }

        return $trimmed;
    }

    private function optionalEmail(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw $this->invalid('contact_email', 'Partner contact_email must be a string.');
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (strlen($trimmed) > 128 || filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            throw $this->invalid('contact_email', 'Partner contact_email must be a valid email address (max 128 chars).');
        }

        return $trimmed;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function codeExists(string $code): PartnerMasterException
    {
        return new PartnerMasterException(
            PartnerMasterException::CODE_EXISTS,
            "Partner code [{$code}] already exists.",
            409,
            ['code' => ["Partner code [{$code}] already exists."]],
        );
    }

    private function invalid(string $field, string $message): PartnerMasterException
    {
        return new PartnerMasterException(
            PartnerMasterException::INVALID,
            $message,
            422,
            [$field => [$message]],
        );
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $info = $exception->errorInfo;

        return is_array($info) && ($info[0] ?? null) === '23505';
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(PartnerMaster $partner): array
    {
        return [
            'id' => $partner->id,
            'tenant_id' => $partner->tenant_id,
            'code' => $partner->code,
            'type' => $partner->type,
            'name' => $partner->name,
            'category' => $partner->category,
            'contact_name' => $partner->contact_name,
            'contact_phone' => $partner->contact_phone,
            'contact_email' => $partner->contact_email,
            'status' => $partner->status,
            'stats' => $partner->stats,
        ];
    }
}
