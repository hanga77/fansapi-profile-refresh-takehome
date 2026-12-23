<?php

namespace App\Console\Commands;

use App\Services\RefreshDispatcher;
use Illuminate\Console\Command;

class ScheduleDueProfiles extends Command
{
    protected $signature = 'profiles:schedule-due {--limit=1000}';

    protected $description = 'Queue refresh jobs for profiles that are due and not already pending';

    public function handle(RefreshDispatcher $dispatcher): int
    {
        $count = $dispatcher->dispatchDue((int) $this->option('limit'));
        $this->info("Queued {$count} refresh job(s).");

        return self::SUCCESS;
    }
}
