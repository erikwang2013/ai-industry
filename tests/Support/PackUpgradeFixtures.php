<?php

namespace Tests\Support;

use App\Domain\Pack\PackPublisher;
use App\Domain\Pack\SqlNaming;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

trait PackUpgradeFixtures
{
    use TenantWizardFixtures;

    /** @var list<string> */
    private array $trackedUpgradeDirs = [];

    protected function cleanupPackUpgradeFixtures(): void
    {
        foreach ($this->trackedUpgradeDirs as $dir) {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }
        $this->trackedUpgradeDirs = [];
        Storage::disk('local')->deleteDirectory('pack-snapshots');
    }

    protected function moldUpgradeFixture(bool $failExecute = false, bool $removeCancelled = false): string
    {
        $dir = sys_get_temp_dir().'/ai-industry-mold-1.1.0-'.bin2hex(random_bytes(6));
        File::copyDirectory(base_path('tests/Fixtures/packs/mold'), $dir);
        $this->trackedUpgradeDirs[] = $dir;

        $manifest = (string) file_get_contents($dir.'/manifest.yaml');
        file_put_contents($dir.'/manifest.yaml', preg_replace('/^version: 1\.0\.0$/m', 'version: 1.1.0', $manifest, 1));

        $entities = (string) file_get_contents($dir.'/entities.yaml');
        $entities = str_replace(
            "    validations:\n",
            "      - key: planned_finish\n        type: date\n    validations:\n",
            $entities,
        );
        $entities = str_replace(
            "    unique_keys:\n",
            "      - columns: [planned_finish]\n    unique_keys:\n",
            $entities,
        );
        file_put_contents($dir.'/entities.yaml', $entities);

        $dictionaries = (string) file_get_contents($dir.'/dictionaries.yaml');
        if ($removeCancelled) {
            $dictionaries = str_replace("      - code: cancelled\n        label: 已取消\n", '', $dictionaries);
            $states = (string) file_get_contents($dir.'/states.yaml');
            $states = str_replace("  - code: cancelled\n    label: 已取消\n    is_terminal: true\n    is_exception: true\n    sensitive: true\n", '', $states);
            $states = str_replace("  - code: cancel\n    from: [\"*\"]\n    to: cancelled\n    requires_approval: true\n    trigger: manual\n", '', $states);
            file_put_contents($dir.'/states.yaml', $states);
        }
        $dictionaries = rtrim($dictionaries)."\n      - code: on_hold\n        label: 暂缓\n";
        file_put_contents($dir.'/dictionaries.yaml', $dictionaries);

        $indexName = $failExecute ? 'idx_mold_project_status_due' : 'idx_mold_project_planned_finish';
        file_put_contents($dir.'/migrations/1.1.0.yaml', <<<YAML
- version: 1.1.0
  steps:
    - type: add_column
      entity: mold_project
      field:
        key: planned_finish
        type: date
    - type: add_index
      entity: mold_project
      columns: [planned_finish]
      name: {$indexName}
    - type: alter_column_nullable
      entity: mold_project
      field: planned_finish
      nullable: true
    - type: add_dictionary_item
      dict_code: MOLD.project_status
      item_code: on_hold
      item_label: 暂缓
YAML);

        return $dir;
    }

    protected function publishMoldUpgradeFixture(bool $failExecute = false, bool $removeCancelled = false): PackRegistry
    {
        $dir = $this->moldUpgradeFixture($failExecute, $removeCancelled);

        return $this->app->make(PackPublisher::class)->publish($dir, '1.1.0')->registry;
    }

    /**
     * Publishes MOLD 1.0.0, installs it and marks tenant/binding active.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{0: SysTenant, 1: PackRegistry}
     */
    protected function activeMoldTenant(array $overrides = []): array
    {
        $registry = $this->publishMoldFixture();
        $tenant = $this->wizardTenant($overrides);
        $this->installMoldDirect($tenant, 'upgrade-install-'.bin2hex(random_bytes(4)), 1);

        $tenant->status = 'active';
        $tenant->current_pack_id = 'MOLD';
        $tenant->current_pack_version = '1.0.0';
        $tenant->save();

        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $binding->binding_status = 'active';
        $binding->activated_at = now();
        $binding->save();

        return [$tenant->refresh(), $registry];
    }

    protected function insertMoldRow(int $tenantId, string $moldNo, string $name = 'Test Mold'): int
    {
        $schema = 'tenant_'.$tenantId;
        $table = SqlNaming::physicalTable('mold_project');
        $row = DB::selectOne(
            'insert into "'.$schema.'"."'.$table.'" (tenant_id, mold_no, name, status) values (?, ?, ?, ?) returning id',
            [$tenantId, $moldNo, $name, 'designing'],
        );

        return (int) ($row->id ?? 0);
    }
}
