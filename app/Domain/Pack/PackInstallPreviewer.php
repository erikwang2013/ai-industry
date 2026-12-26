<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\SchemaManager;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Builds the design 01 §3.2 preview report without persistent side effects.
 *
 * DDL legality is verified by creating a temporary preview_<tenant>_<token>
 * schema inside a transaction, executing the generated DDL and rolling the
 * transaction back, then dropping the schema defensively.
 *
 * @phpstan-import-type PreviewReport from PackInstallSupport
 */
final class PackInstallPreviewer
{
    public function __construct(
        private readonly DdlGenerator $ddl,
        private readonly SchemaManager $schemas,
        private readonly PackInstallSupport $support,
    ) {}

    /**
     * @return PreviewReport
     *
     * @throws PackInstallException
     */
    public function preview(int $tenantId, string $packId, ?string $version = null): array
    {
        $tenant = SysTenant::query()->whereKey($tenantId)->first();

        if ($tenant === null) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Tenant [{$tenantId}] was not found.",
                404,
            );
        }

        $row = $this->support->resolvePack($packId, $version);
        $manifest = PackManifestHydrator::hydrate($row);
        $schema = $this->schemas->tenantSchema($tenantId);
        $conflicts = $this->support->compatibilityConflicts($manifest, $row);

        if ($tenant->status !== 'provisioning') {
            $conflicts[] = "Tenant [{$tenantId}] status [{$tenant->status}] is not provisioning.";
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('binding_status', PackInstallSupport::ACTIVE_BINDING_STATUSES)
            ->first();

        if ($binding !== null) {
            $conflicts[] = "Tenant [{$tenantId}] already has a binding in status [{$binding->binding_status}] for pack [{$binding->pack_id}].";
        }

        if ($this->schemas->schemaExists($schema)) {
            $conflicts[] = "Schema [{$schema}] already exists.";
        }

        $estimated = 0;
        $ddlGenerated = false;
        $plan = null;
        $connectionName = $this->support->adminConnectionName();

        try {
            $plan = $this->ddl->plan($manifest, $schema, $connectionName);
            $estimated = $this->support->estimateDuration(count($plan->statements));
            $ddlGenerated = true;
        } catch (Throwable $error) {
            $conflicts[] = 'DDL generation failed: '.$error->getMessage();
        }

        if ($plan === null) {
            $plan = new DdlPlan($schema, [], []);
        }

        if ($ddlGenerated) {
            $ddlConflict = $this->validatePreviewDdl($manifest, $tenantId, $connectionName);

            if ($ddlConflict !== null) {
                $conflicts[] = $ddlConflict;
            }
        }

        return $this->support->buildReport($tenant, $manifest, $plan, $estimated, $conflicts);
    }

    private function validatePreviewDdl(PackManifest $manifest, int $tenantId, ?string $connectionName): ?string
    {
        $previewSchema = DdlGenerator::previewSchemaName($tenantId);
        $db = DB::connection($connectionName);
        $level = $db->transactionLevel();
        $conflict = null;

        try {
            $previewPlan = $this->ddl->plan($manifest, $previewSchema, $connectionName);
            $db->beginTransaction();
            $db->statement('create schema '.SqlNaming::quote($previewSchema));
            $this->ddl->execute($previewPlan, $connectionName);
        } catch (Throwable $error) {
            $conflict = 'DDL validation failed: '.$error->getMessage();
        } finally {
            while ($db->transactionLevel() > $level) {
                try {
                    $db->rollBack();
                } catch (Throwable) {
                    break;
                }
            }

            try {
                $db->statement('drop schema if exists '.SqlNaming::quote($previewSchema).' cascade');
            } catch (Throwable) {
                // The rollback above already removed the temporary schema on a healthy connection.
            }
        }

        return $conflict;
    }
}
