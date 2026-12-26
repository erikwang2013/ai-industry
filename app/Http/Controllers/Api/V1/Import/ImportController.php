<?php

namespace App\Http\Controllers\Api\V1\Import;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Import\ImportService;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class ImportController extends Controller
{
    public function __construct(
        private readonly ImportService $imports,
        private readonly PermissionService $permissions,
    ) {}

    public function template(Request $request): Response
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:import:read', 'import');
        $validated = $request->validate(['entity' => ['required', 'string', 'max:64']]);
        $result = $this->imports->template($this->tenantId($request, $user), (string) $validated['entity']);

        return new Response($result['content'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:import:preview', 'import');
        $validated = $request->validate([
            'entity' => ['required', 'string', 'max:64'],
            'filename' => ['nullable', 'string', 'max:255'],
        ]);
        $upload = $this->uploadedContent($request);

        if ($upload['content'] === null) {
            throw ValidationException::withMessages(['csv' => ['A CSV file upload (file) or csv string is required.']]);
        }

        return ApiResponse::success($request, $this->imports->preview(
            $user,
            (string) $validated['entity'],
            $upload['content'],
            $upload['filename'],
        ));
    }

    public function commit(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:import:commit', 'import');
        $validated = $request->validate([
            'entity' => ['nullable', 'string', 'max:64'],
            'batch_token' => ['nullable', 'string'],
            'csv' => ['nullable', 'string'],
            'filename' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);
        $upload = $this->uploadedContent($request);
        $headerKey = $request->header('Idempotency-Key');
        $idempotencyKey = is_string($headerKey) && trim($headerKey) !== ''
            ? trim($headerKey)
            : (isset($validated['idempotency_key']) && is_string($validated['idempotency_key']) ? $validated['idempotency_key'] : null);

        return ApiResponse::success($request, $this->imports->commit(
            $user,
            isset($validated['entity']) && is_string($validated['entity']) ? $validated['entity'] : null,
            isset($validated['batch_token']) && is_string($validated['batch_token']) ? $validated['batch_token'] : null,
            $upload['content'],
            $idempotencyKey,
            $upload['filename'],
        ));
    }

    /**
     * @return array{content: string|null, filename: string|null}
     */
    private function uploadedContent(Request $request): array
    {
        $file = $request->file('file');

        if ($file instanceof UploadedFile) {
            if (! $file->isValid()) {
                throw ValidationException::withMessages(['file' => ['Uploaded file is invalid.']]);
            }

            $source = $file->getRealPath();
            $content = $source !== false && is_file($source) && is_readable($source) ? file_get_contents($source) : false;

            if (! is_string($content)) {
                throw ValidationException::withMessages(['file' => ['Unable to read uploaded file.']]);
            }

            return ['content' => $content, 'filename' => $file->getClientOriginalName()];
        }

        $csv = $request->input('csv');
        $filename = $request->input('filename');

        return [
            'content' => is_string($csv) ? $csv : null,
            'filename' => is_string($filename) && trim($filename) !== '' ? trim($filename) : null,
        ];
    }

    private function authenticatedUser(): SysUser
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        return $user;
    }

    private function tenantId(Request $request, SysUser $user): int
    {
        $attribute = $request->attributes->get('tenant_id');

        if (is_int($attribute) && $attribute > 0) {
            return $attribute;
        }

        if (is_string($attribute) && ctype_digit($attribute) && (int) $attribute > 0) {
            return (int) $attribute;
        }

        return (int) $user->tenant_id;
    }
}
