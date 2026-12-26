<?php

namespace App\Domain\Automation;

use Illuminate\Support\Facades\DB;

/**
 * Effective threshold.* map for automation conditions: pack/rule defaults
 * first, then B14 pack scope, then B14 tenant scope (tenant wins). Keys are
 * exposed without the "threshold." prefix so the guard DSL can read
 * threshold.remind_days.
 */
final class AutomationThresholdResolver
{
    /**
     * @param  array<string, mixed>  $ruleThresholds
     * @return array<string, mixed>
     */
    public function resolve(int $tenantId, array $ruleThresholds, ?string $packId): array
    {
        $thresholds = $ruleThresholds;
        $packValues = [];
        $tenantValues = [];
        $query = DB::table('core.sys_config')
            ->where('tenant_id', $tenantId)
            ->where('config_key', 'like', 'threshold.%')
            ->where(function ($inner): void {
                $inner->whereNull('effective_at')->orWhere('effective_at', '<=', now());
            })
            ->where(function ($inner) use ($packId): void {
                $inner->where('scope', 'tenant');

                if ($packId !== null && $packId !== '') {
                    $inner->orWhere(function ($pack) use ($packId): void {
                        $pack->where('scope', 'pack')->where('pack_id', $packId);
                    });
                }
            });

        $rows = $query->get(['config_key', 'value_json', 'scope']);

        foreach ($rows as $row) {
            $key = is_string($row->config_key) ? substr($row->config_key, strlen('threshold.')) : '';

            if ($key === '') {
                continue;
            }

            $raw = $row->value_json;
            $value = is_string($raw) ? json_decode($raw, true) : $raw;

            if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
                continue;
            }

            if ($row->scope === 'tenant') {
                $tenantValues[$key] = $value;
            } else {
                $packValues[$key] = $value;
            }
        }

        return array_merge($thresholds, $packValues, $tenantValues);
    }
}
