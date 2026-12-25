<?php

namespace App\Domain\Form;

use App\Models\SysUser;

/**
 * Injection point for P2-BE-13 RecordService: executes an authorized, validated
 * form action. FormService never writes business tables itself.
 */
interface ActionHandler
{
    /**
     * @param  array<string, mixed>  $action  resolved action descriptor
     * @param  array<string, mixed>  $data  validated visible input
     * @return array<string, mixed>
     */
    public function handle(SysUser $user, string $formCode, array $action, array $data, ?string $idempotencyKey): array;
}
