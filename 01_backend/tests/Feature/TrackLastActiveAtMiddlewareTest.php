<?php

namespace Tests\Feature;

use App\Http\Middleware\TrackLastActiveAt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TrackLastActiveAtMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public function test_recent_activity_is_not_written_again_and_profile_updated_at_is_untouched(): void
    {
        $lastActive = now()->subSeconds(30)->startOfSecond();
        $profileUpdated = now()->subHours(2)->startOfSecond();
        $user = User::factory()->create();

        DB::table('users')->where('id', $user->id)->update([
            'last_active_at' => $lastActive,
            'updated_at' => $profileUpdated,
        ]);

        $request = Request::create('/middleware-test', 'GET');
        $request->setUserResolver(fn () => $user->fresh());

        app(TrackLastActiveAt::class)->handle($request, fn () => response('ok'));

        $fresh = $user->fresh();
        $this->assertSame($lastActive->toDateTimeString(), Carbon::parse($fresh->last_active_at)->toDateTimeString());
        $this->assertSame($profileUpdated->toDateTimeString(), $fresh->updated_at->toDateTimeString());
    }

    public function test_stale_activity_is_touched_without_changing_profile_updated_at(): void
    {
        $lastActive = now()->subMinutes(3)->startOfSecond();
        $profileUpdated = now()->subHours(2)->startOfSecond();
        $user = User::factory()->create();

        DB::table('users')->where('id', $user->id)->update([
            'last_active_at' => $lastActive,
            'updated_at' => $profileUpdated,
        ]);

        $request = Request::create('/middleware-test', 'GET');
        $actor = $user->fresh();
        $request->setUserResolver(fn () => $actor);

        app(TrackLastActiveAt::class)->handle($request, fn () => response('ok'));

        $fresh = $user->fresh();
        $this->assertTrue(Carbon::parse($fresh->last_active_at)->gt($lastActive));
        $this->assertTrue(Carbon::parse($actor->last_active_at)->gt($lastActive),
            'The authenticated model must be refreshed in memory for the next middleware.');
        $this->assertSame($profileUpdated->toDateTimeString(), $fresh->updated_at->toDateTimeString());
    }

    public function test_anonymous_request_is_safe(): void
    {
        $request = Request::create('/middleware-test', 'GET');
        $request->setUserResolver(fn () => null);

        $response = app(TrackLastActiveAt::class)->handle($request, fn () => response('ok'));

        $this->assertSame('ok', $response->getContent());
    }
}
