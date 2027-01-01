<?php

namespace App\Http\Controllers\Api\V1\Attachment;

use App\Domain\Attachment\AttachmentException;
use App\Domain\Attachment\AttachmentPolicy;
use App\Domain\Attachment\AttachmentService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Attachment;
use App\Models\SysUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttachmentController extends Controller
{
    use ResolvesApiActor;

    public function __construct(private readonly AttachmentService $service) {}

    public function presign(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);

        $validated = $request->validate([
            'filename' => ['required', 'string', 'max:255'],
            'mime' => ['required', 'string', 'max:127'],
            'size' => ['required', 'integer', 'min:1'],
            'business_type' => ['required', 'string', 'max:64'],
            'business_id' => ['nullable', 'integer', 'min:0'],
            'field_code' => ['nullable', 'string', 'max:64'],
            'sensitivity_level' => ['nullable', 'string', Rule::in(AttachmentPolicy::SENSITIVITY_LEVELS)],
        ]);

        $businessType = (string) $validated['business_type'];
        $fieldCode = isset($validated['field_code']) ? (string) $validated['field_code'] : null;
        $sensitivity = isset($validated['sensitivity_level']) ? (string) $validated['sensitivity_level'] : 'internal';

        try {
            $result = $this->service->presign(
                $user,
                (string) $validated['filename'],
                (string) $validated['mime'],
                (int) $validated['size'],
                $businessType,
                $fieldCode,
                $sensitivity,
                isset($validated['business_id']) ? (int) $validated['business_id'] : 0,
            );
        } catch (AttachmentException $exception) {
            if ($exception->errorCode === 'PRESIGN_UNSUPPORTED') {
                return ApiResponse::success($request, [
                    'upload_url' => url('/api/v1/attachments'),
                    'attachment_token' => null,
                    'expires_at' => null,
                    'direct_upload' => true,
                    'method' => 'POST',
                    'field' => 'file',
                    'message' => 'Local storage does not support presigned uploads; POST multipart/form-data to /api/v1/attachments.',
                ]);
            }

            throw $exception;
        }

        return ApiResponse::success($request, [
            ...$result,
            'direct_upload' => false,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:102400'],
            'business_type' => ['required', 'string', 'max:64'],
            'business_id' => ['required', 'integer', 'min:0'],
            'field_code' => ['nullable', 'string', 'max:64'],
            'sensitivity_level' => ['nullable', 'string', Rule::in(AttachmentPolicy::SENSITIVITY_LEVELS)],
            'watermark_flag' => ['nullable', 'boolean'],
        ]);

        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => ['A file is required.']]);
        }

        $attachment = $this->service->store(
            $user,
            (string) $validated['business_type'],
            (int) $validated['business_id'],
            isset($validated['field_code']) ? (string) $validated['field_code'] : null,
            $file,
            isset($validated['sensitivity_level']) ? (string) $validated['sensitivity_level'] : 'internal',
            $request->boolean('watermark_flag'),
        );

        return ApiResponse::success($request, $this->attachmentPayload($attachment), 201);
    }

    public function complete(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);

        $validated = $request->validate([
            'token' => ['required', 'string'],
            'sha256' => ['required', 'string', 'max:128'],
            'size_bytes' => ['nullable', 'integer', 'min:0'],
            'size' => ['nullable', 'integer', 'min:0'],
        ]);

        $sizeBytes = $validated['size_bytes'] ?? $validated['size'] ?? null;
        $attachment = $this->service->complete(
            $user,
            (string) $validated['token'],
            (string) $validated['sha256'],
            $sizeBytes === null ? null : (int) $sizeBytes,
        );

        return ApiResponse::success($request, $this->attachmentPayload($attachment));
    }

    public function download(Request $request, int $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $result = $this->service->downloadUrl($user, $id);
        $attachment = Attachment::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        return ApiResponse::success($request, [
            'attachment_id' => $id,
            'filename' => $attachment instanceof Attachment ? $attachment->filename : null,
            'mime' => $attachment instanceof Attachment ? $attachment->mime : null,
            'size_bytes' => $attachment instanceof Attachment ? (int) $attachment->size_bytes : null,
            'url' => $result['url'],
            'expires_at' => $result['expires_at'],
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->requireTenant($request, $user);

        if (filter_var($request->input('confirm'), FILTER_VALIDATE_BOOLEAN) !== true) {
            throw ValidationException::withMessages(['confirm' => [__('Secondary confirmation is required (confirm=true).')]]);
        }

        $this->service->delete($user, $id);

        return ApiResponse::success($request, [
            'deleted' => true,
            'attachment_id' => $id,
        ]);
    }

    public function previewUrl(Request $request, int $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $tenantId = $this->requireTenant($request, $user);

        $result = $this->service->previewUrl($user, $id);
        $attachment = Attachment::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        return ApiResponse::success($request, [
            'attachment_id' => $id,
            'filename' => $attachment instanceof Attachment ? $attachment->filename : null,
            'mime' => $attachment instanceof Attachment ? $attachment->mime : null,
            'url' => $result['url'],
            'expires_at' => $result['expires_at'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function attachmentPayload(Attachment $attachment): array
    {
        $id = (int) $attachment->id;

        return [
            'attachment_id' => $id,
            'id' => $id,
            'business_type' => $attachment->business_type,
            'business_id' => (int) $attachment->business_id,
            'field_code' => $attachment->field_code,
            'filename' => $attachment->filename,
            'mime' => $attachment->mime,
            'size_bytes' => (int) $attachment->size_bytes,
            'sha256' => $attachment->sha256,
            'sensitivity_level' => $attachment->sensitivity_level,
            'watermark_flag' => (bool) $attachment->watermark_flag,
            'version' => (int) $attachment->version,
            'status' => $attachment->status,
            'created_at' => $attachment->created_at->toIso8601String(),
            'url' => '/api/v1/attachments/'.$id.'/download',
        ];
    }

    private function requireTenant(Request $request, SysUser $user): int
    {
        $tenantId = $this->tenantId($request, $user);
        if ($tenantId <= 0 || $tenantId !== (int) $user->tenant_id) {
            throw new RbacAccessDeniedException('tenant_mismatch');
        }

        return $tenantId;
    }
}
