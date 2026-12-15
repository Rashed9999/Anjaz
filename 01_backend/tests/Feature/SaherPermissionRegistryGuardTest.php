<?php

namespace Tests\Feature;

use App\Support\PlatformAccessTabs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SaherPermissionRegistryGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_saher_permissions_with_no_live_route_are_removed(): void
    {
        $orphanCodes = [
            'saher.baseline.manage',
            'saher.financial.view',
            'saher.findings.acknowledge',
            'saher.guards.view',
        ];

        $this->assertSame([], DB::table('permissions')
            ->whereIn('code', $orphanCodes)->orderBy('code')->pluck('code')->all());

        $this->assertSame([], DB::table('role_permissions')
            ->whereIn('permission_id', DB::table('permissions')
                ->whereIn('code', $orphanCodes)->select('id'))
            ->pluck('permission_id')->all());
    }

    public function test_owner_registry_contains_every_live_saher_permission(): void
    {
        $registered = PlatformAccessTabs::allPermissions();
        foreach ([
            'saher.view',
            'saher.findings.view',
            'saher.evidence.view',
            'saher.scan.run',
            'saher.findings.suppress',
            'saher.autofix.quarantine',
            'saher.autofix.plan',
        ] as $code) {
            $this->assertArrayHasKey($code, $registered, "Missing live owner permission: {$code}");
            $this->assertDatabaseHas('permissions', ['code' => $code]);
        }
    }
}
