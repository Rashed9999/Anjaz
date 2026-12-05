<?php

namespace Tests\Feature;

use App\Http\Middleware\PlatformPermissionMiddleware;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Tests\TestCase;

final class PlatformPermissionPrincipalIsolationTest extends TestCase
{
    private const PERMISSION = 'platform.customers.view';

    private function principal(int $id, bool $allowed): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = $id;
        $user->shouldReceive('hasPlatformPermission')->with(self::PERMISSION)->andReturn($allowed);
        $user->shouldReceive('platformRoleLabels')->andReturn([]);
        return $user;
    }

    private function checkRequest(string $selectedGuard, ?User $web, ?User $api): int
    {
        if ($web !== null) {
            Auth::guard('user')->setUser($web);
        }
        if ($api !== null) {
            Auth::guard('api')->setUser($api);
        }

        // Simulate the guard selected by Authenticate (API) or the admin
        // session; use the same resolver that the controller will consume.
        Auth::shouldUse($selectedGuard);
        $request = Request::create('/permission-probe', 'GET', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $request->setUserResolver(fn ($guard = null) => Auth::guard($guard)->user());

        $response = (new PlatformPermissionMiddleware())->handle(
            $request,
            fn () => response()->json(['ok' => true]),
            self::PERMISSION
        );

        return $response->getStatusCode();
    }

    public function test_api_principal_cannot_inherit_privileged_web_session(): void
    {
        $this->assertSame(403, $this->checkRequest('api', $this->principal(1, true), $this->principal(2, false)));
    }

    public function test_api_principal_is_not_denied_by_unrelated_web_session(): void
    {
        $this->assertSame(200, $this->checkRequest('api', $this->principal(1, false), $this->principal(2, true)));
    }

    public function test_web_principal_cannot_inherit_privileged_api_identity(): void
    {
        $this->assertSame(403, $this->checkRequest('user', $this->principal(1, false), $this->principal(2, true)));
    }

    public function test_missing_api_identity_cannot_fall_back_to_web_admin(): void
    {
        $this->assertSame(401, $this->checkRequest('api', $this->principal(1, true), null));
    }

    public function test_web_principal_with_permission_can_proceed(): void
    {
        $this->assertSame(200, $this->checkRequest('user', $this->principal(1, true), $this->principal(2, false)));
    }
}
