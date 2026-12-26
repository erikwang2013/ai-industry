<?php

namespace Tests\Support;

use App\Domain\Pack\SqlNaming;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Shared fixtures for dashboard / query / tool gateway feature tests: extends
 * the DEMO manifest with AI summary fields, a sensitive field flag and a
 * main_object for search_records, adds the matching physical columns and
 * inserts dashboard definitions.
 */
trait AgentDashboardFixtures
{
    protected function configureDemoManifest(bool $withMainObject = true): void
    {
        $registry = PackRegistry::query()->where('pack_id', 'DEMO')->where('version', '1.0.0')->firstOrFail();
        $manifest = $registry->manifest;
        $entities = $manifest['files']['entities']['entities'] ?? [];

        foreach ($entities as &$entity) {
            if (! is_array($entity) || ($entity['key'] ?? null) !== 'demo_item') {
                continue;
            }

            $fields = [];
            foreach ($entity['fields'] ?? [] as $field) {
                if (is_array($field) && ($field['key'] ?? null) === 'secret') {
                    $field['sensitive'] = true;
                }
                $fields[] = $field;
            }

            $existing = array_column($fields, 'key');
            if (! in_array('ai_summary', $existing, true)) {
                $fields[] = ['key' => 'ai_summary', 'type' => 'text'];
            }
            if (! in_array('ai_impact_summary', $existing, true)) {
                $fields[] = ['key' => 'ai_impact_summary', 'type' => 'text'];
            }
            if (! in_array('ai_note', $existing, true)) {
                $fields[] = ['key' => 'ai_note', 'type' => 'text', 'ai' => true];
            }
            if (! in_array('ai_status', $existing, true)) {
                $fields[] = ['key' => 'ai_status', 'type' => 'string', 'length' => 16, 'ai' => true];
            }
            $entity['fields'] = $fields;
        }
        unset($entity);

        $manifest['files']['entities']['entities'] = $entities;
        if ($withMainObject) {
            $manifest['main_object'] = ['key' => 'code', 'label' => '编码', 'entity' => 'demo_item'];
        } else {
            unset($manifest['main_object']);
        }

        $registry->forceFill(['manifest' => $manifest])->save();
    }

    protected function addAgentColumns(int $tenantId): void
    {
        $schema = 'tenant_'.$tenantId;
        $table = SqlNaming::physicalTable('demo_item');
        DB::statement("alter table \"{$schema}\".\"{$table}\" add column if not exists ai_summary text");
        DB::statement("alter table \"{$schema}\".\"{$table}\" add column if not exists ai_impact_summary text");
        DB::statement("alter table \"{$schema}\".\"{$table}\" add column if not exists ai_note text");
        DB::statement("alter table \"{$schema}\".\"{$table}\" add column if not exists ai_status varchar(16)");
    }

    /**
     * @param  array<string, mixed>  $body
     */
    protected function installDashboard(int $tenantId, string $code, array $body): void
    {
        PackInstalledDefinition::create([
            'tenant_id' => $tenantId,
            'pack_id' => 'DEMO',
            'pack_version' => '1.0.0',
            'def_type' => 'dashboard',
            'code' => $code,
            'body_json' => $body,
            'checksum' => hash('sha256', (string) json_encode($body)),
        ]);
    }
}
