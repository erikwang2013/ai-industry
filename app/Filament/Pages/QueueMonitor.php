<?php

namespace App\Filament\Pages;

use App\Domain\Ops\QueueMonitorService;
use App\Filament\Support\AdminPage;
use Illuminate\Contracts\Support\Htmlable;
use RuntimeException;
use Throwable;

/**
 * Read-only database queue monitor with failed-job listing and single
 * retry. Uses QueueMonitorService so ops:health-report and the admin page
 * share thresholds and payload parsing.
 */
class QueueMonitor extends AdminPage
{
    protected string $view = 'filament.pages.queue-monitor';

    protected static ?string $slug = 'queue-monitor';

    public function getTitle(): string|Htmlable
    {
        return __('Queue & Job Monitor');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Queue & Job Monitor');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 10;

    protected static string $requiredPermission = 'admin:config:read';

    protected static string $permissionResource = 'config';

    public string $filterQueue = '';

    /** @var array<string, mixed> */
    public array $overview = [];

    /** @var list<array<string, mixed>> */
    public array $failed = [];

    /** @var list<string> */
    public array $failedQueues = [];

    public function mount(): void
    {
        $this->refresh();
    }

    public function refresh(): void
    {
        $this->clearMessages();

        try {
            $service = app(QueueMonitorService::class);
            $this->overview = $service->overview();
            $this->failed = $service->failedJobs($this->filterQueue);
            $this->failedQueues = $service->failedQueues();
        } catch (Throwable) {
            $this->fail(__('Failed to load queue monitor data.'));
        }
    }

    public function resetFilters(): void
    {
        $this->clearMessages();
        $this->filterQueue = '';
        $this->refresh();
        $this->notify(__('Filters reset.'));
    }

    public function retryFailedJob(string $uuid): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'config')) {
            return;
        }

        try {
            $result = app(QueueMonitorService::class)->retryFailedJob(
                $this->user(),
                $uuid,
                $this->currentTenantId(),
                request()->ip(),
            );
            $this->refresh();
            $this->notify(__('Failed job re-queued: ').$result['uuid']);
        } catch (RuntimeException $exception) {
            $this->fail($exception->getMessage() === 'FAILED_JOB_NOT_FOUND'
                ? __('Failed job not found.')
                : __('Failed to re-queue; please try again later.'));

            return;
        } catch (Throwable) {
            $this->fail(__('Failed to re-queue; please try again later.'));

            return;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'overview' => $this->overview,
            'failed' => $this->failed,
            'failedQueues' => $this->failedQueues,
            'canRetry' => $this->ctx()->can('admin:config:write', 'config'),
        ];
    }
}
