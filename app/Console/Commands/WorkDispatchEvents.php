<?php

namespace App\Console\Commands;

use App\DispatchSync\DurableWorker;
use Illuminate\Console\Command;

final class WorkDispatchEvents extends Command
{
    protected $signature = 'dispatchsync:work {--limit=20 : Maximum events to process in this invocation}';

    protected $description = 'Process due durable dispatch events, respecting leases and retry backoff';

    public function handle(DurableWorker $worker): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 100) {
            $this->error('The limit must be an integer between 1 and 100.');

            return self::INVALID;
        }

        $processed = 0;
        while ($processed < $limit && $worker->processOne()) {
            $processed++;
        }

        $this->info('Processed events: '.$processed);

        return self::SUCCESS;
    }
}
