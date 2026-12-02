<?php

namespace App\Modules\Shared\Metrics;

use Closure;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\InMemory;
use Prometheus\Storage\Redis as RedisStorage;
use Redis;
use Throwable;

final class Metrics
{
    private const NAMESPACE = 'ecommerce';

    private const BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10];

    private const PAUSE_SECONDS = 5;

    private const HELP = [
        'http_requests_total' => 'HTTP requests handled, by container, method, route and status.',
        'http_request_duration_seconds' => 'HTTP request duration in seconds, by container and route.',
        'emails_sent_total' => 'Confirmation emails sent, by worker container.',
        'email_failures_total' => 'Failed email attempts, by worker container and outcome (retry or dlq).',
        'email_send_duration_seconds' => 'Time spent sending one email over SMTP, by worker container.',
        'outbox_pending_messages' => 'Outbox messages not yet published to RabbitMQ.',
        'dependency_up' => 'Whether the app can reach a dependency: 1 up, 0.5 lagging, 0 down.',
    ];

    private ?CollectorRegistry $registry = null;

    public function increment(string $name, array $labels = [], float $by = 1): void
    {
        $labels = ['container' => gethostname()] + $labels;

        $this->safely(fn (CollectorRegistry $registry) => $registry
            ->getOrRegisterCounter(self::NAMESPACE, $this->short($name), $this->help($name), array_keys($labels))
            ->incBy($by, array_values($labels)));
    }

    public function observe(string $name, float $seconds, array $labels = []): void
    {
        $labels = ['container' => gethostname()] + $labels;

        $this->safely(fn (CollectorRegistry $registry) => $registry
            ->getOrRegisterHistogram(self::NAMESPACE, $this->short($name), $this->help($name), array_keys($labels), self::BUCKETS)
            ->observe($seconds, array_values($labels)));
    }

    public function render(array $gauges = []): string
    {
        $stored = $this->safely(fn (CollectorRegistry $registry) => $registry->getMetricFamilySamples()) ?? [];

        $current = new CollectorRegistry(new InMemory(), false);
        foreach ($gauges as [$name, $value, $labels]) {
            $current->getOrRegisterGauge(self::NAMESPACE, $this->short($name), $this->help($name), array_keys($labels))
                ->set($value, array_values($labels));
        }

        return (new RenderTextFormat())->render([...$stored, ...$current->getMetricFamilySamples()]);
    }

    private function short(string $name): string
    {
        return preg_replace('/^'.self::NAMESPACE.'_/', '', $name);
    }

    private function help(string $name): string
    {
        return self::HELP[$this->short($name)] ?? $name;
    }

    private function registry(): CollectorRegistry
    {
        if ($this->registry === null) {
            $config = config('database.redis.metrics');

            $redis = new Redis();
            $redis->connect($config['host'], (int) $config['port'], (float) $config['timeout']);
            $redis->setOption(Redis::OPT_READ_TIMEOUT, (float) $config['read_timeout']);
            if (! empty($config['password'])) {
                $redis->auth($config['password']);
            }
            $redis->select((int) $config['database']);

            $this->registry = new CollectorRegistry(RedisStorage::fromExistingConnection($redis), false);
        }

        return $this->registry;
    }

    private function safely(Closure $action): mixed
    {
        $paused = storage_path('framework/metrics-paused');
        if (@filemtime($paused) > time() - self::PAUSE_SECONDS) {
            return null;
        }

        try {
            return $action($this->registry());
        } catch (Throwable) {
            @touch($paused);
            $this->registry = null;

            return null;
        }
    }
}
