<?php

namespace App\Filament\Pages;

use App\Domain\Ops\QueueMonitorService;
use App\Filament\Support\AdminPage;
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

    protected static ?string $title = '队列与任务监控';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    protected static string|\UnitEnum|null $navigationGroup = '系统配置';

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
            $this->fail('加载队列监控信息失败。');
        }
    }

    public function resetFilters(): void
    {
        $this->clearMessages();
        $this->filterQueue = '';
        $this->refresh();
        $this->notify('筛选已重置。');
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
            $this->notify('失败任务已重新入队：'.$result['uuid']);
        } catch (RuntimeException $exception) {
            $this->fail($exception->getMessage() === 'FAILED_JOB_NOT_FOUND'
                ? '失败任务不存在。'
                : '重新入队失败，请稍后重试。');

            return;
        } catch (Throwable) {
            $this->fail('重新入队失败，请稍后重试。');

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
