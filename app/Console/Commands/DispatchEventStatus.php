<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DispatchEventStatus extends Command
{
    protected $signature = 'dispatchsync:status {event_id}';

    protected $description = 'Inspect a single event status without exposing its payload or secrets';

    public function handle(): int
    {
        $event = DB::table('dispatch_events')->where('event_id', $this->argument('event_id'))
            ->first(['event_id', 'status', 'attempts', 'available_at', 'partner_draft_id', 'last_error']);

        if ($event === null) {
            $this->error('Event not found.');

            return self::FAILURE;
        }

        $this->line(json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
