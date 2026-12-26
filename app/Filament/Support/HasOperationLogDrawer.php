<?php

namespace App\Filament\Support;

/**
 * Drawer state for browsing B12 operation logs of one business record.
 */
trait HasOperationLogDrawer
{
    public bool $logsOpen = false;

    public string $logObjectType = '';

    public string $logObjectId = '';

    public string $logAction = '';

    public string $logResult = '';

    public string $logFrom = '';

    public string $logTo = '';

    public function openLogs(string $objectType, string|int $objectId): void
    {
        $this->logObjectType = $objectType;
        $this->logObjectId = (string) $objectId;
        $this->logAction = '';
        $this->logResult = '';
        $this->logFrom = '';
        $this->logTo = '';
        $this->logsOpen = true;
    }

    public function closeLogs(): void
    {
        $this->logsOpen = false;
    }

    public function resetLogFilters(): void
    {
        $this->logAction = '';
        $this->logResult = '';
        $this->logFrom = '';
        $this->logTo = '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function logRows(): array
    {
        if (! $this->logsOpen || $this->logObjectType === '' || $this->logObjectId === '') {
            return [];
        }

        return app(OperationLogQuery::class)->forObject(
            app(AdminContext::class)->tenantId(),
            $this->logObjectType,
            $this->logObjectId,
            [
                'action' => $this->logAction,
                'result' => $this->logResult,
                'date_from' => $this->logFrom,
                'date_to' => $this->logTo,
            ],
        );
    }
}
