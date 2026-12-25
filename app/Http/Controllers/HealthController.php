<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $database = $this->databaseIsAvailable();
        $checks = [
            'database' => $database,
            'queue' => $this->queueIsAvailable($database),
            'storage' => $this->storageIsAvailable(),
        ];

        $healthy = ! in_array(false, $checks, true);

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'service' => 'ai-industry',
            'version' => (string) config('app.version'),
            'checks' => $checks,
            'time' => now()->toIso8601String(),
            'request_id' => $request->attributes->get('request_id'),
        ], $healthy ? 200 : 503);
    }

    private function databaseIsAvailable(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function queueIsAvailable(bool $databaseAvailable): bool
    {
        try {
            $connection = config('queue.default');
            $config = is_string($connection) ? config("queue.connections.{$connection}") : null;

            if (! is_array($config) || empty($config['driver'])) {
                return false;
            }

            if ($config['driver'] !== 'database') {
                // Config-only check; /healthz must never make external calls.
                return true;
            }

            $queueConnection = $config['connection'] ?? null;

            return $databaseAvailable
                && DB::connection(is_string($queueConnection) ? $queueConnection : null)
                    ->getSchemaBuilder()
                    ->hasTable((string) ($config['table'] ?? 'jobs'));
        } catch (Throwable) {
            return false;
        }
    }

    private function storageIsAvailable(): bool
    {
        try {
            $disk = config('filesystems.default');
            $config = is_string($disk) ? config("filesystems.disks.{$disk}") : null;

            if (! is_array($config)) {
                return false;
            }

            if (($config['driver'] ?? null) !== 'local') {
                // Remote disks: report configuration presence only, no network calls.
                return ! empty($config['bucket']) && ! empty($config['key']) && ! empty($config['secret']);
            }

            $root = $config['root'] ?? null;

            return is_string($root) && is_dir($root) && is_writable($root);
        } catch (Throwable) {
            return false;
        }
    }
}
