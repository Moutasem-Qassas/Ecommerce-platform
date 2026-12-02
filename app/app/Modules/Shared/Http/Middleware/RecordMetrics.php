<?php

namespace App\Modules\Shared\Http\Middleware;

use App\Modules\Shared\Metrics\Metrics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordMetrics
{
    public function __construct(private readonly Metrics $metrics)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('metrics')) {
            return $next($request);
        }

        $started = microtime(true);
        $response = $next($request);

        $route = '/'.ltrim($request->route()?->uri() ?? 'unmatched', '/');
        $this->metrics->increment('ecommerce_http_requests_total', [
            'method' => $request->method(),
            'route' => $route,
            'status' => (string) $response->getStatusCode(),
        ]);
        $this->metrics->observe('ecommerce_http_request_duration_seconds', microtime(true) - $started, ['route' => $route]);

        return $response;
    }
}
