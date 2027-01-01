<?php

namespace Tests\Feature;

use App\Domain\Attachment\AttachmentReferenceChecker;
use App\Domain\Attachment\AttachmentToken;
use App\Models\Attachment;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RecordTestKit;
use Tests\TestCase;

require_once __DIR__.'/../Support/RecordTestKit.php';

class AttachmentApiTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private SysTenant $tenant;

    private SysUser $uploader;

    private SysUser $viewer;

    private SysUser $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
        config(['filesystems.default' => 'local', 'filesystems.object_storage_disk' => 'oss']);
        Storage::fake('local');
        Storage::fake('oss');
        Storage::fake('minio');
        $this->tenant = RecordTestKit::createTenant();
        $this->uploader = RecordTestKit::createUser($this->tenant);
        $this->viewer = RecordTestKit::createUser($this->tenant);
        $this->outsider = RecordTestKit::createUser(RecordTestKit::createTenant());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_attachment_routes_require_authentication(): void
    {
        $this->postJson('/api/v1/attachments/presign', [])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/attachments', [])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/attachments/complete', [])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/attachments/1/download')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/attachments/1/preview-url')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->deleteJson('/api/v1/attachments/1')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_presign_and_complete_flow_is_idempotent_and_versioned(): void
    {
        $response = $this->asUser($this->uploader)->postJson('/api/v1/attachments/presign', [
            'filename' => 'big.pdf', 'mime' => 'application/pdf', 'size' => strlen(self::PDF),
            'business_type' => 'invoice', 'business_id' => 10, 'sensitivity_level' => 'internal',
        ]);
        $response->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.direct_upload', false)
            ->assertJsonPath('data.expires_at', '2026-12-26T10:15:00+00:00');
        $presigned = $this->data($response);
        $this->assertStringContainsString('expiration=', (string) $presigned['upload_url']);

        $claims = $this->app->make(AttachmentToken::class)->parse((string) $presigned['attachment_token']);
        $this->assertSame([$this->tenant->id, 10, (int) $this->uploader->id, 'invoice', 'local', 'internal'], [
            $claims['tid'], $claims['bid'], $claims['uid'], $claims['biz'], $claims['drv'], $claims['sens'],
        ]);
        $this->assertMatchesRegularExpression('#^attachments/'.$this->tenant->id.'/invoice/2026/12/[0-9a-f-]{36}\.pdf$#', $claims['path']);
        $this->assertSame(0, Attachment::query()->count());

        Storage::disk('local')->put($claims['path'], self::PDF);
        $hash = hash('sha256', self::PDF);
        $complete = $this->asUser($this->uploader)->postJson('/api/v1/attachments/complete', [
            'token' => $presigned['attachment_token'], 'sha256' => $hash, 'size_bytes' => strlen(self::PDF),
        ]);
        $complete->assertOk()->assertJsonPath('code', 0);
        $payload = $this->data($complete);
        $id = $payload['attachment_id'];
        $this->assertSame($id, $payload['id']);
        $this->assertSame([$id, 'invoice', 10, null, 'big.pdf', 'application/pdf', strlen(self::PDF), $hash, 1, 'active', 'internal', false, '/api/v1/attachments/'.$id.'/download'], [
            $payload['id'], $payload['business_type'], $payload['business_id'], $payload['field_code'], $payload['filename'],
            $payload['mime'], $payload['size_bytes'], $payload['sha256'], $payload['version'], $payload['status'],
            $payload['sensitivity_level'], $payload['watermark_flag'], $payload['url'],
        ]);
        $this->assertArrayNotHasKey('storage_path', $payload);
        $this->assertSame(1, Attachment::query()->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'attachment.upload')->where('result', 'success')->count());

        $again = $this->asUser($this->uploader)->postJson('/api/v1/attachments/complete', [
            'token' => $presigned['attachment_token'], 'sha256' => $hash, 'size_bytes' => strlen(self::PDF),
        ]);
        $again->assertOk()->assertJsonPath('data.attachment_id', $id);
        $this->assertSame(1, Attachment::query()->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'attachment.upload')->count());

        $second = $this->presign($this->uploader, 'next.pdf');
        $claims2 = $this->app->make(AttachmentToken::class)->parse((string) $second['attachment_token']);
        Storage::disk('local')->put($claims2['path'], self::PDF);
        $row2 = $this->asUser($this->uploader)->postJson('/api/v1/attachments/complete', [
            'token' => $second['attachment_token'], 'sha256' => $hash, 'size_bytes' => strlen(self::PDF),
        ]);
        $row2->assertOk()->assertJsonPath('data.version', 2);
    }

    public function test_complete_rejects_invalid_tokens_owners_and_object_errors(): void
    {
        $presigned = $this->presign($this->uploader, 'big.pdf');
        $token = (string) $presigned['attachment_token'];
        $hash = hash('sha256', self::PDF);
        $tampered = substr($token, 0, -1).($token[strlen($token) - 1] === 'A' ? 'B' : 'A');

        $this->asUser($this->uploader)->postJson('/api/v1/attachments/complete', ['token' => $tampered, 'sha256' => $hash])
            ->assertStatus(422)->assertJsonPath('code', 'ATTACHMENT_TOKEN_INVALID');
        $this->asUser($this->viewer)->postJson('/api/v1/attachments/complete', ['token' => $token, 'sha256' => $hash])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $denied = $this->lastLog('attachment.upload', 'denied');
        $this->assertSame(['attachment', 'token_owner_mismatch', null, (int) $this->viewer->id], [
            $denied->object_type, $denied->reason, $denied->object_id, (int) $denied->actor_id,
        ]);

        $missing = $this->asUser($this->uploader)->postJson('/api/v1/attachments/complete', ['token' => $token, 'sha256' => $hash, 'size_bytes' => strlen(self::PDF)]);
        $missing->assertStatus(422)->assertJsonPath('code', 'ATTACHMENT_OBJECT_MISSING');
        $this->assertArrayHasKey('file', $this->errors($missing));

        $claims = $this->app->make(AttachmentToken::class)->parse($token);
        Storage::disk('local')->put($claims['path'], self::PDF);
        $size = $this->asUser($this->uploader)->postJson('/api/v1/attachments/complete', ['token' => $token, 'sha256' => $hash, 'size_bytes' => strlen(self::PDF) + 1]);
        $size->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('size_bytes', $this->errors($size));
        $badHash = $this->asUser($this->uploader)->postJson('/api/v1/attachments/complete', ['token' => $token, 'sha256' => str_repeat('0', 64), 'size_bytes' => strlen(self::PDF)]);
        $badHash->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('sha256', $this->errors($badHash));

        Carbon::setTestNow('2026-12-26 10:16:00');
        $this->asUser($this->uploader)->postJson('/api/v1/attachments/complete', ['token' => $token, 'sha256' => $hash, 'size_bytes' => strlen(self::PDF)])
            ->assertStatus(422)->assertJsonPath('code', 'ATTACHMENT_TOKEN_EXPIRED');
        $this->assertSame(0, Attachment::withTrashed()->count());
    }

    public function test_presign_falls_back_when_local_disk_cannot_presign(): void
    {
        $disk = app('filesystem')->createLocalDriver([
            'driver' => 'local', 'root' => storage_path('framework/testing/disks/local_unsupported'), 'serve' => false,
        ]);
        Storage::set('local', $disk);

        $response = $this->asUser($this->uploader)->postJson('/api/v1/attachments/presign', [
            'filename' => 'big.pdf', 'mime' => 'application/pdf', 'size' => strlen(self::PDF),
            'business_type' => 'invoice', 'business_id' => 10,
        ]);
        $response->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.direct_upload', true)
            ->assertJsonPath('data.upload_url', url('/api/v1/attachments'))
            ->assertJsonPath('data.attachment_token', null)
            ->assertJsonPath('data.expires_at', null)
            ->assertJsonPath('data.method', 'POST')
            ->assertJsonPath('data.field', 'file');
        $this->assertStringContainsString('/api/v1/attachments', (string) $this->data($response)['message']);
    }

    public function test_store_multipart_and_validation(): void
    {
        $response = $this->asUser($this->uploader)->post('/api/v1/attachments', [
            'file' => UploadedFile::fake()->createWithContent('report.pdf', self::PDF),
            'business_type' => 'invoice', 'business_id' => 10, 'sensitivity_level' => 'internal', 'watermark_flag' => 1,
        ]);
        $response->assertStatus(201)->assertJsonPath('code', 0);
        $payload = $this->data($response);
        $this->assertSame(['report.pdf', 'application/pdf', strlen(self::PDF), 'internal', true, 1, 'active'], [
            $payload['filename'], $payload['mime'], $payload['size_bytes'], $payload['sensitivity_level'],
            $payload['watermark_flag'], $payload['version'], $payload['status'],
        ]);
        $row = Attachment::query()->findOrFail($payload['id']);
        $this->assertTrue(Storage::disk('local')->exists($row->storage_path));
        $log = $this->lastLog('attachment.upload');
        $this->assertSame([(string) $row->id, (int) $this->uploader->id, $row->storage_path], [
            $log->object_id, (int) $log->actor_id, $log->after_json['storage_path'] ?? null,
        ]);

        $noFile = $this->asUser($this->uploader)->post('/api/v1/attachments', ['business_type' => 'invoice', 'business_id' => 10]);
        $noFile->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('file', $this->errors($noFile));

        $badBiz = $this->asUser($this->uploader)->post('/api/v1/attachments', [
            'file' => UploadedFile::fake()->createWithContent('report.pdf', self::PDF),
            'business_type' => 'invoice', 'business_id' => -1,
        ]);
        $badBiz->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('business_id', $this->errors($badBiz));

        $shell = $this->asUser($this->uploader)->post('/api/v1/attachments', [
            'file' => UploadedFile::fake()->createWithContent('shell.php', self::PDF),
            'business_type' => 'invoice', 'business_id' => 10,
        ]);
        $shell->assertStatus(403);

        $double = $this->asUser($this->uploader)->post('/api/v1/attachments', [
            'file' => UploadedFile::fake()->createWithContent('archive.tar.gz', self::PDF),
            'business_type' => 'invoice', 'business_id' => 10,
        ]);
        $double->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('filename', $this->errors($double));

        $this->assertSame(1, Attachment::withTrashed()->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'attachment.upload')->count());
    }

    public function test_download_preview_delete_flow_and_audit(): void
    {
        $upload = $this->uploadViaApi($this->uploader);
        $id = $upload['id'];

        $download = $this->asUser($this->viewer)->getJson('/api/v1/attachments/'.$id.'/download');
        $download->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.expires_at', '2026-12-26T10:05:00+00:00')
            ->assertJsonPath('data.attachment_id', $id)
            ->assertJsonPath('data.filename', 'report.pdf')
            ->assertJsonPath('data.mime', 'application/pdf')
            ->assertJsonPath('data.size_bytes', strlen(self::PDF));
        $data = $this->data($download);
        $row = Attachment::query()->findOrFail($id);
        $this->assertSame(['attachment_id', 'filename', 'mime', 'size_bytes', 'url', 'expires_at'], array_keys($data));
        $this->assertStringContainsString($row->storage_path, (string) $data['url']);

        $audit = $this->lastLog('attachment.download');
        $this->assertSame(['attachment', (string) $id, 'success'], [$audit->object_type, $audit->object_id, $audit->result]);
        $this->assertEquals([
            'attachment_id' => $id, 'tenant_id' => $this->tenant->id, 'downloaded_by' => (int) $this->viewer->id,
            'filename' => 'report.pdf', 'sensitivity_level' => 'internal', 'expires_at' => '2026-12-26T10:05:00+00:00',
        ], $audit->after_json);

        $preview = $this->asUser($this->viewer)->postJson('/api/v1/attachments/'.$id.'/preview-url');
        $preview->assertOk()->assertJsonPath('data.attachment_id', $id)
            ->assertJsonPath('data.expires_at', '2026-12-26T10:05:00+00:00');
        $this->assertSame(['attachment_id', 'filename', 'mime', 'url', 'expires_at'], array_keys($this->data($preview)));
        $this->assertSame(2, OperationLog::query()->where('action', 'attachment.download')->where('result', 'success')->count());

        $delete = $this->asUser($this->uploader)->deleteJson('/api/v1/attachments/'.$id, ['confirm' => true]);
        $delete->assertOk()->assertJsonPath('data', ['deleted' => true, 'attachment_id' => $id]);
        $deleted = Attachment::withTrashed()->findOrFail($id);
        $this->assertSame('deleted', $deleted->status);
        $this->assertNotNull($deleted->deleted_at);
        $this->assertTrue(Storage::disk('local')->exists($row->storage_path));
        $deleteLog = $this->lastLog('attachment.delete');
        $this->assertSame(['active', 'deleted'], [$deleteLog->before_json['status'], $deleteLog->after_json['status']]);

        $this->asUser($this->viewer)->getJson('/api/v1/attachments/'.$id.'/download')
            ->assertStatus(410)->assertJsonPath('code', 'ATTACHMENT_DELETED');
        $this->asUser($this->uploader)->deleteJson('/api/v1/attachments/'.$id, ['confirm' => true])
            ->assertStatus(410)->assertJsonPath('code', 'ATTACHMENT_DELETED');
        $this->asUser($this->viewer)->getJson('/api/v1/attachments/999999/download')
            ->assertStatus(404)->assertJsonPath('code', 'ATTACHMENT_NOT_FOUND');
        $this->asUser($this->uploader)->deleteJson('/api/v1/attachments/999999', ['confirm' => true])
            ->assertStatus(404)->assertJsonPath('code', 'ATTACHMENT_NOT_FOUND');
    }

    public function test_download_and_delete_permissions_and_tenant_isolation(): void
    {
        $upload = $this->uploadViaApi($this->uploader);
        $id = $upload['id'];

        $this->asUser($this->outsider)->getJson('/api/v1/attachments/'.$id.'/download')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $denied = $this->lastLog('attachment.download', 'denied', (int) $this->outsider->tenant_id);
        $this->assertSame(['tenant_mismatch', (string) $id, (int) $this->outsider->id], [
            $denied->reason, $denied->object_id, (int) $denied->actor_id,
        ]);

        $this->asUser($this->outsider)->deleteJson('/api/v1/attachments/'.$id, ['confirm' => true])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $deniedDelete = $this->lastLog('attachment.delete', 'denied', (int) $this->outsider->tenant_id);
        $this->assertSame('tenant_mismatch', $deniedDelete->reason);

        $this->asUser($this->viewer)->deleteJson('/api/v1/attachments/'.$id, ['confirm' => true])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $viewerDenied = $this->lastLog('attachment.delete', 'denied');
        $this->assertSame(['permission_denied', $id], [$viewerDenied->reason, $viewerDenied->after_json['attachment_id'] ?? null]);

        $confidential = $this->uploadViaApi($this->uploader, 'secret.pdf', 'confidential');
        $confidentialId = $confidential['id'];
        $this->asUser($this->viewer)->getJson('/api/v1/attachments/'.$confidentialId.'/download')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $confDenied = $this->lastLog('attachment.download', 'denied');
        $this->assertStringStartsWith('permission_denied:', (string) $confDenied->reason);
        $this->assertSame([
            'attachment_id' => $confidentialId, 'sensitivity_level' => 'confidential', 'required_permission' => 'attachment.download_sensitive',
        ], $confDenied->after_json);

        $sensitive = $this->roleUser('domain_admin', 'R_SENS', ['archetype_defaults' => false, 'actions' => ['attachment.download_sensitive']]);
        $this->asUser($sensitive)->getJson('/api/v1/attachments/'.$confidentialId.'/download')
            ->assertOk()->assertJsonPath('data.attachment_id', $confidentialId);

        $secret = $this->uploadViaApi($this->uploader, 'top.pdf', 'secret');
        $this->asUser($sensitive)->getJson('/api/v1/attachments/'.$secret['id'].'/download')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $secretDenied = $this->lastLog('attachment.download', 'denied');
        $this->assertSame('attachment.download_secret', $secretDenied->after_json['required_permission'] ?? null);
        $secretUser = $this->roleUser('domain_admin', 'R_SECRET', ['archetype_defaults' => false, 'actions' => ['attachment.download_secret']]);
        $this->asUser($secretUser)->getJson('/api/v1/attachments/'.$secret['id'].'/download')
            ->assertOk()->assertJsonPath('data.attachment_id', $secret['id']);

        $deleter = $this->roleUser('domain_admin', 'R_DEL', ['archetype_defaults' => false, 'actions' => ['attachment.delete']]);
        $this->asUser($deleter)->deleteJson('/api/v1/attachments/'.$id, ['confirm' => true])
            ->assertOk()->assertJsonPath('data', ['deleted' => true, 'attachment_id' => $id]);
    }

    public function test_delete_is_blocked_when_attachment_is_referenced(): void
    {
        $upload = $this->uploadViaApi($this->uploader);
        $id = $upload['id'];

        $checker = new class implements AttachmentReferenceChecker
        {
            public bool $referenced = true;

            public function isReferenced(Attachment $attachment): bool
            {
                return $this->referenced;
            }
        };
        $this->app->instance(AttachmentReferenceChecker::class, $checker);
        $this->asUser($this->uploader)->deleteJson('/api/v1/attachments/'.$id, ['confirm' => true])
            ->assertStatus(409)->assertJsonPath('code', 'ATTACHMENT_IN_USE');
        $this->assertSame('active', Attachment::query()->findOrFail($id)->status);

        $checker->referenced = false;
        $this->asUser($this->uploader)->deleteJson('/api/v1/attachments/'.$id, ['confirm' => true])
            ->assertOk()->assertJsonPath('data.deleted', true);
    }

    /**
     * @return array<string, mixed>
     */
    private function presign(SysUser $user, string $filename = 'big.pdf', int $businessId = 10, string $sensitivity = 'internal'): array
    {
        $response = $this->asUser($user)->postJson('/api/v1/attachments/presign', [
            'filename' => $filename, 'mime' => 'application/pdf', 'size' => strlen(self::PDF),
            'business_type' => 'invoice', 'business_id' => $businessId, 'sensitivity_level' => $sensitivity,
        ]);
        $response->assertOk()->assertJsonPath('code', 0);

        return $this->data($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadViaApi(SysUser $user, string $name = 'report.pdf', string $sensitivity = 'internal'): array
    {
        $response = $this->asUser($user)->post('/api/v1/attachments', [
            'file' => UploadedFile::fake()->createWithContent($name, self::PDF),
            'business_type' => 'invoice', 'business_id' => 10, 'sensitivity_level' => $sensitivity,
        ]);
        $response->assertStatus(201)->assertJsonPath('code', 0);

        return $this->data($response);
    }

    /**
     * @param  array<string, mixed>  $permissions
     */
    private function roleUser(string $archetype, string $roleCode, array $permissions): SysUser
    {
        [$user] = RecordTestKit::createUserWithRole($this->tenant, $archetype, [
            'role_code' => $roleCode,
            'permissions' => $permissions,
            'data_scope' => ['type' => 'all'],
        ]);

        return $user;
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('attachment-api-test')->plainTextToken);
    }

    private function lastLog(string $action, string $result = 'success', ?int $tenantId = null): OperationLog
    {
        $log = OperationLog::query()
            ->where('tenant_id', $tenantId ?? $this->tenant->id)
            ->where('action', $action)
            ->where('result', $result)
            ->orderByDesc('id')
            ->first();
        $this->assertInstanceOf(OperationLog::class, $log);

        return $log;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function data(TestResponse $response): array
    {
        $data = $response->json('data');
        $this->assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function errors(TestResponse $response): array
    {
        $errors = $response->json('errors');
        $this->assertIsArray($errors);

        /** @var array<string, mixed> $errors */
        return $errors;
    }
}
