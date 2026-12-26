<?php

namespace Tests\Support;

use App\Domain\Automation\AutomationActionExecutor;
use App\Domain\Automation\AutomationDefinitionLoader;
use App\Domain\Automation\AutomationEngine;
use App\Domain\Automation\AutomationException;
use App\Domain\Automation\Contracts\AgentRunDispatcher;
use App\Domain\Automation\Contracts\NotificationSender;
use App\Domain\Pack\SqlNaming;
use App\Models\OperationLog;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/RecordServiceTestCase.php';
require_once __DIR__.'/RecordingNotificationSender.php';
require_once __DIR__.'/RecordingAgentDispatcher.php';

abstract class AutomationTestCase extends RecordServiceTestCase
{
    protected RecordingNotificationSender $notifications;

    protected RecordingAgentDispatcher $agents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->notifications = new RecordingNotificationSender;
        $this->agents = new RecordingAgentDispatcher;
        $this->app->instance(NotificationSender::class, $this->notifications);
        $this->app->instance(AgentRunDispatcher::class, $this->agents);
        $this->app->forgetInstance(AutomationEngine::class);
        $this->app->forgetInstance(AutomationActionExecutor::class);
    }

    /**
     * @param  array<string, mixed>|string  $body
     */
    protected function installAutomation(string $code, array|string $body, ?SysTenant $tenant = null, string $packId = 'DEMO', string $packVersion = '1.0.0'): PackInstalledDefinition
    {
        $tenant ??= $this->tenant;
        $checksum = hash('sha256', is_string($body) ? $body : (string) json_encode($body));

        return PackInstalledDefinition::create([
            'tenant_id' => $tenant->id,
            'pack_id' => $packId,
            'pack_version' => $packVersion,
            'def_type' => 'automation',
            'code' => $code,
            'body_json' => $body,
            'checksum' => $checksum,
        ]);
    }

    protected function removeAutomations(?SysTenant $tenant = null): void
    {
        $tenant ??= $this->tenant;
        PackInstalledDefinition::query()
            ->where('tenant_id', $tenant->id)
            ->where('def_type', 'automation')
            ->delete();
    }

    /**
     * @return Builder<OperationLog>
     */
    protected function automationLogs(?SysTenant $tenant = null): Builder
    {
        $tenant ??= $this->tenant;

        return OperationLog::query()
            ->where('tenant_id', $tenant->id)
            ->where('action', 'like', 'automation.%');
    }

    /**
     * Add an AI/text column to the DEMO demo_item entity for the current test:
     * manifest field declaration plus physical column in the tenant schema.
     *
     * @param  array<string, mixed>  $fieldDefinition
     */
    protected function addDemoItemField(string $key, array $fieldDefinition, string $sqlType = 'text', ?SysTenant $tenant = null, string $backingColumn = ''): void
    {
        $tenant ??= $this->tenant;
        $registry = PackRegistry::query()->where('pack_id', 'DEMO')->where('version', '1.0.0')->firstOrFail();
        $manifest = $registry->manifest;
        $entities = $manifest['files']['entities']['entities'] ?? [];

        foreach ($entities as $index => $entity) {
            if (is_array($entity) && ($entity['key'] ?? null) === 'demo_item') {
                $fields = is_array($entity['fields'] ?? null) ? $entity['fields'] : [];
                $fields[] = array_merge(['key' => $key], $fieldDefinition);
                $entities[$index]['fields'] = $fields;
            }
        }

        $manifest['files']['entities']['entities'] = $entities;
        $registry->forceFill(['manifest' => $manifest])->save();
        $column = $backingColumn !== '' ? $backingColumn : $key;
        DB::statement('alter table "tenant_'.$tenant->id.'"."'.SqlNaming::physicalTable('demo_item').'" add column "'.$column.'" '.$sqlType);
    }

    protected function expectAutomationError(string $errorCode, callable $callback): AutomationException
    {
        try {
            $callback();
        } catch (AutomationException $exception) {
            $this->assertSame($errorCode, $exception->errorCode, $exception->getMessage());

            return $exception;
        }

        $this->fail("Expected AutomationException [{$errorCode}] was not thrown.");
    }

    protected function loader(): AutomationDefinitionLoader
    {
        return $this->app->make(AutomationDefinitionLoader::class);
    }

    /**
     * @param  array<string, mixed>  $trigger
     * @param  list<array<string, mixed>>  $actions
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function baseRule(string $code, array $trigger, array $actions, array $extra = []): array
    {
        return array_merge([
            'code' => $code,
            'name' => 'Rule '.$code,
            'trigger' => $trigger,
            'conditions' => [],
            'actions' => $actions,
        ], $extra);
    }
}
