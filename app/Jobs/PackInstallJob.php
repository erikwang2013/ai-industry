<?php

namespace App\Jobs;

use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackInstallException;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Async INIT5 install job: re-enters through PackInstaller::install() using
 * the idempotency key of the confirmed pending B6 operation. Pack-level
 * failures are already persisted on B6 by the installer and are not retried.
 */
class PackInstallJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly string $packId,
        public readonly string $version,
        public readonly array $params,
        public readonly string $idempotencyKey,
        public readonly int $requestedBy,
    ) {}

    public function handle(PackInstaller $installer, TenantContext $context): void
    {
        try {
            $context->run($this->tenantId, fn () => $installer->install(
                $this->tenantId,
                $this->packId,
                $this->version,
                $this->params,
                $this->idempotencyKey,
                $this->requestedBy,
            ));
        } catch (PackInstallException) {
            // The installer persists the failed B6 operation and compensation outcome.
        } catch (Throwable $error) {
            report($error);
        }
    }
}
