<?php

namespace App\Console\Commands;

use App\Models\Profile;
use Illuminate\Console\Command;

class SearchProfiles extends Command
{
    protected $signature = 'profiles:search {query}';

    protected $description = 'Search profiles with Laravel Scout';

    public function handle(): int
    {
        $results = Profile::search($this->argument('query'))->take(20)->get();

        $this->table(['id', 'username', 'likes', 'revision', 'last success', 'next refresh'],
            $results->map(fn (Profile $p) => [
                $p->id, $p->username, $p->likes, $p->revision,
                $p->last_success_at?->toDateTimeString(), $p->next_refresh_at?->toDateTimeString(),
            ]));

        return self::SUCCESS;
    }
}
