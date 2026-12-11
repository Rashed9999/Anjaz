<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TrackLastActiveAt
{
    private const TOUCH_INTERVAL_SECONDS = 60;

    /**
     * Record real activity without writing the users row on every API call.
     *
     * A request may arrive every few seconds during an active session. Updating
     * last_active_at and updated_at on every request creates avoidable write
     * amplification and makes updated_at look like a profile edit. We touch
     * last_active_at at most once per minute and leave updated_at unchanged.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();
        $lastActiveAt = $user?->last_active_at;

        if ($user && (
            $lastActiveAt === null
            || Carbon::parse($lastActiveAt)->lte(now()->subSeconds(self::TOUCH_INTERVAL_SECONDS))
        )) {
            $now = now();
            DB::table('users')
                ->where('id', $user->getAuthIdentifier())
                ->update(['last_active_at' => $now]);

            // Keep the current authenticated model fresh for subsequent middleware
            // and same-request test flows without touching profile updated_at.
            $user->setAttribute('last_active_at', $now);
        }

        return $next($request);
    }
}
