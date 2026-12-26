<?php

namespace Tests\Feature;

use App\Domain\Pack\PackHealthChecker;
use App\Domain\Pack\PackManifest;
use App\Domain\Pack\SqlNaming;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use App\Models\SysConfig;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class PackHealthCheckerTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    private function checker(): PackHealthChecker
    {
        return $this->app->make(PackHealthChecker::class);
    }

    /**
     * @return array{0: SysTenant, 1: PackRegistry}
     */
    private function installedTenant(): array
    {
        $registry = $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $this->installMoldDirect($tenant, 'health-key-'.bin2hex(random_bytes(4)), 1);

        return [$tenant, $registry];
    }

    /**
     * @return array<string, array{name: string, ok: bool, detail?: string}>
     */
    private function checksByName(PackHealthChecker $checker, int $tenantId): array
    {
        $report = $checker->check($tenantId);
        $byName = [];
        foreach ($report['checks'] as $check) {
            $byName[$check['name']] = $check;
        }
        $this->assertNotSame([], $byName);

        return $byName;
    }

    private function assertReportContains(PackHealthChecker $checker, int $tenantId, string $expected): void
    {
        $report = $checker->check($tenantId);
        $this->assertFalse($report['ok']);
        $this->assertStringContainsString($expected, implode("\n", $report['errors']));
    }

    /**
     * @param  callable(array<mixed>): array<mixed>  $mutator
     */
    private function corruptDefinition(int $tenantId, string $type, string $code, callable $mutator, bool $recompute = true): void
    {
        $definition = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', $type)
            ->where('code', $code)
            ->firstOrFail();
        $body = $definition->body_json;
        $definition->body_json = $mutator($body);
        if ($recompute) {
            $definition->checksum = PackManifest::checksumFor($definition->body_json);
        }
        $definition->save();
    }

    public function test_healthy_install_passes_all_checks_without_activation(): void
    {
        [$tenant] = $this->installedTenant();
        $checker = $this->checker();
        $report = $checker->check($tenant->id);

        $this->assertTrue($report['ok']);
        $this->assertSame($tenant->id, $report['tenant_id']);
        $this->assertSame('MOLD', $report['pack_id']);
        $this->assertSame('1.0.0', $report['pack_version']);
        $this->assertSame('installing', $report['binding_status']);
        $this->assertSame([], $report['errors']);
        $this->assertSame(
            ['tenant', 'binding', 'manifest', 'schema', 'tables', 'columns', 'indexes', 'constraints', 'roles', 'definitions', 'dictionaries', 'config'],
            array_column($report['checks'], 'name'),
        );
        foreach ($report['checks'] as $check) {
            $this->assertTrue($check['ok'], $check['name']);
        }
        $this->assertSame('status=provisioning', $report['checks'][0]['detail'] ?? null);

        $tenant->refresh();
        $this->assertSame('provisioning', $tenant->status);
        $this->assertNull($tenant->current_pack_id);
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('installing', $binding->binding_status);
        $this->assertNull($binding->activated_at);
        $this->assertSame(0, OperationLog::query()->where('action', 'pack.activate')->count());
    }

    public function test_missing_and_unbound_tenants_return_early_failures(): void
    {
        $checker = $this->checker();
        $missingId = 987654;
        $missing = $checker->check($missingId);
        $this->assertFalse($missing['ok']);
        $this->assertSame([[
            'name' => 'tenant',
            'ok' => false,
            'detail' => "Tenant [{$missingId}] does not exist.",
        ]], $missing['checks']);
        $this->assertSame(["Tenant [{$missingId}] does not exist."], $missing['errors']);
        $this->assertNull($missing['pack_id']);
        $this->assertNull($missing['binding_status']);

        $tenant = $this->wizardTenant();
        $unbound = $checker->check($tenant->id);
        $this->assertFalse($unbound['ok']);
        $this->assertSame([
            ['name' => 'tenant', 'ok' => true, 'detail' => 'status=provisioning'],
            ['name' => 'binding', 'ok' => false, 'detail' => "Tenant [{$tenant->id}] has no pack binding."],
        ], $unbound['checks']);
        $this->assertSame(["Tenant [{$tenant->id}] has no pack binding."], $unbound['errors']);
        $this->assertNull($unbound['pack_id']);
        $this->assertNull($unbound['pack_version']);
    }

    public function test_detects_column_index_constraint_and_table_corruption(): void
    {
        $checker = $this->checker();
        [$tenant] = $this->installedTenant();
        $schema = 'tenant_'.$tenant->id;

        $physical = SqlNaming::physicalTable('mold_project');
        DB::statement('alter table "'.$schema.'"."'.$physical.'" drop column "remark"');
        $columnErrors = $checker->check($tenant->id)['errors'];
        $this->assertContains(
            '[columns] Table ['.$physical.'] column count mismatch (expected 22, found 21).',
            $columnErrors,
        );
        $this->assertContains("[columns] Missing column [{$physical}.remark] in schema [{$schema}].", $columnErrors);
        $this->assertSame(21, (int) (DB::selectOne(
            'select count(*) as c from information_schema.columns where table_schema = ? and table_name = ?',
            [$schema, $physical],
        )->c ?? -1));

        $index = $this->dropFirstPackIndex($tenant);
        $byName = $this->checksByName($checker, $tenant->id);
        $this->assertFalse($byName['indexes']['ok']);
        $this->assertStringContainsString(
            "Missing index [{$index}] on table [{$physical}] in schema [{$schema}].",
            (string) ($byName['indexes']['detail'] ?? ''),
        );

        DB::statement('alter table "'.$schema.'"."'.$physical.'" drop constraint "fk_mold_project_parent_id"');
        $byName = $this->checksByName($checker, $tenant->id);
        $this->assertFalse($byName['constraints']['ok']);
        $this->assertStringContainsString(
            "Missing constraint [fk_mold_project_parent_id] on table [{$physical}] in schema [{$schema}].",
            (string) ($byName['constraints']['detail'] ?? ''),
        );

        DB::statement('drop table "'.$schema.'"."'.$physical.'" cascade');
        $byName = $this->checksByName($checker, $tenant->id);
        $this->assertTrue($byName['schema']['ok']);
        $this->assertFalse($byName['tables']['ok']);
        $this->assertStringContainsString(
            "Missing table [{$physical}] in schema [{$schema}].",
            (string) ($byName['tables']['detail'] ?? ''),
        );
        $this->assertFalse($byName['columns']['ok']);
    }

    public function test_detects_dropped_schema_as_schema_failure(): void
    {
        $checker = $this->checker();
        [$tenant] = $this->installedTenant();
        $schema = 'tenant_'.$tenant->id;
        DB::statement('drop schema "'.$schema.'" cascade');

        $report = $checker->check($tenant->id);
        $this->assertFalse($report['ok']);
        $byName = $this->checksByName($checker, $tenant->id);
        $this->assertFalse($byName['schema']['ok']);
        $this->assertSame("Schema [{$schema}] does not exist.", $byName['schema']['detail'] ?? null);
        foreach (['tables', 'columns', 'indexes', 'constraints'] as $section) {
            $this->assertFalse($byName[$section]['ok'], $section);
            $this->assertSame("Schema [{$schema}] does not exist.", $byName[$section]['detail'] ?? null);
        }
        $this->assertContains("[schema] Schema [{$schema}] does not exist.", $report['errors']);
    }

    public function test_detects_roles_dictionaries_config_and_asset_checksum_corruption(): void
    {
        $checker = $this->checker();
        [$tenant] = $this->installedTenant();
        $tenantId = $tenant->id;

        SysRole::query()->where('tenant_id', $tenantId)->where('role_code', 'R1')->firstOrFail()->delete();
        $r2 = SysRole::query()->where('tenant_id', $tenantId)->where('role_code', 'R2')->firstOrFail();
        $r2->enabled = false;
        $r2->save();

        DictionaryItem::query()
            ->where('tenant_id', $tenantId)
            ->where('dict_code', 'MOLD.project_status')
            ->where('item_code', 'designing')
            ->firstOrFail()
            ->delete();

        SysConfig::query()
            ->where('tenant_id', $tenantId)
            ->where('scope', 'pack')
            ->where('pack_id', 'MOLD')
            ->where('config_key', 'coding.mold_no')
            ->firstOrFail()
            ->delete();

        $tableAsset = PackInstalledAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('asset_type', 'table')
            ->where('asset_key', SqlNaming::physicalTable('mold_project'))
            ->firstOrFail();
        $tableAsset->checksum = 'tampered';
        $tableAsset->save();

        $indexAsset = PackInstalledAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('asset_type', 'index')
            ->orderBy('asset_key')
            ->firstOrFail();
        $indexKey = $indexAsset->asset_key;
        $indexAsset->checksum = 'tampered';
        $indexAsset->save();

        $constraintAsset = PackInstalledAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('asset_type', 'constraint')
            ->where('asset_key', 'fk_mold_project_parent_id')
            ->firstOrFail();
        $constraintAsset->checksum = 'tampered';
        $constraintAsset->save();

        $report = $checker->check($tenantId);
        $this->assertFalse($report['ok']);
        $joined = implode("\n", $report['errors']);
        $this->assertStringContainsString("[roles] Role [R1] is missing or disabled for tenant [{$tenantId}].", $joined);
        $this->assertStringContainsString("[roles] Role [R2] is missing or disabled for tenant [{$tenantId}].", $joined);
        $this->assertStringContainsString('[dictionaries] Dictionary [MOLD.project_status] has 5 enabled items, expected at least 6.', $joined);
        $this->assertStringContainsString('[config] Coding rule [coding.mold_no] is missing from configuration.', $joined);
        $this->assertStringContainsString('[columns] Asset [table:'.SqlNaming::physicalTable('mold_project').'] checksum mismatch.', $joined);
        $this->assertStringContainsString("[indexes] Asset [index:{$indexKey}] checksum mismatch.", $joined);
        $this->assertStringContainsString('[constraints] Asset [constraint:fk_mold_project_parent_id] checksum mismatch.', $joined);

        $byName = $this->checksByName($checker, $tenantId);
        foreach (['roles', 'dictionaries', 'config', 'columns', 'indexes', 'constraints'] as $section) {
            $this->assertFalse($byName[$section]['ok'], $section);
        }
        $this->assertTrue($byName['schema']['ok']);
        $this->assertTrue($byName['tables']['ok']);
        $this->assertTrue($byName['definitions']['ok']);
    }

    public function test_detects_definition_validation_and_checksum_failures(): void
    {
        $checker = $this->checker();
        [$tenant] = $this->installedTenant();
        $tenantId = $tenant->id;

        $this->corruptDefinition($tenantId, 'state', 'mold_project', function (array $body): array {
            $body['initial'] = 'bogus';

            return $body;
        });
        $this->corruptDefinition($tenantId, 'form', 'F1', function (array $body): array {
            $body['name'] = '';

            return $body;
        });
        $this->corruptDefinition($tenantId, 'automation', 'A1', function (array $body): array {
            $body['trigger'] = ['type' => 'whenever'];

            return $body;
        });
        $this->corruptDefinition($tenantId, 'automation', 'A2', function (array $body): array {
            $body['actions'] = [['type' => 'update_record', 'sql' => 'drop table x']];

            return $body;
        });
        $this->corruptDefinition($tenantId, 'agent', 'G1', function (array $body): array {
            $body['prompt'] = '../secret.md';

            return $body;
        });
        $this->corruptDefinition($tenantId, 'role', 'R1', function (array $body): array {
            $body['archetype'] = 'invalid_arch';

            return $body;
        });
        $this->corruptDefinition($tenantId, 'poka_yoke', 'PY1', function (array $body): array {
            $body['code'] = '';

            return $body;
        });

        $report = $checker->check($tenantId);
        $this->assertFalse($report['ok']);
        $joined = implode("\n", $report['errors']);
        $this->assertStringContainsString('[definitions] Definition [state:mold_project] initial state [bogus] is not declared in states.', $joined);
        $this->assertStringContainsString('[definitions] Definition [form:F1] name is required.', $joined);
        $this->assertStringContainsString('[definitions] Definition [automation:A1] trigger.type must be one of: event, schedule, manual.', $joined);
        $this->assertStringContainsString('[definitions] Definition [automation:A2] actions[0].sql is not allowed.', $joined);
        $this->assertStringContainsString('[definitions] Definition [agent:G1] prompt must be a safe relative path.', $joined);
        $this->assertStringContainsString('[definitions] Definition [role:R1] archetype must be one of:', $joined);
        $this->assertStringContainsString('[definitions] Definition [poka_yoke:PY1] code must be a non-empty string when present.', $joined);

        $this->corruptDefinition($tenantId, 'dashboard', 'DB1', function (array $body): array {
            $body['widgets'] = [['type' => 'statistic', 'title' => 'x', 'query' => ['entity' => 'mold_project', 'sql' => 'select 1']]];

            return $body;
        });
        $this->assertReportContains($checker, $tenantId, '[definitions] Definition [dashboard:DB1] widgets[0].query.sql is not allowed.');

        $this->corruptDefinition($tenantId, 'dashboard', 'DB1', function (array $body): array {
            $body['widgets'] = [['type' => 'statistic', 'title' => 'x', 'query' => ['entity' => 'mold_project', 'raw' => 'x']]];

            return $body;
        });
        $this->assertReportContains($checker, $tenantId, '[definitions] Definition [dashboard:DB1] widgets[0].query has disallowed key [raw].');

        $this->corruptDefinition($tenantId, 'dashboard', 'DB1', function (array $body): array {
            $body['widgets'] = [['type' => 'statistic', 'title' => 'x', 'query' => ['entity' => 'unknown_entity']]];

            return $body;
        });
        $this->assertReportContains($checker, $tenantId, '[definitions] Definition [dashboard:DB1] widgets[0].query.entity [unknown_entity] is not a known entity.');

        $this->corruptDefinition($tenantId, 'form', 'F1', fn (array $body): array => []);
        $this->assertReportContains($checker, $tenantId, '[definitions] Definition [form:F1] has an empty body_json.');

        $this->corruptDefinition($tenantId, 'form', 'F1', fn (array $body): array => ['code' => 'F1', 'name' => 'Sneaky', 'entity' => 'mold_project'], false);
        $this->assertReportContains($checker, $tenantId, '[definitions] Definition [form:F1] checksum mismatch.');
    }

    public function test_detects_definition_and_asset_coverage_gaps(): void
    {
        $checker = $this->checker();
        [$tenant] = $this->installedTenant();
        $tenantId = $tenant->id;

        PackInstalledDefinition::query()->where('tenant_id', $tenantId)->where('def_type', 'dashboard')->where('code', 'DB1')->firstOrFail()->delete();
        PackInstalledDefinition::query()->where('tenant_id', $tenantId)->where('def_type', 'state')->where('code', 'mold_project')->firstOrFail()->delete();
        PackInstalledDefinition::query()->where('tenant_id', $tenantId)->where('def_type', 'poka_yoke')->where('code', 'PY3')->firstOrFail()->delete();
        PackInstalledDefinition::query()->where('tenant_id', $tenantId)->where('def_type', 'form')->where('code', 'F1')->firstOrFail()->delete();
        PackInstalledAsset::query()->where('tenant_id', $tenantId)->where('asset_type', 'form')->where('asset_key', 'F1')->firstOrFail()->delete();

        $report = $checker->check($tenantId);
        $this->assertFalse($report['ok']);
        $joined = implode("\n", $report['errors']);
        $this->assertStringContainsString('[definitions] Missing definition [dashboard:DB1].', $joined);
        $this->assertStringContainsString('[definitions] Missing state definition [state:mold_project].', $joined);
        $this->assertStringContainsString('[definitions] Installed poka_yoke definitions are fewer than the manifest rules.', $joined);
        $this->assertStringContainsString('[definitions] Manifest form [F1] is missing from installed assets.', $joined);
        $this->assertStringContainsString('[definitions] Missing definition [form:F1].', $joined);
    }

    public function test_detects_manifest_corruption_and_redacts_binding_paths(): void
    {
        $checker = $this->checker();

        [$tenantA] = $this->installedTenant();
        PackRegistry::query()->where('pack_id', 'MOLD')->where('version', '1.0.0')->firstOrFail()->delete();
        $reportA = $checker->check($tenantA->id);
        $this->assertFalse($reportA['ok']);
        $this->assertContains('[manifest] Pack [MOLD v1.0.0] is not present in pack registry.', $reportA['errors']);
        $byNameA = $this->checksByName($checker, $tenantA->id);
        $this->assertFalse($byNameA['manifest']['ok']);
        $this->assertTrue($byNameA['schema']['ok']);

        [$tenantB] = $this->installedTenant();
        $bindingB = TenantPackBinding::query()->where('tenant_id', $tenantB->id)->firstOrFail();
        $snapshot = is_array($bindingB->config_snapshot) ? $bindingB->config_snapshot : [];
        $snapshot['manifest_checksum'] = 'wrong-checksum';
        $bindingB->config_snapshot = $snapshot;
        $bindingB->save();
        $reportB = $checker->check($tenantB->id);
        $this->assertFalse($reportB['ok']);
        $this->assertContains('[manifest] Binding manifest checksum does not match published pack checksum.', $reportB['errors']);
        $byNameB = $this->checksByName($checker, $tenantB->id);
        $this->assertTrue($byNameB['binding']['ok']);
        $this->assertFalse($byNameB['manifest']['ok']);

        [$tenantC] = $this->installedTenant();
        $bindingC = TenantPackBinding::query()->where('tenant_id', $tenantC->id)->firstOrFail();
        $bindingC->schema_name = base_path().'/evil-schema';
        $bindingC->save();
        $reportC = $checker->check($tenantC->id);
        $this->assertFalse($reportC['ok']);
        $byNameC = $this->checksByName($checker, $tenantC->id);
        $this->assertFalse($byNameC['binding']['ok']);
        $detail = (string) ($byNameC['binding']['detail'] ?? '');
        $this->assertStringContainsString('[path]', $detail);
        $this->assertStringContainsString('does not match tenant schema', $detail);
        $this->assertNoInternalPaths($detail);
        $this->assertNoInternalPaths(implode("\n", $reportC['errors']));
        $this->assertTrue($byNameC['schema']['ok']);
        $this->assertTrue($byNameC['tables']['ok']);
    }
}
