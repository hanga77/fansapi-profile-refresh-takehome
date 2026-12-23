<?php

namespace App\Services;

use App\Jobs\LegacyRefreshProfile;
use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class RefreshDispatcher
{
    /**
     * Queue a refresh unless one is already pending. The pending marker is
     * claimed with a conditional UPDATE, so two schedulers racing cannot
     * both dispatch. A marker older than pending_stale_minutes counts as lost.
     */
    public function dispatch(Profile $profile, bool $force = false): bool
    {
        $staleBefore = now()->subMinutes((int) config('fansapi.refresh.pending_stale_minutes', 120));

        $claimed = DB::table('profiles')
            ->where('id', $profile->id)
            ->when(! $force, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('refresh_pending_since')
                ->orWhere('refresh_pending_since', '<', $staleBefore)))
            ->update(['refresh_pending_since' => now()]);

        if ($claimed === 0) {
            Log::debug('profile.refresh.skip_pending', ['profile_id' => $profile->id]);

            return false;
        }

        if (config('fansapi.handler') === 'legacy') {
            LegacyRefreshProfile::dispatch($profile->id, $profile->account_id);
        } else {
            RefreshProfile::dispatch($profile->id, $profile->account_id);
        }

        return true;
    }

    /** Profiles whose next refresh is due (or never refreshed). */
    public function dispatchDue(int $limit = 1000): int
    {
        $count = 0;

        Profile::query()
            ->where(fn ($q) => $q->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now()))
            ->orderBy('next_refresh_at')
            ->limit($limit)
            ->get()
            ->each(function (Profile $profile) use (&$count) {
                $count += $this->dispatch($profile) ? 1 : 0;
            });

        return $count;
    }
}
