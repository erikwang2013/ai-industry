<?php

namespace App\Http\Controllers;

use App\Domain\Ops\OpsHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Prometheus/JSON operations metrics endpoint. Requires OPS_METRICS_TOKEN
 * configured; send it as Authorization: Bearer <token> or X-Metrics-Token.
 */
class OpsMetricsController
{
    public function __invoke(Request $request, OpsHealthService $health): Response|JsonResponse
    {
        $expected = (string) config('ops.metrics_token', '');

        if ($expected === '') {
            return response('Metrics endpoint disabled: configure OPS_METRICS_TOKEN.', 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $provided = $request->bearerToken() ?? $request->header('X-Metrics-Token');

        if (! is_string($provided) || ! hash_equals($expected, $provided)) {
            return response('Forbidden.', 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $report = $health->report();

        if ($request->query('format') === 'json' || $request->expectsJson()) {
            return response()->json($report, 200, ['Cache-Control' => 'no-store']);
        }

        return response($health->toPrometheus($report), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
