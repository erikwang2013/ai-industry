<?php

namespace Tests\Feature;

use App\Domain\Pack\PackManifest;
use App\Domain\Pack\PackManifestValidator;
use Tests\Support\PackTestHelpers;
use Tests\TestCase;

class ConsPackContractTest extends TestCase
{
    use PackTestHelpers;

    private ?PackManifest $resolved = null;

    private function manifest(): PackManifest
    {
        return $this->resolved ??= $this->app->make(PackManifestValidator::class)
            ->validate(base_path('packs/cons'))
            ->requireManifest();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function entitiesByKey(): array
    {
        $out = [];
        foreach ($this->manifest()->entities() as $index => $entity) {
            $key = $entity['key'] ?? null;
            $this->assertIsString($key, "entity[{$index}].key");
            $this->assertArrayNotHasKey($key, $out, "Duplicate entity [{$key}].");
            $out[$key] = $entity;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<string>
     */
    private function codesOf(array $items, string $label): array
    {
        $codes = [];
        foreach ($this->byCode($items, $label) as $code => $_) {
            $codes[] = $code;
        }

        return $codes;
    }

    /**
     * @param  array<string, array<string, mixed>>  $entities
     * @return array<string, array<string, true>>
     */
    private function fieldsByEntity(array $entities): array
    {
        $systemColumns = ['id', 'tenant_id', 'record_status', 'version', 'created_at', 'created_by', 'updated_at', 'updated_by'];
        $out = [];
        foreach ($entities as $entityKey => $entity) {
            $fields = $entity['fields'] ?? null;
            $this->assertIsArray($fields, "entity {$entityKey} fields");
            $allowed = array_fill_keys($systemColumns, true);
            foreach ($fields as $index => $fieldRaw) {
                $field = $this->map($fieldRaw, "entity {$entityKey} fields[{$index}]");
                $fieldKey = $field['key'] ?? null;
                $this->assertIsString($fieldKey);
                $allowed[$fieldKey] = true;
            }
            $out[$entityKey] = $allowed;
        }

        return $out;
    }

    public function test_catalogs_match_complete_pack_counts(): void
    {
        $manifest = $this->manifest();

        $this->assertSame($this->codeRange('R', 1, 17), $this->codesOf($manifest->roles(), 'role'));
        $this->assertSame($this->codeRange('F', 1, 30), $this->codesOf($manifest->forms(), 'form'));
        $this->assertSame($this->codeRange('A', 1, 26), $this->codesOf($manifest->automations(), 'automation'));
        $this->assertSame($this->codeRange('G', 1, 9), $this->codesOf($manifest->agents(), 'agent'));
        $this->assertSame($this->codeRange('DB', 1, 10), $this->codesOf($manifest->dashboards(), 'dashboard'));
        $this->assertSame($this->codeRange('PY', 1, 28), $this->codesOf($manifest->pokaYoke(), 'poka_yoke'));
        $this->assertCount(25, $this->byCode($manifest->entities(), 'entity'));
        $this->assertCount(23, $this->byCode($manifest->dictionaries(), 'dictionary'));
    }

    public function test_roles_forms_actions_and_dashboards_are_mutually_consistent(): void
    {
        $manifest = $this->manifest();
        $entities = $this->entitiesByKey();
        $fieldsByEntity = $this->fieldsByEntity($entities);
        $forms = $this->byCode($manifest->forms(), 'form');
        $dashboards = $this->byCode($manifest->dashboards(), 'dashboard');
        $automations = $this->byCode($manifest->automations(), 'automation');
        $roles = $this->byCode($manifest->roles(), 'role');

        $roleForms = [];
        $roleDashboards = [];
        $grantedActions = [];
        foreach ($roles as $roleCode => $role) {
            $permissions = $this->map($role['permissions'] ?? null, "role {$roleCode} permissions");
            foreach ($this->stringList($permissions['forms'] ?? [], "role {$roleCode} forms") as $formCode) {
                $roleForms[$formCode][] = $roleCode;
            }
            foreach ($this->stringList($permissions['dashboards'] ?? [], "role {$roleCode} dashboards") as $dashboardCode) {
                $roleDashboards[$dashboardCode][] = $roleCode;
            }
            foreach (array_keys($this->map($permissions['entities'] ?? [], "role {$roleCode} entities")) as $entityKey) {
                $this->assertArrayHasKey($entityKey, $entities, "role {$roleCode} references unknown entity {$entityKey}");
            }
            foreach ($this->stringList($permissions['actions'] ?? [], "role {$roleCode} actions") as $action) {
                $grantedActions[$action] = true;
            }
        }

        foreach (array_keys($roleForms) as $formCode) {
            $this->assertArrayHasKey($formCode, $forms, "role form grant references unknown form {$formCode}");
        }
        foreach (array_keys($roleDashboards) as $dashboardCode) {
            $this->assertArrayHasKey($dashboardCode, $dashboards, "role dashboard grant references unknown dashboard {$dashboardCode}");
        }

        foreach ($forms as $formCode => $form) {
            $entityKey = $form['entity'] ?? null;
            $this->assertIsString($entityKey);
            $this->assertArrayHasKey($entityKey, $entities, "form {$formCode} entity {$entityKey}");

            $formRoles = $this->stringList($form['roles'] ?? [], "form {$formCode} roles");
            $this->assertNotEmpty($formRoles, "form {$formCode} roles");
            $granted = $roleForms[$formCode] ?? [];
            sort($formRoles);
            sort($granted);
            $this->assertSame($granted, $formRoles, "form {$formCode} roles must mirror role permissions");

            $titleField = $form['title_field'] ?? null;
            $this->assertIsString($titleField);
            $this->assertArrayHasKey($titleField, $fieldsByEntity[$entityKey], "form {$formCode} title_field {$titleField}");

            foreach ($this->listOfMaps($form['sections'] ?? null, "form {$formCode} sections") as $sectionIndex => $section) {
                $fields = $this->stringList($section['fields'] ?? [], "form {$formCode} sections[{$sectionIndex}]");
                $this->assertNotEmpty($fields);
                foreach ($fields as $field) {
                    $this->assertArrayHasKey($field, $fieldsByEntity[$entityKey], "form {$formCode} field {$entityKey}.{$field}");
                }
            }

            $actions = $this->listOfMaps($form['actions'] ?? null, "form {$formCode} actions");
            $this->assertNotEmpty($actions);
            foreach ($actions as $actionIndex => $action) {
                $actionCode = $action['code'] ?? null;
                $this->assertIsString($actionCode, "form {$formCode} actions[{$actionIndex}].code");
                if (isset($action['permission'])) {
                    $permission = $action['permission'];
                    $this->assertIsString($permission);
                    $this->assertArrayHasKey($permission, $grantedActions, "form {$formCode}.{$actionCode} permission {$permission}");
                }
                if (isset($action['on_success'])) {
                    $target = $action['on_success'];
                    $this->assertIsString($target);
                    $this->assertStringStartsWith('automation:', $target);
                    $this->assertArrayHasKey(substr($target, strlen('automation:')), $automations, "form {$formCode}.{$actionCode} on_success {$target}");
                }
            }

            $api = $form['submit_api'] ?? null;
            $this->assertIsString($api);
            $this->assertMatchesRegularExpression('~^(GET|POST|PUT|PATCH|DELETE) /api/v1/[A-Za-z0-9_/{}-]+$~', $api);
            $this->assertStringContainsString('/forms/'.$formCode, $api);
        }

        $queryKeys = ['entity', 'group_by', 'aggregates', 'filters', 'time_field', 'date_from', 'date_to', 'order_by', 'limit'];
        foreach ($dashboards as $dashboardCode => $dashboard) {
            $dashboardRoles = $this->stringList($dashboard['roles'] ?? [], "dashboard {$dashboardCode} roles");
            $this->assertNotEmpty($dashboardRoles, "dashboard {$dashboardCode} roles");
            $granted = $roleDashboards[$dashboardCode] ?? [];
            sort($dashboardRoles);
            sort($granted);
            $this->assertSame($granted, $dashboardRoles, "dashboard {$dashboardCode} roles must mirror role permissions");

            $widgets = $this->listOfMaps($dashboard['widgets'] ?? null, "dashboard {$dashboardCode} widgets");
            $this->assertNotEmpty($widgets);
            $keys = [];
            foreach ($widgets as $widgetIndex => $widget) {
                $key = $widget['key'] ?? null;
                $this->assertIsString($key, "dashboard {$dashboardCode} widgets[{$widgetIndex}].key");
                $this->assertNotContains($key, $keys, "dashboard {$dashboardCode} duplicate widget {$key}");
                $keys[] = $key;
                $type = $widget['type'] ?? null;
                $this->assertIsString($type);
                $this->assertNotSame('', trim($type));
                $query = $this->map($widget['query'] ?? null, "dashboard {$dashboardCode}.{$key} query");
                $this->assertArrayNotHasKey('sql', $query, "dashboard {$dashboardCode}.{$key} query");
                foreach (array_keys($query) as $queryKey) {
                    $this->assertContains($queryKey, $queryKeys, "dashboard {$dashboardCode}.{$key} query key {$queryKey}");
                }
                $entityKey = $query['entity'] ?? null;
                $this->assertIsString($entityKey);
                $this->assertArrayHasKey($entityKey, $entities, "dashboard {$dashboardCode}.{$key} entity {$entityKey}");
            }
        }
    }

    public function test_automations_states_and_forms_reference_existing_definitions(): void
    {
        $manifest = $this->manifest();
        $entities = $this->entitiesByKey();
        $fieldsByEntity = $this->fieldsByEntity($entities);
        $roles = $this->byCode($manifest->roles(), 'role');
        $forms = $this->byCode($manifest->forms(), 'form');
        $agents = $this->byCode($manifest->agents(), 'agent');
        $automations = $this->byCode($manifest->automations(), 'automation');

        $statesDoc = $manifest->states();
        $stateList = $this->listOfMaps($statesDoc['states'] ?? null, 'states');
        $states = [];
        foreach ($stateList as $state) {
            $code = $state['code'] ?? null;
            $this->assertIsString($code);
            $states[$code] = true;
        }
        $initial = $statesDoc['initial'] ?? null;
        $this->assertIsString($initial);
        $this->assertArrayHasKey($initial, $states);
        $mainEntity = $statesDoc['main_entity'] ?? null;
        $this->assertIsString($mainEntity);
        $this->assertArrayHasKey($mainEntity, $entities);
        $statusField = $statesDoc['status_field'] ?? null;
        $this->assertIsString($statusField);
        $this->assertArrayHasKey($statusField, $fieldsByEntity[$mainEntity]);

        $transitions = $this->byCode($this->listOfMaps($statesDoc['transitions'] ?? null, 'transitions'), 'transition');
        foreach ($transitions as $transitionCode => $transition) {
            foreach ($this->stringList($transition['from'] ?? null, "transition {$transitionCode} from") as $from) {
                $this->assertArrayHasKey($from, $states, "transition {$transitionCode} from {$from}");
            }
            $to = $transition['to'] ?? null;
            $this->assertIsString($to);
            $this->assertArrayHasKey($to, $states, "transition {$transitionCode} to {$to}");

            $trigger = $transition['trigger'] ?? null;
            $this->assertIsString($trigger, "transition {$transitionCode} trigger");
            if (str_starts_with($trigger, 'automation:')) {
                $this->assertArrayHasKey(substr($trigger, strlen('automation:')), $automations, "transition {$transitionCode} trigger {$trigger}");
            } elseif (str_starts_with($trigger, 'form:')) {
                $this->assertArrayHasKey(substr($trigger, strlen('form:')), $forms, "transition {$transitionCode} trigger {$trigger}");
            } else {
                $this->fail("transition {$transitionCode} has invalid trigger [{$trigger}].");
            }
        }

        $allowedActionTypes = [
            'create_record', 'update_record', 'transition', 'notify', 'create_approval',
            'create_task', 'invoke_agent', 'update_ai_field', 'call_webhook',
        ];
        foreach ($automations as $automationCode => $automation) {
            $trigger = $this->map($automation['trigger'] ?? null, "automation {$automationCode} trigger");
            $triggerType = $trigger['type'] ?? null;
            $this->assertIsString($triggerType);
            $this->assertContains($triggerType, ['event', 'schedule', 'manual']);
            if ($triggerType === 'event') {
                $event = $trigger['event'] ?? null;
                $this->assertIsString($event);
                $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $event);
                $this->assertArrayHasKey(explode('.', $event, 2)[0], $entities, "automation {$automationCode} event {$event}");
            } elseif ($triggerType === 'schedule') {
                $cron = $trigger['cron'] ?? null;
                $this->assertIsString($cron);
                $this->assertNotSame('', trim($cron));
                $scan = $trigger['scan'] ?? null;
                if (is_array($scan)) {
                    $scanEntity = $scan['entity'] ?? null;
                    $this->assertIsString($scanEntity);
                    $this->assertArrayHasKey($scanEntity, $entities, "automation {$automationCode} scan entity");
                    $timeField = $scan['time_field'] ?? null;
                    $this->assertIsString($timeField);
                    $this->assertArrayHasKey($timeField, $fieldsByEntity[$scanEntity], "automation {$automationCode} scan time_field");
                    foreach (array_keys($this->map($scan['filters'] ?? [], "automation {$automationCode} scan filters")) as $field) {
                        $this->assertArrayHasKey($field, $fieldsByEntity[$scanEntity], "automation {$automationCode} scan filter {$field}");
                    }
                } elseif ($scan !== null) {
                    $this->assertIsString($scan, "automation {$automationCode} schedule scan");
                }
            }
            $actions = $this->listOfMaps($automation['actions'] ?? null, "automation {$automationCode} actions");
            $this->assertNotEmpty($actions);
            foreach ($actions as $actionIndex => $action) {
                $actionType = $action['type'] ?? null;
                $this->assertIsString($actionType, "automation {$automationCode} actions[{$actionIndex}].type");
                $this->assertContains($actionType, $allowedActionTypes, "automation {$automationCode} action {$actionType}");
                if ($actionType === 'notify') {
                    $ruleNode = $action['rule_node'] ?? null;
                    $this->assertIsString($ruleNode);
                    $this->assertMatchesRegularExpression('/^[A-Za-z][A-Za-z0-9_.:-]{0,99}$/', $ruleNode);
                    $recipients = $this->stringList($action['recipients'] ?? null, "automation {$automationCode} recipients");
                    $this->assertNotEmpty($recipients);
                    foreach ($recipients as $recipient) {
                        $this->assertArrayHasKey($recipient, $roles, "automation {$automationCode} recipient {$recipient}");
                    }
                } elseif ($actionType === 'create_record' || $actionType === 'create_task' || $actionType === 'update_record') {
                    $entityKey = $action['entity'] ?? null;
                    $this->assertIsString($entityKey);
                    $this->assertArrayHasKey($entityKey, $entities, "automation {$automationCode} entity {$entityKey}");
                    $data = $this->map($action['data'] ?? null, "automation {$automationCode} data");
                    $this->assertNotEmpty($data);
                    foreach (array_keys($data) as $fieldKey) {
                        $this->assertArrayHasKey($fieldKey, $fieldsByEntity[$entityKey], "automation {$automationCode} {$entityKey}.{$fieldKey}");
                    }
                    if ($actionType === 'update_record') {
                        $targetId = $action['id'] ?? null;
                        $this->assertIsString($targetId);
                        $this->assertNotSame('', trim($targetId));
                    }
                } elseif ($actionType === 'transition') {
                    $entityKey = $action['entity'] ?? null;
                    $this->assertIsString($entityKey);
                    $this->assertSame($mainEntity, $entityKey, "automation {$automationCode} transition entity");
                    $transitionCode = $action['action'] ?? null;
                    $this->assertIsString($transitionCode);
                    $this->assertArrayHasKey($transitionCode, $transitions, "automation {$automationCode} transition {$transitionCode}");
                } elseif ($actionType === 'invoke_agent') {
                    $agentCode = $action['agent'] ?? null;
                    $this->assertIsString($agentCode);
                    $this->assertArrayHasKey($agentCode, $agents, "automation {$automationCode} agent {$agentCode}");
                }
            }
        }
    }

    public function test_agents_prompts_and_schemas_are_consistent(): void
    {
        $manifest = $this->manifest();
        $agents = $this->byCode($manifest->agents(), 'agent');
        $entities = $this->entitiesByKey();
        $roles = $this->byCode($manifest->roles(), 'role');

        /** @var array<string, array<string, true>> $aiFields */
        $aiFields = [];
        foreach ($entities as $entityKey => $entity) {
            $fields = $entity['fields'] ?? null;
            $this->assertIsArray($fields, "entity {$entityKey} fields");
            foreach ($fields as $fieldRaw) {
                $field = $this->map($fieldRaw, "entity {$entityKey} field");
                $fieldKey = $field['key'] ?? null;
                $this->assertIsString($fieldKey);
                if (($field['ai'] ?? false) === true) {
                    $aiFields[$entityKey][$fieldKey] = true;
                }
            }
        }

        $runtimeWriteTools = ['update_ai_summary', 'update_ai_impact_summary', 'create_outbox_notification'];

        foreach ($agents as $agentCode => $agent) {
            $this->assertSame(true, $agent['enabled'] ?? null, "agent {$agentCode} enabled");
            $name = $agent['name'] ?? null;
            $this->assertIsString($name);
            $this->assertNotSame('', trim($name));

            $triggers = $this->listOfMaps($agent['triggers'] ?? null, "agent {$agentCode} triggers");
            $this->assertNotEmpty($triggers);
            foreach ($triggers as $index => $trigger) {
                $type = $trigger['type'] ?? null;
                $this->assertIsString($type);
                $this->assertContains($type, ['schedule', 'qa', 'event', 'manual'], "agent {$agentCode} triggers[{$index}]");
                if ($type === 'schedule') {
                    $cron = $trigger['cron'] ?? null;
                    $this->assertIsString($cron);
                    $this->assertNotSame('', trim($cron));
                }
                if ($type === 'event') {
                    $event = $trigger['event'] ?? null;
                    $this->assertIsString($event);
                    $this->assertNotSame('', trim($event));
                }
            }

            $read = $this->stringList($agent['read'] ?? null, "agent {$agentCode} read");
            $this->assertNotEmpty($read);
            foreach ($read as $entityKey) {
                $this->assertArrayHasKey($entityKey, $entities, "agent {$agentCode} read entity {$entityKey}");
            }

            foreach ($this->stringList($agent['qa_roles'] ?? [], "agent {$agentCode} qa_roles") as $roleCode) {
                $this->assertArrayHasKey($roleCode, $roles, "agent {$agentCode} qa_role {$roleCode}");
            }

            $writeTools = $this->stringList($agent['write_tools'] ?? null, "agent {$agentCode} write_tools");
            $writeFields = $this->stringList($agent['write_fields'] ?? null, "agent {$agentCode} write_fields");
            foreach ($writeTools as $tool) {
                $this->assertContains($tool, $runtimeWriteTools, "agent {$agentCode} write tool {$tool}");
            }
            foreach ($writeFields as $path) {
                $parts = explode('.', $path, 2);
                $this->assertCount(2, $parts, "agent {$agentCode} write_field {$path}");
                [$entityKey, $fieldKey] = $parts;
                $this->assertArrayHasKey($fieldKey, $aiFields[$entityKey] ?? [], "agent {$agentCode} write_field {$path}");
                $this->assertContains($entityKey, $read, "agent {$agentCode} write_field entity {$entityKey} must be readable");
            }
            $hasSummaryTool = in_array('update_ai_summary', $writeTools, true)
                || in_array('update_ai_impact_summary', $writeTools, true);
            if ($hasSummaryTool) {
                $this->assertNotEmpty($writeFields, "agent {$agentCode} must declare write_fields for summary tool");
            }

            $humanGates = $this->stringList($agent['human_gate'] ?? null, "agent {$agentCode} human_gate");
            $this->assertNotEmpty($humanGates);
            foreach ($humanGates as $gate) {
                $this->assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/', $gate, "agent {$agentCode} human_gate {$gate}");
            }

            $schemaPath = $agent['output_schema'] ?? null;
            $promptPath = $agent['prompt'] ?? null;
            $this->assertIsString($schemaPath);
            $this->assertIsString($promptPath);
            $this->assertSame("schemas/{$agentCode}.json", $schemaPath);
            $this->assertSame("prompts/{$agentCode}.md", $promptPath);

            $schemaFile = $manifest->directory.'/'.$schemaPath;
            $promptFile = $manifest->directory.'/'.$promptPath;
            $resolvedSchema = realpath($schemaFile);
            $resolvedPrompt = realpath($promptFile);
            $this->assertIsString($resolvedSchema, "schema {$schemaPath} exists");
            $this->assertIsString($resolvedPrompt, "prompt {$promptPath} exists");
            $this->assertStringStartsWith($manifest->directory.DIRECTORY_SEPARATOR, $resolvedSchema);
            $this->assertStringStartsWith($manifest->directory.DIRECTORY_SEPARATOR, $resolvedPrompt);

            $prompt = file_get_contents($promptFile);
            $this->assertIsString($prompt);
            $this->assertGreaterThan(200, strlen($prompt));
            $promptVersion = $agent['prompt_version'] ?? null;
            $this->assertIsString($promptVersion);
            $this->assertStringContainsString("# {$agentCode} ", $prompt);
            $this->assertStringContainsString('v'.$promptVersion, $prompt);
            $this->assertStringContainsString($schemaPath, $prompt);
            $this->assertStringContainsString('agent_code="'.$agentCode.'"', $prompt);
            $this->assertMatchesRegularExpression('/禁止.*SQL/u', $prompt);
            $this->assertStringContainsString('citations', $prompt);
            $this->assertStringContainsString('notifications', $prompt);
            foreach ([...$writeTools, ...$writeFields, ...$humanGates] as $expectedToken) {
                $this->assertStringContainsString($expectedToken, $prompt, "agent {$agentCode} prompt mentions {$expectedToken}");
            }

            $rawSchema = file_get_contents($schemaFile);
            $this->assertIsString($rawSchema);
            $schema = json_decode($rawSchema, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($schema);

            $this->assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema'] ?? null);
            $this->assertSame("cons/{$agentCode}.schema.json", $schema['$id'] ?? null);
            $this->assertSame('object', $schema['type'] ?? null);
            $this->assertSame(false, $schema['additionalProperties'] ?? null);

            $properties = $schema['properties'] ?? null;
            $this->assertIsArray($properties);
            $required = $this->stringList($schema['required'] ?? null, "schema {$agentCode} required");
            $propertyKeys = [];
            foreach (array_keys($properties) as $propertyKey) {
                $this->assertIsString($propertyKey);
                $propertyKeys[] = $propertyKey;
            }
            sort($propertyKeys);
            $requiredSorted = $required;
            sort($requiredSorted);
            $this->assertSame($propertyKeys, $requiredSorted, "schema {$agentCode} required must equal properties");

            $agentCodeProperty = $this->map($properties['agent_code'] ?? null, "schema {$agentCode} agent_code");
            $this->assertSame($agentCode, $agentCodeProperty['const'] ?? null);
            $schemaVersionProperty = $this->map($properties['schema_version'] ?? null, "schema {$agentCode} schema_version");
            $this->assertSame('1.0', $schemaVersionProperty['const'] ?? null);
            $generatedAtProperty = $this->map($properties['generated_at'] ?? null, "schema {$agentCode} generated_at");
            $this->assertSame('date-time', $generatedAtProperty['format'] ?? null);
            $reportTypeProperty = $this->map($properties['report_type'] ?? null, "schema {$agentCode} report_type");
            $this->assertNotEmpty($this->stringList($reportTypeProperty['enum'] ?? null, "schema {$agentCode} report_type enum"));
            $this->assertArrayHasKey('citations', $properties);
            $this->assertArrayHasKey('notifications', $properties);
            $this->assertArrayNotHasKey('sql', $properties);

            $defs = $this->map($schema['$defs'] ?? null, "schema {$agentCode} defs");
            $this->assertNotEmpty($defs);
            $refs = [];
            $this->collectRefs([$schema], $refs);
            $this->assertNotEmpty($refs);
            foreach ($refs as $ref) {
                $this->assertStringStartsWith('#/$defs/', $ref, "schema {$agentCode} must use local refs only");
                $this->assertArrayHasKey(substr($ref, strlen('#/$defs/')), $defs, "schema {$agentCode} ref {$ref}");
            }
        }
    }
}
