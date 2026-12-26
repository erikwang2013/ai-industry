<?php

namespace App\Domain\Notification;

use App\Domain\Config\ConfigService;
use App\Models\TenantPackBinding;

/**
 * Read-only view of tenant notification rule metadata stored in B14
 * (`notification.rules`, `notification.mandatory_nodes`, `notification.settings`)
 * and the active pack binding. Rules are supplied by automation/pack authors;
 * this engine never writes these keys.
 */
class NotificationRuleCatalog
{
    public function __construct(
        private readonly ConfigService $config,
    ) {}

    /**
     * @return array{
     *     pack_id: string|null,
     *     rules: array<string, array<string, mixed>>,
     *     mandatory_nodes: array<string, string|null>,
     *     settings: array<string, mixed>
     * }
     */
    public function load(int $tenantId): array
    {
        $packId = $this->activePackId($tenantId);

        $rulesRaw = $this->config->get($tenantId, 'notification.rules', $packId, []);
        $mandatoryRaw = $this->config->get($tenantId, 'notification.mandatory_nodes', $packId, []);
        $settingsRaw = $this->config->get($tenantId, 'notification.settings', $packId, []);

        $rules = [];

        if (is_array($rulesRaw)) {
            if (array_is_list($rulesRaw)) {
                foreach ($rulesRaw as $item) {
                    if (is_array($item) && is_string($item['rule_node'] ?? null) && trim($item['rule_node']) !== '') {
                        $node = trim($item['rule_node']);
                        /** @var array<string, mixed> $item */
                        $rules[$node] = $item;
                    }
                }
            } else {
                foreach ($rulesRaw as $node => $config) {
                    if (is_string($node) && $node !== '' && is_array($config) && ! array_is_list($config)) {
                        /** @var array<string, mixed> $config */
                        $config['rule_node'] = $node;
                        $rules[$node] = $config;
                    }
                }
            }
        }

        $mandatory = [];

        if (is_array($mandatoryRaw)) {
            if (array_is_list($mandatoryRaw)) {
                foreach ($mandatoryRaw as $node) {
                    if (is_string($node) && trim($node) !== '') {
                        $mandatory[trim($node)] = null;
                    }
                }
            } else {
                foreach ($mandatoryRaw as $node => $note) {
                    if (is_string($node) && trim($node) !== '') {
                        $mandatory[trim($node)] = is_string($note) && trim($note) !== '' ? trim($note) : null;
                    }
                }
            }
        }

        foreach ($rules as $node => $rule) {
            if (($rule['mandatory'] ?? false) === true) {
                $note = is_string($rule['mandatory_note'] ?? null) && trim($rule['mandatory_note']) !== ''
                    ? trim($rule['mandatory_note'])
                    : ($mandatory[$node] ?? null);
                $mandatory[$node] = $note;
            }
        }

        $settings = is_array($settingsRaw) && ! array_is_list($settingsRaw) ? $settingsRaw : [];

        return [
            'pack_id' => $packId,
            'rules' => $rules,
            'mandatory_nodes' => $mandatory,
            'settings' => $settings,
        ];
    }

    public function activePackId(int $tenantId): ?string
    {
        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'active')
            ->orderByDesc('id')
            ->first();

        return $binding instanceof TenantPackBinding ? $binding->pack_id : null;
    }
}
