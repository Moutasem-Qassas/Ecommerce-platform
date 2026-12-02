<?php

namespace App\Modules\Shared\Console;

use App\Modules\Shared\Messaging\OutboxRelay;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class RelayOutbox extends Command
{
    protected $signature = 'messaging:relay-outbox';

    protected $description = 'Publish outbox messages to RabbitMQ (written in the same transaction as the business change)';

    private bool $running = true;

    public function handle(OutboxRelay $relay): int
    {
        $this->trap([SIGTERM, SIGINT], fn () => $this->running = false);
        Log::info('outbox relay started', ['poll_ms' => config('messaging.outbox_poll_ms')]);

        $lastError = null;
        $lastPurge = 0;

        while ($this->running) {
            $published = 0;

            try {
                $result = $relay->relay();
                $published = $result->published;
                $error = $result->error;
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }

            if ($error !== $lastError) {
                $error === null
                    ? Log::info('publishing normally')
                    : Log::warning('cannot publish yet', ['error' => $error]);
                $lastError = $error;
            }

            if (time() - $lastPurge >= 60) {
                $relay->purgePublishedBefore(now()->subDay());
                $lastPurge = time();
            }

            if ($published === 0) {
                usleep(config('messaging.outbox_poll_ms') * 1000);
            }
        }

        return self::SUCCESS;
    }
}
