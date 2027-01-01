<?php

namespace Tests\Feature;

use App\Domain\Attachment\AttachmentException;
use App\Domain\Attachment\AttachmentReferenceChecker;
use App\Domain\Attachment\AttachmentScanException;
use App\Domain\Attachment\AttachmentScanner;
use App\Domain\Attachment\AttachmentService;
use App\Domain\Attachment\AttachmentStorage;
use App\Domain\Attachment\AttachmentToken;
use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Models\Attachment;
use App\Models\OperationLog;
use App\Models\SysConfig;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/RbacFixtures.php';

class AttachmentServiceTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private SysTenant $tenant;

    private SysUser $uploader;

    private SysUser $viewer;

    private SysUser $outsider;

    private AttachmentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
        config(['filesystems.default' => 'local', 'filesystems.object_storage_disk' => 'oss']);
        Storage::fake('local');
        Storage::fake('oss');
        Storage::fake('minio');
        $this->tenant = $this->makeTenant();
        $this->uploader = $this->makeUser($this->tenant);
        $this->viewer = $this->makeUser($this->tenant);
        $this->outsider = $this->makeUser($this->makeTenant());
        $this->service = $this->app->make(AttachmentService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pdf(string $name = 'report.pdf', string $body = ''): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF.$body);
    }

    private function rawUpload(string $name, string $content): UploadedFile
    {
        $file = UploadedFile::fake()->createWithContent('safe.tmp', $content);
        (new \ReflectionProperty(\Symfony\Component\HttpFoundation\File\UploadedFile::class, 'originalName'))->setValue($file, $name);

        return $file;
    }

    private function reject(callable $action, string $code, int $status = 422): AttachmentException
    {
        try {
            $action();
        } catch (AttachmentException $error) {
            $this->assertSame($code, $error->errorCode);
            $this->assertSame($status, $error->httpStatus);

            return $error;
        }

        $this->fail('Expected AttachmentException '.$code);
    }

    private function upload(?SysUser $user = null, string $name = 'report.pdf', string $sens = 'internal', ?string $field = null, int $bizId = 10): Attachment
    {
        return $this->service->store($user ?? $this->uploader, 'invoice', $bizId, $field, $this->pdf($name), $sens, false);
    }

    public function test_store_success_persists_b7_storage_and_audit(): void
    {
        $attachment = $this->service->store($this->uploader, 'invoice', 10, null, $this->pdf('report.pdf'), 'internal', true);

        $this->assertSame($this->tenant->id, (int) $attachment->tenant_id);
        $this->assertSame(['invoice', 10, null, 'report.pdf', 'application/pdf'], [$attachment->business_type, $attachment->business_id, $attachment->field_code, $attachment->filename, $attachment->mime]);
        $this->assertSame(strlen(self::PDF), $attachment->size_bytes);
        $this->assertSame('local', $attachment->storage_driver);
        $this->assertMatchesRegularExpression('#^attachments/'.$this->tenant->id.'/invoice/2026/12/[0-9a-f-]{36}\.pdf$#', $attachment->storage_path);
        $this->assertSame(hash('sha256', self::PDF), $attachment->sha256);
        $this->assertSame([1, 'active', 'internal', true, (int) $this->uploader->id], [$attachment->version, $attachment->status, $attachment->sensitivity_level, $attachment->watermark_flag, (int) $attachment->uploaded_by]);
        $this->assertTrue(Attachment::query()->whereKey($attachment->id)->exists());

        $this->assertTrue(Storage::disk('local')->exists($attachment->storage_path));
        $this->assertSame(self::PDF, Storage::disk('local')->get($attachment->storage_path));

        $log = OperationLog::query()->where('action', 'attachment.upload')->sole();
        $this->assertSame(['attachment', (string) $attachment->id, 'success', (int) $this->uploader->id, $this->tenant->id], [$log->object_type, $log->object_id, $log->result, (int) $log->actor_id, (int) $log->tenant_id]);
        $this->assertSame($attachment->storage_path, $log->after_json['storage_path']);
        $this->assertSame('report.pdf', $log->after_json['filename']);
    }

    public function test_store_random_paths_version_increment_and_field_tuple(): void
    {
        $first = $this->upload();
        $second = $this->upload();
        $this->assertNotSame($first->storage_path, $second->storage_path);
        $this->assertSame(2, $second->version);

        $field = $this->upload(name: 'scan.pdf', field: 'contract_file');
        $this->assertSame(1, $field->version);
        $this->assertSame('contract_file', $field->field_code);

        $otherBiz = $this->upload(bizId: 11);
        $this->assertSame(1, $otherBiz->version);
        $this->assertSame(4, Attachment::query()->count());
        $this->assertSame(4, count(Storage::disk('local')->allFiles()));
    }

    public function test_store_rejects_invalid_inputs_without_rows_or_files(): void
    {
        $cases = [
            ['shell.php', self::PDF, [], 'VALIDATION_FAILED'],
            ['SHELL.PHP', self::PDF, [], 'VALIDATION_FAILED'],
            ['a.pdf.exe', self::PDF, [], 'VALIDATION_FAILED'],
            ['a.php.pdf', self::PDF, [], 'VALIDATION_FAILED'],
            ['../../etc/passwd.pdf', self::PDF, [], 'VALIDATION_FAILED'],
            ['bad\\name.pdf', self::PDF, [], 'VALIDATION_FAILED'],
            ["bad\x00.pdf", self::PDF, [], 'VALIDATION_FAILED'],
            ["bad\n.pdf", self::PDF, [], 'VALIDATION_FAILED'],
            ['.hidden.pdf', self::PDF, [], 'VALIDATION_FAILED'],
            ['noext', self::PDF, [], 'VALIDATION_FAILED'],
            ['notes.txt', "plain text\n", [], 'VALIDATION_FAILED'],
            ['fake.png', self::PDF, [], 'VALIDATION_FAILED'],
            ['zeros.pdf', '', [], 'VALIDATION_FAILED'],
            ['report.pdf', self::PDF, ['sensitivity' => 'topsecret'], 'VALIDATION_FAILED'],
            ['report.pdf', self::PDF, ['business_type' => 'bad type'], 'VALIDATION_FAILED'],
            ['report.pdf', self::PDF, ['business_id' => -1], 'VALIDATION_FAILED'],
            ['report.pdf', self::PDF, ['field_code' => 'bad field'], 'VALIDATION_FAILED'],
        ];

        foreach ($cases as [$name, $content, $override, $code]) {
            $file = $this->rawUpload($name, $content);
            $exception = $this->reject(fn () => $this->service->store(
                $this->uploader,
                $override['business_type'] ?? 'invoice',
                $override['business_id'] ?? 10,
                $override['field_code'] ?? null,
                $file,
                $override['sensitivity'] ?? 'internal',
            ), $code);
            $this->assertNotEmpty($exception->errors);
        }

        $this->assertSame(0, Attachment::withTrashed()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, OperationLog::query()->where('object_type', 'attachment')->count());
    }

    public function test_store_enforces_size_limit_count_limit_and_deleted_not_counted(): void
    {
        $configs = $this->app->make(ConfigService::class);
        $configs->set($this->tenant->id, 'tenant', null, 'attachment.max_mb', 1, $this->uploader->id);
        $big = $this->pdf('big.pdf', str_repeat('A', 1024 * 1024));
        $this->reject(fn () => $this->service->store($this->uploader, 'invoice', 10, null, $big), 'VALIDATION_FAILED');

        $configs->set($this->tenant->id, 'tenant', null, 'attachment.max_mb', 20, $this->uploader->id);
        $configs->set($this->tenant->id, 'tenant', null, 'attachment.max_count', 1, $this->uploader->id);
        $first = $this->upload();
        $this->reject(fn () => $this->upload(), 'VALIDATION_FAILED');

        $this->service->delete($this->uploader, $first->id);
        $second = $this->upload();
        $this->assertSame(2, $second->version);
        $this->assertSame(1, Attachment::query()->where('status', 'active')->count());
        $this->assertSame(2, Attachment::withTrashed()->count());
        $this->assertSame(2, count(Storage::disk('local')->allFiles()));
    }

    public function test_config_pack_override_and_dangerous_extension_rejected_even_if_misconfigured(): void
    {
        TenantPackBinding::create([
            'tenant_id' => $this->tenant->id, 'pack_id' => 'PK1', 'pack_version' => '1.0.0',
            'binding_status' => 'active', 'schema_name' => 'tenant_'.$this->tenant->id,
            'installed_at' => now(), 'activated_at' => now(),
        ]);
        $configs = $this->app->make(ConfigService::class);
        $configs->set($this->tenant->id, 'pack', 'PK1', 'attachment.allowed_extensions', ['txt'], $this->uploader->id);
        $configs->set($this->tenant->id, 'pack', 'PK1', 'attachment.max_count', 1, $this->uploader->id);

        $txt = $this->service->store($this->uploader, 'invoice', 20, null, UploadedFile::fake()->createWithContent('note.txt', "hello attachment\n"));
        $this->assertSame('text/plain', $txt->mime);
        $this->reject(fn () => $this->upload(bizId: 20), 'VALIDATION_FAILED');
        $this->reject(fn () => $this->upload(), 'VALIDATION_FAILED');

        SysConfig::create([
            'tenant_id' => $this->tenant->id, 'scope' => 'tenant', 'pack_id' => null,
            'config_key' => 'attachment.allowed_extensions', 'value_json' => ['php', 'pdf'],
            'version' => 1, 'updated_by' => $this->uploader->id,
        ]);
        $this->reject(fn () => $this->service->store($this->uploader, 'invoice', 21, null, $this->pdf('mal.php')), 'VALIDATION_FAILED');
        $this->assertSame(1, Attachment::withTrashed()->count());
    }

    public function test_scanner_rejection_writes_denied_audit_and_no_row_or_file(): void
    {
        $this->mock(AttachmentScanner::class, function ($mock): void {
            $mock->shouldReceive('scan')->andThrow(new AttachmentScanException('infected'));
        });
        $service = $this->app->make(AttachmentService::class);

        $this->reject(fn () => $service->store($this->uploader, 'invoice', 10, null, $this->pdf()), 'ATTACHMENT_SCAN_REJECTED');
        $this->assertSame(0, Attachment::withTrashed()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $log = OperationLog::query()->where('action', 'attachment.upload')->sole();
        $this->assertSame(['denied', 'scan_rejected', 'infected'], [$log->result, $log->reason, $log->after_json['scan_reason']]);
    }

    public function test_store_compensates_storage_when_audit_or_db_write_fails(): void
    {
        $this->mock(OperationLogger::class, function ($mock): void {
            $mock->shouldReceive('log')->andThrow(new RuntimeException('audit down'));
        });
        $service = $this->app->make(AttachmentService::class);

        try {
            $service->store($this->uploader, 'invoice', 10, null, $this->pdf());
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $error) {
            $this->assertSame('audit down', $error->getMessage());
        }

        $this->assertSame(0, Attachment::withTrashed()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_download_url_success_short_expiry_and_audit(): void
    {
        $attachment = $this->upload();
        $result = $this->service->downloadUrl($this->viewer, $attachment->id);

        $this->assertStringContainsString($attachment->storage_path, $result['url']);
        $expires = Carbon::parse($result['expires_at']);
        $this->assertSame(300, (int) now()->diffInSeconds($expires));
        $this->assertSame('2026-12-26T10:05:00+00:00', $expires->toIso8601String());

        $log = OperationLog::query()->where('action', 'attachment.download')->sole();
        $this->assertSame(['attachment', (string) $attachment->id, 'success'], [$log->object_type, $log->object_id, $log->result]);
        $this->assertEquals([
            'attachment_id' => $attachment->id, 'tenant_id' => $this->tenant->id, 'downloaded_by' => (int) $this->viewer->id,
            'filename' => 'report.pdf', 'sensitivity_level' => 'internal', 'expires_at' => $result['expires_at'],
        ], $log->after_json);

        $preview = $this->service->previewUrl($this->viewer, $attachment->id);
        $this->assertSame($expires->toIso8601String(), $preview['expires_at']);
        $this->assertSame(2, OperationLog::query()->where('action', 'attachment.download')->count());
    }

    public function test_download_denies_cross_tenant_deleted_missing_and_audits_denials(): void
    {
        $attachment = $this->upload();

        $this->reject(fn () => $this->service->downloadUrl($this->outsider, $attachment->id), 'FORBIDDEN', 403);
        $log = OperationLog::query()->where('action', 'attachment.download')->where('result', 'denied')->sole();
        $this->assertSame(['tenant_mismatch', (string) $attachment->id], [$log->reason, $log->object_id]);
        $this->assertSame((int) $this->outsider->tenant_id, (int) $log->tenant_id);
        $this->assertSame((int) $this->outsider->id, (int) $log->actor_id);

        $this->reject(fn () => $this->service->downloadUrl($this->viewer, 999999), 'ATTACHMENT_NOT_FOUND', 404);
        $this->assertSame(1, OperationLog::query()->where('action', 'attachment.download')->count());

        $this->service->delete($this->uploader, $attachment->id);
        $this->reject(fn () => $this->service->downloadUrl($this->viewer, $attachment->id), 'ATTACHMENT_DELETED', 410);
    }

    public function test_download_sensitivity_permissions_deny_and_allow_with_audit(): void
    {
        $confidential = $this->upload(sens: 'confidential', name: 'secret.pdf');
        $this->reject(fn () => $this->service->downloadUrl($this->viewer, $confidential->id), 'FORBIDDEN', 403);
        $denied = OperationLog::query()->where('action', 'attachment.download')->where('result', 'denied')->sole();
        $this->assertStringStartsWith('permission_denied:', $denied->reason);
        $this->assertSame('attachment.download_sensitive', $denied->after_json['required_permission']);

        [$sensitiveUser] = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'permissions' => ['actions' => ['attachment.download_sensitive']],
        ]);
        $this->assertStringContainsString($confidential->storage_path, $this->service->downloadUrl($sensitiveUser, $confidential->id)['url']);

        $secret = $this->upload(sens: 'secret', name: 'top.pdf');
        $this->reject(fn () => $this->service->downloadUrl($sensitiveUser, $secret->id), 'FORBIDDEN', 403);
        [$secretUser] = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'permissions' => ['actions' => ['attachment.download_secret']],
        ]);
        $this->assertNotSame('', $this->service->downloadUrl($secretUser, $secret->id)['url']);
    }

    public function test_delete_logical_soft_delete_audit_and_permissions(): void
    {
        $attachment = $this->upload();
        $this->reject(fn () => $this->service->delete($this->outsider, $attachment->id), 'FORBIDDEN', 403);
        $this->reject(fn () => $this->service->delete($this->viewer, $attachment->id), 'FORBIDDEN', 403);
        $both = OperationLog::query()->where('action', 'attachment.delete')->where('result', 'denied')->orderBy('id')->get();
        $this->assertSame(['tenant_mismatch', 'permission_denied'], [$both[0]->reason, $both[1]->reason]);

        $this->service->delete($this->uploader, $attachment->id);
        $row = Attachment::withTrashed()->findOrFail($attachment->id);
        $this->assertSame('deleted', $row->status);
        $this->assertNotNull($row->deleted_at);
        $this->assertTrue(Storage::disk('local')->exists($attachment->storage_path));
        $log = OperationLog::query()->where('action', 'attachment.delete')->where('result', 'success')->sole();
        $this->assertSame(['active', 'deleted'], [$log->before_json['status'], $log->after_json['status']]);

        $this->reject(fn () => $this->service->delete($this->uploader, $attachment->id), 'ATTACHMENT_DELETED', 410);
        $this->reject(fn () => $this->service->delete($this->uploader, 999999), 'ATTACHMENT_NOT_FOUND', 404);
    }

    public function test_delete_by_permission_holder_and_reference_checker(): void
    {
        $attachment = $this->upload();
        [$deleter] = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'permissions' => ['actions' => ['attachment.delete']],
        ]);
        $this->service->delete($deleter, $attachment->id);
        $this->assertSame('deleted', Attachment::withTrashed()->findOrFail($attachment->id)->status);

        $kept = $this->upload(name: 'kept.pdf');
        $this->app->bind(AttachmentReferenceChecker::class, fn (): AttachmentReferenceChecker => new class implements AttachmentReferenceChecker
        {
            public function isReferenced(Attachment $attachment): bool
            {
                return true;
            }
        });
        $service = $this->app->make(AttachmentService::class);
        $this->reject(fn () => $service->delete($this->uploader, $kept->id), 'ATTACHMENT_IN_USE', 409);
        $this->assertSame('active', Attachment::query()->findOrFail($kept->id)->status);
    }

    public function test_presign_and_complete_flow_is_idempotent_and_versioned(): void
    {
        $presigned = $this->service->presign($this->uploader, 'big.pdf', 'application/pdf', strlen(self::PDF), 'invoice', null, 'internal', 10);
        $this->assertSame('2026-12-26T10:15:00+00:00', Carbon::parse($presigned['expires_at'])->toIso8601String());
        $this->assertStringContainsString('expiration=', $presigned['upload_url']);
        $this->assertSame(0, Attachment::withTrashed()->count());
        $this->assertSame(0, OperationLog::query()->where('object_type', 'attachment')->count());

        $tokens = $this->app->make(AttachmentToken::class);
        $claims = $tokens->parse($presigned['attachment_token']);
        $this->assertSame([$this->tenant->id, 10, (int) $this->uploader->id, 'invoice', 'local'], [$claims['tid'], $claims['bid'], $claims['uid'], $claims['biz'], $claims['drv']]);
        $this->assertMatchesRegularExpression('#^attachments/'.$this->tenant->id.'/invoice/2026/12/[0-9a-f-]{36}\.pdf$#', $claims['path']);

        Storage::disk('local')->put($claims['path'], self::PDF);
        $hash = hash('sha256', self::PDF);
        $attachment = $this->service->complete($this->uploader, $presigned['attachment_token'], $hash, strlen(self::PDF));
        $this->assertSame(['big.pdf', 'application/pdf', strlen(self::PDF), 1, 'active', 'local'], [$attachment->filename, $attachment->mime, $attachment->size_bytes, $attachment->version, $attachment->status, $attachment->storage_driver]);
        $this->assertSame($hash, $attachment->sha256);
        $this->assertSame(1, OperationLog::query()->where('action', 'attachment.upload')->where('result', 'success')->count());

        $again = $this->service->complete($this->uploader, $presigned['attachment_token'], $hash, strlen(self::PDF));
        $this->assertSame($attachment->id, $again->id);
        $this->assertSame(1, Attachment::query()->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'attachment.upload')->count());

        $second = $this->service->presign($this->uploader, 'next.pdf', 'application/pdf', strlen(self::PDF), 'invoice', null, 'internal', 10);
        $claims2 = $tokens->parse($second['attachment_token']);
        Storage::disk('local')->put($claims2['path'], self::PDF);
        $row2 = $this->service->complete($this->uploader, $second['attachment_token'], $hash, strlen(self::PDF));
        $this->assertSame(2, $row2->version);
    }

    public function test_complete_rejects_tampered_expired_cross_tenant_and_crafted_tokens(): void
    {
        $presigned = $this->service->presign($this->uploader, 'big.pdf', 'application/pdf', strlen(self::PDF), 'invoice');
        $token = $presigned['attachment_token'];
        $tokens = $this->app->make(AttachmentToken::class);

        $tampered = substr($token, 0, -1).($token[strlen($token) - 1] === 'A' ? 'B' : 'A');
        $this->reject(fn () => $this->service->complete($this->uploader, $tampered, hash('sha256', self::PDF)), 'ATTACHMENT_TOKEN_INVALID');
        $this->reject(fn () => $this->service->complete($this->uploader, 'not-a-token', hash('sha256', self::PDF)), 'ATTACHMENT_TOKEN_INVALID');

        $this->reject(fn () => $this->service->complete($this->outsider, $token, hash('sha256', self::PDF)), 'FORBIDDEN', 403);
        $this->reject(fn () => $this->service->complete($this->viewer, $token, hash('sha256', self::PDF)), 'FORBIDDEN', 403);
        $log = OperationLog::query()->where('action', 'attachment.upload')->where('result', 'denied')->firstOrFail();
        $this->assertSame('token_owner_mismatch', $log->reason);

        $claims = $tokens->parse($token);
        $claims['path'] = 'attachments/'.$this->tenant->id.'/invoice/2026/12/../../evil.pdf';
        $this->reject(fn () => $this->service->complete($this->uploader, $tokens->issue($claims), hash('sha256', self::PDF)), 'ATTACHMENT_TOKEN_INVALID');
        $claims['path'] = 'attachments/'.($this->tenant->id + 999).'/invoice/2026/12/00000000-0000-4000-8000-000000000000.pdf';
        $this->reject(fn () => $this->service->complete($this->uploader, $tokens->issue($claims), hash('sha256', self::PDF)), 'ATTACHMENT_TOKEN_INVALID');

        Carbon::setTestNow('2026-12-26 10:16:00');
        $this->reject(fn () => $this->service->complete($this->uploader, $token, hash('sha256', self::PDF)), 'ATTACHMENT_TOKEN_EXPIRED');
        $this->assertSame(0, Attachment::withTrashed()->count());
    }

    public function test_complete_rejects_missing_object_size_hash_and_mime_mismatch(): void
    {
        $presigned = $this->service->presign($this->uploader, 'big.pdf', 'application/pdf', strlen(self::PDF), 'invoice');
        $token = $presigned['attachment_token'];
        $claims = $this->app->make(AttachmentToken::class)->parse($token);
        $hash = hash('sha256', self::PDF);

        $this->reject(fn () => $this->service->complete($this->uploader, $token, $hash), 'ATTACHMENT_OBJECT_MISSING');

        Storage::disk('local')->put($claims['path'], self::PDF);
        $this->reject(fn () => $this->service->complete($this->uploader, $token, $hash, strlen(self::PDF) + 1), 'VALIDATION_FAILED');
        $this->reject(fn () => $this->service->complete($this->uploader, $token, str_repeat('0', 64), strlen(self::PDF)), 'VALIDATION_FAILED');
        $this->reject(fn () => $this->service->complete($this->uploader, $token, 'XYZ', strlen(self::PDF)), 'VALIDATION_FAILED');
        $this->assertSame(0, Attachment::withTrashed()->count());

        Storage::disk('local')->delete($claims['path']);
        $png = $this->service->presign($this->uploader, 'fake.png', 'image/png', strlen(self::PDF), 'invoice');
        $pngClaims = $this->app->make(AttachmentToken::class)->parse($png['attachment_token']);
        Storage::disk('local')->put($pngClaims['path'], self::PDF);
        $this->reject(fn () => $this->service->complete($this->uploader, $png['attachment_token'], $hash, strlen(self::PDF)), 'VALIDATION_FAILED');
    }

    public function test_presign_unsupported_disk_throws_explicit_error_and_object_storage_driver_used(): void
    {
        $disk = app('filesystem')->createLocalDriver(['driver' => 'local', 'root' => storage_path('framework/testing/disks/local_unsupported'), 'serve' => false]);
        Storage::set('local', $disk);
        $this->reject(fn () => $this->service->presign($this->uploader, 'big.pdf', 'application/pdf', 10, 'invoice'), 'PRESIGN_UNSUPPORTED');

        config(['filesystems.default' => 's3', 'filesystems.object_storage_disk' => 'minio']);
        $storage = $this->app->make(AttachmentStorage::class);
        $this->assertSame('minio', $storage->resolveDriver());
        $attachment = $this->upload(name: 'cloud.pdf');
        $this->assertSame(['minio', true], [$attachment->storage_driver, Storage::disk('minio')->exists($attachment->storage_path)]);
        $this->assertStringContainsString($attachment->storage_path, $this->service->downloadUrl($this->viewer, $attachment->id)['url']);

        config(['filesystems.object_storage_disk' => 'invalid']);
        Storage::forgetDisk('invalid');
        $this->assertSame('oss', $storage->resolveDriver());
    }

    public function test_deleter_with_permission_is_blocked_when_tenant_frozen(): void
    {
        $attachment = $this->upload();
        [$deleter] = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'permissions' => ['actions' => ['attachment.delete']],
        ]);

        $this->tenant->status = 'frozen';
        $this->tenant->save();

        $this->reject(fn () => $this->service->delete($deleter, $attachment->id), 'TENANT_INACTIVE', 403);
        $this->assertSame('active', Attachment::query()->findOrFail($attachment->id)->status);
    }
}
