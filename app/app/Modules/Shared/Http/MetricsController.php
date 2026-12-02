<?php

namespace App\Modules\Shared\Http;

use App\Modules\Shared\Metrics\Metrics;
use App\Modules\Shared\Services\ReplicaHealth;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class MetricsController
{
    public function __invoke(Request $request, Metrics $metrics, ReplicaHealth $replica): Response
    {
        abort_unless((string) $request->server('SERVER_PORT') === '9100', 404);

        $gauges = [];

        try {
            $pending = DB::table('outbox_messages')->useWritePdo()->whereNull('published_at')->count();
            $gauges[] = ['ecommerce_outbox_pending_messages', $pending, []];
            $mysql = 1;
        } catch (Throwable) {
            $mysql = 0;
        }

        $gauges[] = ['ecommerce_dependency_up', $mysql, ['dependency' => 'mysql']];
        $gauges[] = ['ecommerce_dependency_up', $this->redisUp(), ['dependency' => 'redis']];
        $gauges[] = ['ecommerce_dependency_up', match ($replica->status()['state']) {
            ReplicaHealth::HEALTHY, ReplicaHealth::DISABLED => 1,
            ReplicaHealth::LAGGING => 0.5,
            default => 0,
        }, ['dependency' => 'mysql-replica']];

        return response($metrics->render($gauges), 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
    }

    private function redisUp(): int
    {
        try {
            Redis::connection('metrics')->ping();

            return 1;
        } catch (Throwable) {
            Redis::purge('metrics');

            return 0;
        }
    }
}
