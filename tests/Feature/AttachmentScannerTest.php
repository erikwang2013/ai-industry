<?php

namespace Tests\Feature;

use App\Domain\Attachment\AttachmentException;
use App\Domain\Attachment\AttachmentScanException;
use App\Domain\Attachment\AttachmentScanner;
use App\Domain\Attachment\AttachmentService;
use App\Domain\Attachment\ClamAvAttachmentScanner;
use App\Domain\Attachment\NoopAttachmentScanner;
use App\Domain\Attachment\SignatureAttachmentScanner;
use App\Models\Attachment;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class AttachmentScannerTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private const EICAR = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'filesystems.default' => 'local',
            'filesystems.object_storage_disk' => 'oss',
            'attachment.scanner.driver' => 'signature',
        ]);
        Storage::fake('local');
        Storage::fake('oss');
    }

    public function test_signature_scanner_rejects_malware_signatures_and_accepts_pdf(): void
    {
        $scanner = new SignatureAttachmentScanner;
        $scanner->scan(self::PDF, 'report.pdf', 'application/pdf');

        foreach ([
            'eicar_test' => self::PDF.self::EICAR,
            'executable_content' => "MZ\x90\x00binary",
            'embedded_php' => self::PDF.'<?php echo 1; ?>',
        ] as $reason => $content) {
            try {
                $scanner->scan($content, 'bad.pdf', 'application/pdf');
                $this->fail('Expected scan rejection for '.$reason);
            } catch (AttachmentScanException $exception) {
                $this->assertSame($reason, $exception->scanReason);
            }
        }
    }

    public function test_provider_selects_scanner_driver_from_config(): void
    {
        config(['attachment.scanner.driver' => 'signature']);
        $this->app->forgetInstance(AttachmentScanner::class);
        $this->assertInstanceOf(SignatureAttachmentScanner::class, $this->app->make(AttachmentScanner::class));

        config(['attachment.scanner.driver' => 'clamav']);
        $this->app->forgetInstance(AttachmentScanner::class);
        $this->assertInstanceOf(ClamAvAttachmentScanner::class, $this->app->make(AttachmentScanner::class));

        config(['attachment.scanner.driver' => 'noop']);
        $this->app->forgetInstance(AttachmentScanner::class);
        $this->assertInstanceOf(NoopAttachmentScanner::class, $this->app->make(AttachmentScanner::class));

        config(['attachment.scanner.driver' => 'bogus']);
        $this->app->forgetInstance(AttachmentScanner::class);
        $this->expectException(InvalidArgumentException::class);
        $this->app->make(AttachmentScanner::class);
    }

    public function test_clamav_scanner_uses_instream_and_fails_closed_on_errors(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if (! is_resource($probe)) {
            $this->fail('Unable to allocate local test port: '.$errstr);
        }

        $address = stream_socket_get_name($probe, false);
        $this->assertIsString($address);
        $port = (int) substr($address, strrpos($address, ':') + 1);
        fclose($probe);

        $process = proc_open(
            [PHP_BINARY, base_path('tests/Support/fake-clamd-server.php'), (string) $port],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        try {
            $ready = fgets($pipes[1]);

            if (! is_string($ready) || trim($ready) !== 'ready') {
                $stderr = stream_get_contents($pipes[2]);
                $this->fail('Fake clamd did not start: '.(is_string($stderr) ? $stderr : ''));
            }

            $scanner = new ClamAvAttachmentScanner('127.0.0.1', $port, 3.0);
            $scanner->scan(self::PDF, 'safe.pdf', 'application/pdf');

            try {
                $scanner->scan(self::PDF.self::EICAR, 'bad.pdf', 'application/pdf');
                $this->fail('Expected clamd FOUND response to be rejected.');
            } catch (AttachmentScanException $exception) {
                $this->assertSame('infected', $exception->scanReason);
            }
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }

        $unreachable = new ClamAvAttachmentScanner('127.0.0.1', 1, 0.2);

        try {
            $unreachable->scan(self::PDF, 'safe.pdf', 'application/pdf');
            $this->fail('Expected unreachable clamd to fail closed.');
        } catch (AttachmentScanException $exception) {
            $this->assertSame('scanner_unavailable', $exception->scanReason);
        }
    }

    public function test_service_rejects_eicar_upload_without_persisting_file_or_row(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, ['password_hash' => 'hash']);
        $service = $this->app->make(AttachmentService::class);

        $file = UploadedFile::fake()->createWithContent('infected.pdf', self::PDF.self::EICAR);

        try {
            $service->store($user, 'invoice', 10, null, $file, 'internal', false);
            $this->fail('Expected AttachmentException');
        } catch (AttachmentException $exception) {
            $this->assertSame('ATTACHMENT_SCAN_REJECTED', $exception->errorCode);
            $this->assertSame(422, $exception->httpStatus);
        }

        $this->assertSame(0, Attachment::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertTrue(OperationLog::query()
            ->where('action', 'attachment.upload')
            ->where('result', 'denied')
            ->where('reason', 'scan_rejected')
            ->exists());
    }
}
