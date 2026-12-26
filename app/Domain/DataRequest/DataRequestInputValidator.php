<?php

namespace App\Domain\DataRequest;

use App\Models\SysUser;

/**
 * Validates B16 data request create/process payloads before any DB write.
 */
class DataRequestInputValidator
{
    private const ACTIONS = ['start', 'complete', 'reject'];

    /**
     * @param  array<string, mixed>  $input
     * @return array{request_type: string, subject_ref: string, applicant: string, note: string|null, approver_id: int|null}
     */
    public function validateCreate(int $tenantId, array $input): array
    {
        $errors = [];
        $type = $input['request_type'] ?? null;
        $subjectRef = $input['subject_ref'] ?? null;
        $applicant = $input['applicant'] ?? null;
        $note = $input['note'] ?? null;
        $approverRaw = $input['approver_id'] ?? null;

        if (! is_string($type) || ! in_array($type, DataRequestService::TYPES, true)) {
            $errors['request_type'][] = 'request_type must be one of: '.implode(', ', DataRequestService::TYPES).'.';
        }

        if (! is_string($subjectRef) || trim($subjectRef) === '') {
            $errors['subject_ref'][] = 'subject_ref is required.';
        } elseif (mb_strlen(trim($subjectRef)) > 128) {
            $errors['subject_ref'][] = 'subject_ref must be at most 128 characters.';
        }

        if (! is_string($applicant) || trim($applicant) === '') {
            $errors['applicant'][] = 'applicant is required.';
        } elseif (mb_strlen(trim($applicant)) > 128) {
            $errors['applicant'][] = 'applicant must be at most 128 characters.';
        }

        if ($note !== null && (! is_string($note) || mb_strlen($note) > 1000)) {
            $errors['note'][] = 'note must be a string of at most 1000 characters.';
        }

        $approverId = null;

        if ($approverRaw !== null && $approverRaw !== '') {
            $parsed = is_int($approverRaw)
                ? $approverRaw
                : (is_string($approverRaw) && ctype_digit($approverRaw) ? (int) $approverRaw : 0);

            if ($parsed <= 0) {
                $errors['approver_id'][] = 'approver_id must be a positive integer.';
            } else {
                $approver = SysUser::query()
                    ->where('id', $parsed)
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'active')
                    ->first();

                if (! $approver instanceof SysUser) {
                    $errors['approver_id'][] = 'Approver must be an active user in the same tenant.';
                } else {
                    $approverId = $parsed;
                }
            }
        }

        if ($errors !== []) {
            throw new DataRequestException('VALIDATION_FAILED', 422, 'Validation failed.', $errors);
        }

        if (! is_string($type) || ! is_string($subjectRef) || ! is_string($applicant)) {
            throw new DataRequestException('VALIDATION_FAILED', 422, 'Validation failed.');
        }

        return [
            'request_type' => $type,
            'subject_ref' => trim($subjectRef),
            'applicant' => trim($applicant),
            'note' => is_string($note) ? $note : null,
            'approver_id' => $approverId,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{action: string, note: string|null, result: string|null, deletion_proof_attachment_id: int|null}
     */
    public function validateProcess(array $input): array
    {
        $errors = [];
        $action = $input['action'] ?? null;
        $note = $input['note'] ?? null;
        $result = $input['result'] ?? null;
        $proofRaw = $input['deletion_proof_attachment_id'] ?? null;
        $proofId = null;

        if (! is_string($action) || ! in_array($action, self::ACTIONS, true)) {
            $errors['action'][] = 'action must be one of: '.implode(', ', self::ACTIONS).'.';
        }

        if ($note !== null && (! is_string($note) || mb_strlen($note) > 1000)) {
            $errors['note'][] = 'note must be a string of at most 1000 characters.';
        }

        if ($result !== null && (! is_string($result) || mb_strlen($result) > 4000)) {
            $errors['result'][] = 'result must be a string of at most 4000 characters.';
        }

        if ($proofRaw !== null && $proofRaw !== '') {
            $parsed = is_int($proofRaw)
                ? $proofRaw
                : (is_string($proofRaw) && ctype_digit($proofRaw) ? (int) $proofRaw : 0);

            if ($parsed <= 0) {
                $errors['deletion_proof_attachment_id'][] = 'deletion_proof_attachment_id must be a positive integer.';
            } else {
                $proofId = $parsed;
            }
        }

        if ($errors !== []) {
            throw new DataRequestException('VALIDATION_FAILED', 422, 'Validation failed.', $errors);
        }

        if (! is_string($action)) {
            throw new DataRequestException('VALIDATION_FAILED', 422, 'Validation failed.');
        }

        return [
            'action' => $action,
            'note' => is_string($note) ? $note : null,
            'result' => is_string($result) ? $result : null,
            'deletion_proof_attachment_id' => $proofId,
        ];
    }
}
