<?php

namespace Tests\Support;

use App\Domain\Record\RecordException;
use App\Domain\Record\RecordService;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

require_once __DIR__.'/RecordTestKit.php';

abstract class RecordServiceTestCase extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    protected array $tenantIds = [];

    protected SysTenant $tenant;

    protected SysUser $user;

    protected RecordService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = RecordTestKit::createTenant();
        $this->tenantIds[] = $this->tenant->id;
        RecordTestKit::installPack($this->tenant);
        $this->user = RecordTestKit::createEntityAdmin($this->tenant);
        $this->service = $this->app->make(RecordService::class);
    }

    protected function tearDown(): void
    {
        RecordTestKit::dropTenantSchemas($this->tenantIds);
        parent::tearDown();
    }

    protected function createSecondTenant(): SysTenant
    {
        $tenant = RecordTestKit::createTenant();
        $this->tenantIds[] = $tenant->id;
        RecordTestKit::installPack($tenant);

        return $tenant;
    }

    protected function expectRecordError(string $errorCode, int $httpStatus, callable $callback): RecordException
    {
        try {
            $callback();
        } catch (RecordException $exception) {
            $this->assertSame([$errorCode, $httpStatus], [$exception->errorCode, $exception->httpStatus], $exception->getMessage());

            return $exception;
        }

        $this->fail("Expected RecordException [{$errorCode}] was not thrown.");
    }
}
